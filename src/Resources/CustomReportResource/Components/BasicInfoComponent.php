<?php

declare(strict_types=1);

namespace Padmission\DataLens\Resources\CustomReportResource\Components;

use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\SqlLike;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Support\Utils;

class BasicInfoComponent
{
    public static function getSchema(): array
    {
        return [
            TextInput::make('name')
                ->required()
                ->maxLength(255),

            TextInput::make('api_uuid')
                ->label(__('data-lens::data-lens.report.api_uuid'))
                ->visible(fn (?CustomReport $record): bool => Utils::isApiEnabled() && $record?->api_enabled)
                ->disabled()
                ->helperText(__('data-lens::data-lens.report.api_uuid_helper'))
                ->formatStateUsing(fn ($state) => $state ?: __('data-lens::data-lens.report.api_uuid_placeholder')),

            Select::make('data_model')
                ->required()
                ->label(__('data-lens::data-lens.report.data_model'))
                ->searchable()
                ->options(ModelService::getAllModels())
                ->live()
                ->afterStateUpdated(function (callable $set): void {
                    $set('columns', []);
                    $set('filters', []);
                }),

            Select::make('users')
                ->multiple()
                ->relationship(
                    'users',
                    static::getUserDisplayColumn(),
                    static::scopeUsersQuery(...)
                )
                ->getOptionLabelFromRecordUsing(static::formatUserDisplay(...))
                ->getSearchResultsUsing(fn (string $search, $livewire): array => static::searchUsers($search, $livewire->getRecord()))
                ->preload()
                ->label(__('data-lens::data-lens.report.share_with_users'))
                ->helperText(static::getSharingHelperText())
                ->visible(fn (?CustomReport $record): bool => Utils::canShare($record))
                ->saveRelationshipsUsing(static::saveUsersRelationship(...)),

            Hidden::make('users_on_open')
                ->visible(fn (?CustomReport $record): bool => Utils::canShare($record))
                // Copied from the picker's own starting selection (declared above, so already loaded),
                // which the host filter may have narrowed; recipients it hides are never touched on save.
                ->afterStateHydrated(function (Hidden $component, Get $get, ?CustomReport $record): void {
                    $component->state($record?->exists ? array_map(intval(...), (array) ($get('users') ?? [])) : null);
                })
                ->dehydrated(false),

            Toggle::make('shared_with_tenant')
                ->label(__('data-lens::data-lens.fields.shared_with_tenant'))
                ->helperText(__('data-lens::data-lens.fields.shared_with_tenant_helper'))
                ->visible(fn (?CustomReport $record): bool => ! $record?->getAttribute('is_draft')
                    && Utils::isTenantSharingEnabled()
                    && ! Utils::isAutoShareWithTenant())
                ->disabled(function (?CustomReport $record): bool {
                    if (! $record instanceof CustomReport) {
                        return false;
                    }

                    return ! Gate::allows('share', $record);
                })
                ->default(false),
        ];
    }

    protected static function getUserDisplayColumn(): string
    {
        $userModel = config('data-lens.user_model') ?? config('auth.providers.users.model') ?? 'App\\Models\\User';

        if (class_exists($userModel)) {
            $instance = new $userModel;
            $schema = Schema::connection($instance->getConnectionName());
            $table = $instance->getTable();

            if ($schema->hasColumn($table, 'name')) {
                return 'name';
            }

            if ($schema->hasColumn($table, 'email')) {
                return 'email';
            }
        }

        // Fallback to id (every table should have this)
        return 'id';
    }

    protected static function scopeUsersQuery(Builder $query, ?CustomReport $report = null): Builder
    {
        $filterClass = config('data-lens.features.sharing.user_selection.filter_query');
        if ($filterClass && class_exists($filterClass)) {
            // Apply host UserFilterContract in a subquery on the user's primary key so:
            // 1. Filters returning a new Builder or using JOINs work cleanly, and
            // 2. Filters containing orWhere() cannot widen the outer tenant scope.
            $userModel = $query->getModel();
            $qualifiedKey = $userModel->getQualifiedKeyName();
            $filterQuery = $userModel->newQuery();
            $filtered = app($filterClass)($filterQuery, $report);
            $effectiveFilterQuery = $filtered instanceof Builder ? $filtered : $filterQuery;
            $query->whereIn($qualifiedKey, $effectiveFilterQuery->select($qualifiedKey));
        }

        $skipAutoScope = config('data-lens.features.sharing.user_selection.skip_auto_tenant_scope', false);
        if (Utils::isTenantEnabled() && ! $skipAutoScope) {
            $tenantId = TenantResolver::getTenantId();
            if ($tenantId === null || $tenantId === '') {
                $query->whereRaw('1 = 0');
            } else {
                // Qualify the column: this query is also used as the BelongsToMany
                // relationship modifier, which joins the custom_report_user pivot.
                // Host apps that isolate pivot rows per tenant add a tenant_id column
                // to that pivot, so an unqualified tenant_id is ambiguous in the join.
                $query->where($query->qualifyColumn(Utils::getTenantKeyName()), $tenantId);
            }
        }

        $query->where($query->getModel()->getQualifiedKeyName(), '!=', auth()->id());

        return $query;
    }

    protected static function formatUserDisplay($record): string
    {
        $formatterClass = config('data-lens.features.sharing.user_selection.display_formatter');
        if ($formatterClass && class_exists($formatterClass)) {
            return app($formatterClass)($record);
        }

        if (isset($record->email)) {
            return $record->name . ' (' . $record->email . ')';
        }

        return $record->name ?? (string) $record->id;
    }

    protected static function searchUsers(string $search, ?CustomReport $report = null): array
    {
        $userModel = config('data-lens.user_model');

        if (! $userModel || ! class_exists($userModel)) {
            return [];
        }

        $searchableColumns = config(
            'data-lens.features.sharing.user_selection.searchable_columns',
            ['name', 'email']
        );

        $query = $userModel::query();

        // Apply the same scoping as the relationship
        $query = static::scopeUsersQuery($query, $report);

        // Apply search across specified columns
        $pattern = '%' . SqlLike::escape($search) . '%';
        $query->where(function ($q) use ($pattern, $searchableColumns): void {
            foreach ($searchableColumns as $column) {
                // Handle nested relationships in searchable columns (e.g., 'teams.name')
                if (str_contains($column, '.')) {
                    [$relation, $field] = explode('.', $column, 2);
                    $q->orWhereHas($relation, fn ($query): Builder | QueryBuilder => SqlLike::apply($query, $field, $pattern));
                } else {
                    SqlLike::apply($q, $column, $pattern, boolean: 'or');
                }
            }
        });

        return $query->limit(50)
            ->get()
            ->mapWithKeys(fn ($user): array => [
                $user->id => static::formatUserDisplay($user),
            ])
            ->toArray();
    }

    protected static function getSharingHelperText(): string
    {
        if (Utils::isTenantEnabled()) {
            return __('data-lens::data-lens.report.share_with_tenant_users_helper');
        }

        return __('data-lens::data-lens.report.share_with_users_helper');
    }

    protected static function saveUsersRelationship(Select $component, CustomReport $record, ?array $state, Get $get, Set $set): void
    {
        if (! Utils::canShare($record)) {
            return;
        }

        $submittedIds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): string => (string) $id, $state ?? []),
            static fn (string $id): bool => $id !== '',
        )));

        $editorId = auth()->check() ? (string) auth()->id() : null;
        $userIds = static::filterAllowedUserIds($submittedIds, $record);
        $usersOnOpen = $get('users_on_open');

        // Without the open snapshot (new report, or if users_on_open was tampered to null),
        // preserve any existing recipients outside the caller's visible scopeUsersQuery()
        // and preserve the current user (who is excluded from the picker).
        if (! is_array($usersOnOpen)) {
            $existingIds = static::sharedUserIds($record);
            $manageableExistingIds = static::filterAllowedUserIds($existingIds, $record);
            $preservedIds = array_diff($existingIds, $manageableExistingIds);

            if ($editorId !== null && in_array($editorId, $existingIds, true)) {
                $preservedIds[] = $editorId;
            }

            // Notifications for new shares come from CustomReportUser's created hook.
            $record->users()->sync(array_values(array_unique([...$preservedIds, ...$userIds])));

            return;
        }

        // Only allow detaching users that are BOTH in the client's open snapshot AND
        // visible under scopeUsersQuery() — preventing tampered `users_on_open` from
        // detaching recipients hidden by a host UserFilterContract.
        $openedIds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): string => (string) $id, $usersOnOpen),
            static fn (string $id): bool => $id !== '',
        )));
        $manageableOpenedIds = static::filterAllowedUserIds($openedIds, $record);

        $added = array_diff($userIds, $manageableOpenedIds);
        $removed = array_diff($manageableOpenedIds, $userIds, $editorId === null ? [] : [$editorId]);

        if ($removed !== []) {
            $record->users()->detach(array_values($removed));
        }

        $toAttach = array_diff($added, static::sharedUserIds($record));

        if ($toAttach !== []) {
            // Notifications for new shares come from CustomReportUser's created hook.
            $record->users()->attach(array_values($toAttach));
        }

        // An edit page stays open after saving, so the next save compares against what was just saved,
        // but only once the save commits: a rolled-back save must be retried in full on the next one.
        $record->getConnection()->afterCommit(fn (): mixed => $set('users_on_open', array_values($userIds)));
    }

    /**
     * Intersect candidate user keys with the server-side scopeUsersQuery() so
     * tampered Livewire state cannot share with users outside the tenant/filter.
     *
     * @param  array<int, string>  $candidateIds
     * @return array<int, string>
     */
    protected static function filterAllowedUserIds(array $candidateIds, CustomReport $record): array
    {
        if ($candidateIds === []) {
            return [];
        }

        $userModel = config('data-lens.user_model');

        if (! is_string($userModel) || ! class_exists($userModel)) {
            return [];
        }

        $query = static::scopeUsersQuery($userModel::query(), $record);
        $qualifiedKey = $query->getModel()->getQualifiedKeyName();

        return array_map(
            static fn (mixed $id): string => (string) $id,
            $query->whereIn($qualifiedKey, $candidateIds)->pluck($qualifiedKey)->all(),
        );
    }

    /**
     * @return array<int, string>
     */
    protected static function sharedUserIds(CustomReport $record): array
    {
        return array_map(
            static fn (mixed $id): string => (string) $id,
            $record->users()->allRelatedIds()->all(),
        );
    }
}

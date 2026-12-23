<?php

declare(strict_types=1);

namespace Padmission\DataLens\Resources;

use ArrayObject;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ReplicateAction;
use Filament\Actions\ViewAction;
use Filament\Panel;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Padmission\DataLens\Columns\Form\FormColumnsBuilder;
use Padmission\DataLens\Data\SettingsData;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Enums\ApiAuthType;
use Padmission\DataLens\Events\CustomReportRemovedFromList;
use Padmission\DataLens\Facades\CustomReports;
use Padmission\DataLens\Filters\Builder\FilterBuilder;
use Padmission\DataLens\Filters\TableRepeater\TableRepeaterFilterBuilder;
use Padmission\DataLens\Resources\CustomReportResource\Components\ApiAccessComponent;
use Padmission\DataLens\Resources\CustomReportResource\Components\BasicInfoComponent;
use Padmission\DataLens\Resources\CustomReportResource\Pages\CreateCustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ListCustomReports;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ManageCustomReportSchedules;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\ResultsRelationManager;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\ResultsRelationManagerWithFilters;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\SchedulesRelationManager;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\SummaryRelationManager;
use Padmission\DataLens\Support\ModelLabelResolver;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Support\Utils;

class CustomReportResource extends Resource
{
    protected static ?string $cluster = null;

    protected static ?string $tenantOwnershipRelationshipName = 'tenant';

    protected static ?string $recordTitleAttribute = 'name';

    public static function isScopedToTenant(): bool
    {
        return Utils::isTenantEnabled();
    }

    public static function getModel(): string
    {
        return DataLens::customReportModel();
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        return $query->where(fn (Builder $query): Builder => $query
            ->where($query->qualifyColumn('is_draft'), false)
            ->orWhere($query->qualifyColumn('creator_id'), auth()->id()));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make(Utils::getResourceLabel() . ' ' . __('data-lens::data-lens.fields.configuration'))
                    ->tabs([
                        Tab::make(__('data-lens::data-lens.tabs.basic_information'))
                            ->icon('heroicon-o-information-circle')
                            ->id('basic_information')
                            ->schema(BasicInfoComponent::getSchema()),

                        Tab::make(__('data-lens::data-lens.tabs.columns'))
                            ->icon('heroicon-o-view-columns')
                            ->visible(fn (Get $get): bool => filled($get('data_model')))
                            ->schema([
                                app(FormColumnsBuilder::class)->build(),
                            ]),

                        Tab::make(__('data-lens::data-lens.tabs.filters'))
                            ->icon('heroicon-o-funnel')
                            ->visible(fn (Get $get): bool => filled($get('data_model')))
                            ->schema([
                                static::getFilterBuilderComponent(),
                            ]),

                        Tab::make(__('data-lens::data-lens.tabs.api_access'))
                            ->icon('heroicon-o-command-line')
                            ->schema(ApiAccessComponent::getSchema())
                            ->visible(fn (?Model $record): bool => Utils::canManageApi($record)
                                && ! config('data-lens.api.hide_auth_ui', false)),
                    ])
                    ->persistTab()
                    ->id('report-configuration-tabs')
                    ->columnSpanFull(),
            ]);
    }

    /**
     * The component that edits a report's filters. Override to customise, or
     * set `data-lens.features.filter_builder.style` to `classic` to keep the
     * filter-group repeater.
     */
    protected static function getFilterBuilderComponent(): Component
    {
        if (Utils::usesOutlineFilterBuilder()) {
            return FilterBuilder::make();
        }

        return (new TableRepeaterFilterBuilder)->build();
    }

    public static function table(Table $table): Table
    {
        return CustomReports::configureTable()(
            $table
                ->modifyQueryUsing(fn (Builder $query, mixed $livewire) => ($livewire instanceof ListCustomReports && $livewire->isAllReportsTabActive())
                    ? $query
                    : $query->where(function (Builder $query): void {
                        $query->where('creator_id', auth()->id());

                        if (Utils::isUserSharingEnabled()) {
                            $pivotTable = config('data-lens.table_names.custom_report_user');
                            $reportsTable = config('data-lens.table_names.custom_reports');

                            $query->orWhereExists(function (\Illuminate\Database\Query\Builder $q) use ($pivotTable, $reportsTable): void {
                                $q->select(DB::raw(1))
                                    ->from($pivotTable)
                                    ->whereColumn("{$pivotTable}.custom_report_id", "{$reportsTable}.id")
                                    ->where("{$pivotTable}.user_id", auth()->id());
                            });
                        }

                        if (Utils::isTenantSharingEnabled()) {
                            $tenantKey = Utils::getTenantKeyName();
                            // TenantResolver also finds the tenant of hosts that scope tenants
                            // themselves and never set a Filament tenant.
                            $tenantId = TenantResolver::getTenantId();

                            if ($tenantId !== null) {
                                $query->orWhere(function (Builder $q) use ($tenantKey, $tenantId): void {
                                    $q->where('shared_with_tenant', true)
                                        ->where($tenantKey, $tenantId);
                                });
                            }
                        }
                    }))
                ->defaultSort('created_at', 'desc')
                ->columns([
                    TextColumn::make('name')
                        ->label(__('data-lens::data-lens.fields.name'))
                        ->searchable(),
                    TextColumn::make('data_model')
                        ->label(__('data-lens::data-lens.fields.data_model'))
                        // Using closure instead of first-class callable - Filament v4 bug
                        ->formatStateUsing(fn ($state): string => is_string($state) && $state !== ''
                            ? ModelLabelResolver::singular($state)
                            : ''),
                    TextColumn::make('shared_with_tenant')
                        ->label(__('data-lens::data-lens.fields.tenant_shared_badge'))
                        ->badge()
                        ->state(fn ($record): ?string => $record->shared_with_tenant
                            ? __('data-lens::data-lens.fields.tenant_shared_badge')
                            : null)
                        ->color('success')
                        ->visible(fn (): bool => Utils::isTenantSharingEnabled()),
                    TextColumn::make('api_enabled')
                        ->label(__('data-lens::data-lens.fields.api_status'))
                        ->searchable(false)
                        ->sortable(false)
                        ->visible(Utils::isApiEnabled(...))
                        ->formatStateUsing(fn ($state, $record): string => match (true) {
                            ! $state => __('data-lens::data-lens.api.disabled'),
                            $record->api_auth_type === ApiAuthType::NONE->value => __('data-lens::data-lens.api.public_api'),
                            $record->api_auth_type === ApiAuthType::API_KEY->value => __('data-lens::data-lens.api.api_key'),
                            $record->api_auth_type === ApiAuthType::SANCTUM->value => __('data-lens::data-lens.api.sanctum'),
                            default => __('data-lens::data-lens.api.unknown')
                        })
                        ->badge()
                        ->color(fn ($state, $record): string => match (true) {
                            ! $state => 'gray',
                            $record->api_auth_type === ApiAuthType::NONE->value => 'warning',
                            $record->api_auth_type === ApiAuthType::API_KEY->value => 'success',
                            $record->api_auth_type === ApiAuthType::SANCTUM->value => 'primary',
                            default => 'gray'
                        }),
                    TextColumn::make('created_at')
                        ->dateTime(Utils::getDefaultDateTimeFormat())
                        ->timezone(Utils::getCurrentTimezone())
                        ->sortable(),
                ])
                ->filters([
                    TernaryFilter::make('is_draft')
                        ->label(__('data-lens::data-lens.builder.filter.label'))
                        ->placeholder(__('data-lens::data-lens.builder.filter.all'))
                        ->trueLabel(__('data-lens::data-lens.builder.filter.drafts_only'))
                        ->falseLabel(__('data-lens::data-lens.builder.filter.saved_reports'))
                        // A searchable select hides its placeholder, which is the only way back to All.
                        ->searchable(false)
                        ->default(false),
                ])
                ->recordActions([
                    ViewAction::make(),

                    ReplicateAction::make()
                        ->label(__('data-lens::data-lens.actions.duplicate'))
                        ->icon('heroicon-o-document-duplicate')
                        ->color('primary')
                        ->hidden(fn (Model $record): bool => (bool) $record->getAttribute('is_draft'))
                        ->authorize(fn (Model $record): bool => static::canCreate()
                            && static::canView($record)
                            && Utils::checkPolicyOrAllow('replicate', $record))
                        ->requiresConfirmation()
                        ->modalHeading(__('data-lens::data-lens.actions.duplicate') . ' ' . Utils::getResourceLabel())
                        ->modalDescription(__('data-lens::data-lens.messages.confirm_duplicate'))
                        ->modalSubmitActionLabel(__('data-lens::data-lens.actions.duplicate'))
                        ->excludeAttributes(['id', 'api_uuid', 'is_draft', 'draft_of_id', 'tenant_share_announced_at', 'created_at', 'updated_at'])
                        ->mutateRecordDataUsing(function (array $data): array {
                            // Update the name to indicate it's a copy
                            $data['name'] .= ' (Copy)';

                            // Set the creator to current user
                            $data['creator_id'] = auth()->id();

                            // The copy belongs only to the person who made it, so it starts unshared and without the original's API access.
                            if (array_key_exists('shared_with_tenant', $data)) {
                                $data['shared_with_tenant'] = Utils::isAutoShareWithTenant();
                            }

                            $data['settings'] = static::withoutApiSettings($data['settings'] ?? null);

                            return $data;
                        })
                        ->successNotificationTitle(__('data-lens::data-lens.messages.report_duplicated'))
                        ->successRedirectUrl(fn ($replica): string => static::getUrl('view', ['record' => $replica])),

                    static::removeFromListAction(),

                    DeleteAction::make()
                        ->requiresConfirmation()
                        ->modalHeading(fn ($record): string => $record->api_enabled
                            ? __('data-lens::data-lens.actions.delete') . ' ' . __('data-lens::data-lens.api.enabled') . ' ' . Utils::getResourceLabel()
                            : __('data-lens::data-lens.actions.delete') . ' ' . Utils::getResourceLabel())
                        ->modalDescription(fn ($record): string => $record->api_enabled
                            ? __('data-lens::data-lens.messages.confirm_delete_api_enabled')
                            : __('data-lens::data-lens.messages.confirm_delete'))
                        ->modalSubmitActionLabel(__('data-lens::data-lens.actions.delete') . ' ' . Utils::getResourceLabel()),
                ])
                ->toolbarActions([
                    static::deleteBulkAction(),
                ])
                ->emptyStateIcon('heroicon-o-chart-bar')
                ->emptyStateActions([
                    CreateAction::make(),
                ])
        );
    }

    public static function removeFromListAction(): Action
    {
        return Action::make('removeFromList')
            ->label(__('data-lens::data-lens.actions.remove_from_list'))
            ->icon('heroicon-o-eye-slash')
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading(__('data-lens::data-lens.actions.remove_from_list'))
            ->modalDescription(__('data-lens::data-lens.messages.confirm_remove_from_list'))
            ->modalSubmitActionLabel(__('data-lens::data-lens.actions.remove_from_list'))
            ->visible(fn (Model $record): bool => Utils::canRemoveFromList($record))
            ->authorize(fn (Model $record): bool => Utils::canRemoveFromList($record))
            ->action(function (Model $record): void {
                if ($record->users()->detach(auth()->id()) > 0) {
                    CustomReportRemovedFromList::dispatch($record, auth()->user());
                }
            })
            ->successNotificationTitle(__('data-lens::data-lens.messages.report_removed_from_list'));
    }

    /**
     * Bulk actions only check deleteAny by default, so each selected report must also pass delete.
     * The decision is the same Gate::inspect() as authorizeIndividualRecords('delete'), but it is
     * returned as a bool so every refusal reaches the message that names the skipped reports.
     */
    public static function deleteBulkAction(): DeleteBulkAction
    {
        $deniedReportNames = new ArrayObject;

        return DeleteBulkAction::make()
            ->authorizeIndividualRecords(function (Model $record) use ($deniedReportNames): bool {
                if (Gate::inspect('delete', Arr::wrap($record))->allowed()) {
                    return true;
                }

                $deniedReportNames[$record->getKey()] = (string) $record->getAttribute('name');

                return false;
            })
            ->missingBulkAuthorizationFailureNotificationMessage(
                fn (): string => static::describeSkippedReports($deniedReportNames->getArrayCopy()),
            );
    }

    /**
     * @param  array<int|string, string>  $reportNames
     */
    protected static function describeSkippedReports(array $reportNames): string
    {
        $shownLimit = 5;

        // Filament renders a notification body as HTML, so each name is escaped to show as typed.
        $reports = collect($reportNames)
            ->take($shownLimit)
            ->map(fn (string $name): string => '"' . e($name) . '"')
            ->implode(', ');

        $hiddenCount = count($reportNames) - $shownLimit;

        if ($hiddenCount > 0) {
            $reports = __('data-lens::data-lens.messages.bulk_delete_skipped_more', [
                'reports' => $reports,
                'count' => $hiddenCount,
            ]);
        }

        return __('data-lens::data-lens.messages.bulk_delete_skipped', ['reports' => $reports]);
    }

    protected static function withoutApiSettings(mixed $settings): mixed
    {
        if ($settings instanceof SettingsData) {
            return new SettingsData(filters: $settings->filters);
        }

        if (is_string($settings)) {
            $settings = json_decode($settings, true);
        }

        if (is_array($settings)) {
            unset($settings['api']);
        }

        return $settings;
    }

    public static function getPages(): array
    {
        $pages = [
            'index' => ListCustomReports::route('/'),
            'create' => CreateCustomReport::route('/create'),
            'view' => ViewCustomReport::route('/{record}'),
        ];

        if (Utils::getSchedulingEnabled()) {
            $pages['schedules'] = ManageCustomReportSchedules::route('/{record}/schedules');
        }

        return $pages;
    }

    public static function getRelations(): array
    {
        $relations = [SummaryRelationManager::class];

        if (Utils::integrationAdvancedTablesEnabled()) {
            $relations[] = ResultsRelationManagerWithFilters::class;
        } else {
            $relations[] = ResultsRelationManager::class;
        }

        if (Utils::getSchedulingEnabled()) {
            $relations[] = SchedulesRelationManager::class;
        }

        return $relations;
    }

    public static function configureCluster(?string $cluster): void
    {
        static::$cluster = $cluster;
    }

    public static function getCluster(): ?string
    {
        return Utils::getCluster() ?? static::$cluster;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return Utils::shouldRegisterNavigation();
    }

    public static function getNavigationGroup(): ?string
    {
        return Utils::getNavigationGroup();
    }

    public static function getNavigationLabel(): string
    {
        return Utils::getNavigationLabel();
    }

    public static function getNavigationIcon(): string
    {
        return Utils::getNavigationIcon();
    }

    public static function getNavigationSort(): ?int
    {
        return Utils::getNavigationSort();
    }

    public static function getSlug(?Panel $panel = null): string
    {
        // If panel is provided, try to get the plugin from it
        if ($panel instanceof Panel) {
            $plugin = $panel->getPlugin('data-lens');
            if ($plugin instanceof DataLensPlugin) {
                return $plugin->getSlug();
            }
        }

        // Fall back to Utils method which tries to get from current panel
        return Utils::getSlug();
    }
}

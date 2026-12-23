<?php

declare(strict_types=1);

namespace Padmission\DataLens\Builder;

use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Padmission\DataLens\Casts\ColumnDataCast;
use Padmission\DataLens\Contracts\FilterAllowlist;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Data\FilterSettingsData;
use Padmission\DataLens\Data\SettingsData;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\LogicOperator;
use Padmission\DataLens\Enums\ScheduleStatus;
use Padmission\DataLens\Filters\Builder\FilterTree;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportRevision;
use Padmission\DataLens\Models\DataLensDashboardWidgetConfiguration;
use Padmission\DataLens\Services\CacheManager;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Support\Utils;
use Spatie\LaravelData\DataCollection;

class ReportWriter
{
    private const array DEFINITION_SUMMARY_COLUMNS = ['id', 'custom_report_id', 'name', 'configuration', 'cached_data', 'cached_at', 'created_at', 'updated_at'];

    private const array COPIED_SUMMARY_ATTRIBUTES = ['name', 'configuration', 'processing_strategy', 'cache_enabled', 'widget_configurations'];

    public function __construct(
        private readonly ReportDefinitionValidator $validator,
        private readonly ReportInspector $inspector,
        private readonly ReportDataService $reportData,
        private readonly ReportChangeSummary $changes,
    ) {}

    /**
     * @throws InvalidReportDefinition
     */
    public function createDraft(Model $user, string $name, ReportDefinition $definition, ?FilterAllowlist $allowlist = null): ReportChangeResult
    {
        $this->assertTenantResolved();
        $this->assertSummariesBelongTo([], $definition);

        $rowCount = $this->validator->validateAndCount($definition, $allowlist);
        $lines = $this->changes->lines(null, $definition);

        $draft = DataLens::newCustomReportModel();

        $revisionId = $draft->getConnection()->transaction(function () use ($draft, $user, $name, $definition, $lines): int {
            $storage = $definition->toArray();

            $draft->fill([
                'name' => $name,
                'data_model' => $definition->dataModel,
                'columns' => $storage['columns'],
                'filters' => $storage['filter_groups'],
                'settings' => ['filters' => ['global_logic_operator' => FilterTree::OR], 'api' => ['enabled' => false]],
                'creator_id' => $user->getKey(),
                'is_draft' => true,
                'shared_with_tenant' => false,
                ...(Utils::isTenantEnabled() ? [Utils::getTenantKeyName() => TenantResolver::getTenantId()] : []),
            ]);
            $draft->save();

            $this->syncSummaries($draft, $definition);

            return $this->storeRevision($draft, $this->inspector->definitionOf($draft), $lines, $user);
        });

        return new ReportChangeResult($draft->fresh(), $revisionId, $lines, $rowCount);
    }

    /**
     * @throws InvalidReportDefinition
     * @throws NotADraft
     * @throws AuthorizationException
     */
    public function apply(CustomReport $draft, ReportDefinition $definition, Model $user, ?FilterAllowlist $allowlist = null): ReportChangeResult
    {
        return $this->change($draft, $user, function (CustomReport $locked) use ($definition, $allowlist): array {
            $this->assertSummariesBelongTo($locked->summaries()->pluck('id')->all(), $definition);

            return [$definition, [], $this->validator->validateAndCount($definition, $allowlist, $this->globalLogicOf($locked), $locked)];
        });
    }

    /**
     * @throws InvalidReportDefinition
     * @throws NotADraft
     * @throws AuthorizationException
     */
    public function undo(CustomReport $draft, int $revisionId, Model $user, ?int $expectedNewestRevisionId = null): ReportChangeResult
    {
        return $this->change($draft, $user, function (CustomReport $locked) use ($revisionId, $expectedNewestRevisionId): array {
            if ($expectedNewestRevisionId !== null) {
                $this->assertUnchangedSince($locked, $expectedNewestRevisionId);
            }

            $stored = $locked->revisions()->findOrFail($revisionId)->getAttribute('definition');
            $definition = ReportDefinition::from($stored);

            return [
                $definition,
                $stored['summary_records'] ?? [],
                $this->validator->validateAndCount($definition, null, $this->globalLogicOf($locked), $locked),
            ];
        }, $expectedNewestRevisionId === null ? 'changed_while_checking' : 'undo_stale');
    }

    /**
     * @throws AuthorizationException
     * @throws InvalidReportDefinition
     */
    public function workingCopyFor(CustomReport $original, Model $user): CustomReport
    {
        return $original->getConnection()->transaction(function () use ($original, $user): CustomReport {
            $locked = $original->newQuery()->lockForUpdate()->findOrFail($original->getKey());

            $this->assertInCurrentTenant($locked);

            if (! Gate::forUser($user)->allows('view', $locked)) {
                throw new AuthorizationException;
            }

            if ($locked->getAttribute('is_draft')) {
                return $this->ownDraft($locked, $user);
            }

            $this->assertInCurrentTenant($locked);

            if (! $locked->isAccessibleBy($user)) {
                throw new AuthorizationException;
            }

            $this->validator->assertModelAllowed((string) $locked->getAttribute('data_model'));

            $existing = $locked->workingCopies()->where('creator_id', $user->getKey())->first();

            return $existing instanceof CustomReport ? $existing : $this->createWorkingCopy($locked, $user);
        });
    }

    /**
     * @throws NotADraft
     * @throws AuthorizationException
     * @throws SummaryDependencyBroken
     * @throws OriginalChangedSinceCopy
     * @throws InvalidReportDefinition
     */
    public function publish(CustomReport $draft, Model $user, ?string $name = null): CustomReport
    {
        $connection = $draft->getConnection();

        return $connection->transaction(function () use ($draft, $user, $name, $connection): CustomReport {
            $locked = $this->lockPublishable($draft, $user);
            $original = $locked->getAttribute('draft_of_id') === null
                ? null
                : $locked->newQuery()->lockForUpdate()->find($locked->getAttribute('draft_of_id'));

            if ($original === null) {
                return $this->promote($locked, $name);
            }

            if (! Gate::forUser($user)->allows('view', $original)) {
                throw new AuthorizationException(__('data-lens::data-lens.builder.errors.original_not_accessible'));
            }

            if ((string) $original->getAttribute('creator_id') !== (string) $user->getKey()) {
                if (! $original->isAccessibleBy($user)) {
                    throw new AuthorizationException(__('data-lens::data-lens.builder.errors.original_not_accessible'));
                }

                return $this->promote($locked, $name ?? __('data-lens::data-lens.builder.copy_of', ['name' => $original->getAttribute('name')]));
            }

            if ($this->originalChangedSince($original, $locked)) {
                throw new OriginalChangedSinceCopy((string) $original->getAttribute('name'));
            }

            $this->assertSummariesSurvive($original, $locked);

            $copyId = $locked->getKey();
            $summaryIds = $this->overwrite($original, $locked, $name);

            $connection->afterCommit(function () use ($original, $summaryIds, $copyId): void {
                $this->invalidateCaches($original, $summaryIds);
                CacheManager::clearReportCache($copyId);
            });

            return $original->fresh();
        });
    }

    /**
     * @throws NotADraft
     * @throws AuthorizationException
     * @throws InvalidReportDefinition
     */
    public function publishAsNew(CustomReport $draft, Model $user, string $name): CustomReport
    {
        return $draft->getConnection()->transaction(
            fn (): CustomReport => $this->promote($this->lockPublishable($draft, $user), $name),
        );
    }

    /**
     * @throws NotADraft
     * @throws AuthorizationException
     * @throws InvalidReportDefinition
     */
    public function discard(CustomReport $draft, Model $user): void
    {
        $draft->getConnection()->transaction(function () use ($draft, $user): void {
            $this->deleteDraftAndCache($this->lockChangeable($draft, $user));
        });
    }

    /**
     * @return Builder<CustomReport>
     */
    public function abandonedDrafts(CarbonInterface $cutoff): Builder
    {
        return $this->withoutTenantScopes(DataLens::newCustomReportModel())
            ->where('is_draft', true)
            ->where('updated_at', '<', $cutoff);
    }

    public function discardAbandoned(CustomReport $draft, CarbonInterface $cutoff): bool
    {
        return $draft->getConnection()->transaction(function () use ($draft, $cutoff): bool {
            $locked = $this->withoutTenantScopes($draft)->lockForUpdate()->find($draft->getKey());

            if ($locked === null || ! $locked->getAttribute('is_draft') || $locked->getAttribute('updated_at')->gte($cutoff)) {
                return false;
            }

            $this->deleteDraftAndCache($locked);

            return true;
        });
    }

    public function impactOf(CustomReport $original): ReportImpact
    {
        $userModel = config('data-lens.user_model');
        $userKey = (new $userModel)->getKeyName();

        $people = collect($original->users()->pluck((new $userModel)->getQualifiedKeyName())->all());

        if (Utils::isTenantSharingEnabled() && $original->getAttribute('shared_with_tenant')) {
            $people = $people->merge($original->tenantMembers()?->pluck($userKey)->all() ?? []);
        }

        return new ReportImpact(
            sharedUsers: $people
                ->reject(fn (mixed $id): bool => (string) $id === (string) $original->getAttribute('creator_id'))
                ->unique()
                ->count(),
            schedules: $original->schedules()->where('status', ScheduleStatus::ACTIVE->value)->count(),
            summaries: $original->summaries()->count(),
            dashboardWidgets: DataLensDashboardWidgetConfiguration::query()->where('custom_report_id', $original->getKey())->count(),
            apiEnabled: $original->getApiSettings()->enabled,
        );
    }

    private function ownDraft(CustomReport $draft, Model $user): CustomReport
    {
        if ((string) $draft->getAttribute('creator_id') !== (string) $user->getKey()) {
            throw new AuthorizationException;
        }

        return $draft;
    }

    private function createWorkingCopy(CustomReport $original, Model $user): CustomReport
    {
        $copy = DataLens::newCustomReportModel();

        $copy->fill([
            'name' => $original->getAttribute('name'),
            'data_model' => $original->getAttribute('data_model'),
            'columns' => $this->storedArray($original, 'columns'),
            'filters' => $this->storedArray($original, 'filters'),
            'settings' => ['filters' => ['global_logic_operator' => $this->globalLogicOf($original)], 'api' => ['enabled' => false]],
            'panel_id' => $original->getAttribute('panel_id'),
            'creator_id' => $user->getKey(),
            'is_draft' => true,
            'draft_of_id' => $original->getKey(),
            'source_fingerprint' => $this->fingerprintOf($original),
            'shared_with_tenant' => false,
            ...(Utils::isTenantEnabled() ? [Utils::getTenantKeyName() => $original->getAttribute(Utils::getTenantKeyName())] : []),
        ]);
        $copy->save();

        foreach ($original->summaries()->orderBy('id')->get() as $summary) {
            $copy->summaries()->create([...$summary->only(self::COPIED_SUMMARY_ATTRIBUTES), 'source_summary_id' => $summary->getKey()]);
        }

        return $copy->fresh();
    }

    private function originalChangedSince(CustomReport $original, CustomReport $copy): bool
    {
        $fingerprint = $copy->getAttribute('source_fingerprint');

        // Copies made before the fingerprint column existed only know when they were made.
        if (! is_string($fingerprint) || $fingerprint === '') {
            return (bool) $original->getAttribute('updated_at')?->greaterThan($copy->getAttribute('created_at'));
        }

        return ! hash_equals($fingerprint, $this->fingerprintOf($original));
    }

    /**
     * What Save changes writes over: the definition, the global filter logic, the name and
     * every copied summary attribute. Sharing and the API are kept on save, so they are left out.
     */
    private function fingerprintOf(CustomReport $report): string
    {
        $summaries = $report->summaries()->orderBy('id')->get()
            ->map(fn (Model $summary): array => [$summary->getKey(), $summary->only(self::COPIED_SUMMARY_ATTRIBUTES)])
            ->all();

        return hash('sha256', json_encode($this->sortedByKey(json_decode(json_encode([
            $this->inspector->definitionOf($report)->toComparableArray(),
            $this->globalLogicOf($report),
            (string) $report->getAttribute('name'),
            $summaries,
        ], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR));
    }

    private function sortedByKey(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map($this->sortedByKey(...), $value);
    }

    private function lockChangeable(CustomReport $draft, Model $user): CustomReport
    {
        $locked = $draft->newQuery()->lockForUpdate()->findOrFail($draft->getKey());

        $this->assertChangeable($locked, $user);

        return $locked;
    }

    /**
     * @throws InvalidReportDefinition
     */
    private function lockPublishable(CustomReport $draft, Model $user): CustomReport
    {
        $locked = $this->lockChangeable($draft, $user);

        $this->validator->assertModelAllowed((string) $locked->getAttribute('data_model'));

        return $locked;
    }

    private function promote(CustomReport $locked, ?string $name): CustomReport
    {
        $locked->update([
            'is_draft' => false,
            'draft_of_id' => null,
            ...($name === null ? [] : ['name' => $name]),
            ...(Utils::isAutoShareWithTenant() ? ['shared_with_tenant' => true] : []),
        ]);

        $locked->summaries()->update(['source_summary_id' => null]);
        CustomReportRevision::query()->where('custom_report_id', $locked->getKey())->delete();

        return $locked->fresh();
    }

    /**
     * @return array<int, int>
     */
    private function overwrite(CustomReport $original, CustomReport $copy, ?string $name): array
    {
        $original->update([
            'data_model' => $copy->getAttribute('data_model'),
            'columns' => $this->storedArray($copy, 'columns'),
            'filters' => $this->storedArray($copy, 'filters'),
            'settings' => new SettingsData(
                filters: new FilterSettingsData(LogicOperator::from($this->globalLogicOf($copy))),
                api: $original->getAttribute('settings')?->api,
            ),
            'name' => $name ?? $copy->getAttribute('name'),
        ]);

        $remaining = $original->summaries()->get()->keyBy(fn (Model $summary): mixed => $summary->getKey());
        $kept = [];

        foreach ($copy->summaries()->orderBy('id')->get() as $summary) {
            $sourceId = $summary->getAttribute('source_summary_id');
            $target = $sourceId === null ? null : $remaining->pull($sourceId);

            if ($target === null) {
                $kept[] = $original->summaries()->create($summary->only(self::COPIED_SUMMARY_ATTRIBUTES))->getKey();

                continue;
            }

            $target->update($summary->only(self::COPIED_SUMMARY_ATTRIBUTES));
            $kept[] = $target->getKey();
        }

        $remaining->each(fn (Model $summary): ?bool => $summary->delete());

        $this->deleteDraft($copy);

        return $kept;
    }

    private function deleteDraft(CustomReport $draft): void
    {
        $draft->summaries()->get()->each(fn (Model $summary): ?bool => $summary->delete());

        $draft->delete();
    }

    /**
     * @return Builder<CustomReport>
     */
    private function withoutTenantScopes(CustomReport $model): Builder
    {
        return $model->newQuery()->withoutGlobalScopes(
            array_diff(array_keys($model->getGlobalScopes()), [SoftDeletingScope::class]),
        );
    }

    private function deleteDraftAndCache(CustomReport $locked): void
    {
        $this->deleteDraft($locked);

        $locked->getConnection()->afterCommit(fn () => CacheManager::clearReportCache($locked->getKey()));
    }

    private function assertSummariesSurvive(CustomReport $original, CustomReport $copy): void
    {
        $originalOptions = $this->storedFieldOptions($original);
        $removed = array_diff_key($originalOptions, $this->storedFieldOptions($copy));
        $missing = [];

        if ($removed === []) {
            return;
        }

        foreach ($copy->summaries()->orderBy('id')->get() as $summary) {
            $definition = new SummaryDefinition($summary->getKey(), (string) $summary->getAttribute('name'), (array) $summary->getAttribute('configuration'));

            $gone = array_filter(
                array_column($definition->fieldPaths(), 'field'),
                fn (string $path): bool => array_key_exists(SummaryDefinition::optionKey($path), $removed),
            );

            if ($gone !== []) {
                $missing[(string) $summary->getAttribute('name')] = array_values(array_unique($gone));
            }
        }

        if ($missing !== []) {
            throw new SummaryDependencyBroken($missing, $originalOptions);
        }
    }

    /**
     * @return array<string, string>
     */
    private function storedFieldOptions(CustomReport $report): array
    {
        $standIn = new class extends Model {};

        $standIn->forceFill([
            'data_model' => $report->getAttribute('data_model'),
            'columns' => ColumnData::collect(ColumnDataCast::normalizeRows($this->storedArray($report, 'columns')), DataCollection::class),
        ]);

        return $this->reportData->summaryFieldOptions($standIn);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function storedArray(CustomReport $report, string $attribute): array
    {
        $decoded = json_decode((string) $report->getRawOriginal($attribute), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  callable(CustomReport): array{0: ReportDefinition, 1: array<int|string, array<string, mixed>>, 2: int}  $prepare
     */
    private function change(CustomReport $draft, Model $user, callable $prepare, string $changedMeanwhile = 'changed_while_checking'): ReportChangeResult
    {
        $connection = $draft->getConnection();

        // Validation counts and samples the data model, so it runs before the row lock; the lock then refuses a draft that changed meanwhile.
        $snapshot = $draft->newQuery()->findOrFail($draft->getKey());
        $this->assertChangeable($snapshot, $user);
        $version = $this->versionOf($snapshot);
        [$definition, $records, $rowCount] = $prepare($snapshot);

        return $connection->transaction(function () use ($draft, $user, $definition, $records, $rowCount, $version, $changedMeanwhile, $connection): ReportChangeResult {
            $locked = $draft->newQuery()->lockForUpdate()->findOrFail($draft->getKey());

            $this->assertChangeable($locked, $user);

            if (! hash_equals($version, $this->versionOf($locked))) {
                throw InvalidReportDefinition::because(__("data-lens::data-lens.builder.errors.{$changedMeanwhile}"));
            }

            $current = $this->inspector->definitionOf($locked);
            $lines = $this->changes->lines($current, $definition, $this->globalLogicOf($locked));
            $revisionId = $this->storeRevision($locked, $current, $lines, $user);
            $storage = $definition->toArray();

            $locked->update([
                'data_model' => $definition->dataModel,
                'columns' => $storage['columns'],
                'filters' => $storage['filter_groups'],
            ]);

            $summaryIds = $this->syncSummaries($locked, $definition, $records);
            $locked->touch();
            $this->stampRevisionAtDraftTime($locked, $revisionId);

            $connection->afterCommit(fn () => $this->invalidateCaches($locked, $summaryIds));

            return new ReportChangeResult($locked->fresh(), $revisionId, $lines, $rowCount);
        });
    }

    private function versionOf(CustomReport $draft): string
    {
        return hash('sha256', json_encode([$this->fingerprintOf($draft), $draft->revisions()->max('id')], JSON_THROW_ON_ERROR));
    }

    private function assertUnchangedSince(CustomReport $locked, int $expectedNewestRevisionId): void
    {
        $newest = $locked->revisions()->reorder('id', 'desc')->first();

        if ($newest?->getKey() !== $expectedNewestRevisionId || $locked->getAttribute('updated_at')?->greaterThan($newest->getAttribute('created_at'))) {
            throw InvalidReportDefinition::because(__('data-lens::data-lens.builder.errors.undo_stale'));
        }
    }

    private function stampRevisionAtDraftTime(CustomReport $locked, int $revisionId): void
    {
        $locked->revisions()->whereKey($revisionId)->update([
            'created_at' => $locked->newQuery()->whereKey($locked->getKey())->value('updated_at'),
        ]);
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function storeRevision(CustomReport $draft, ReportDefinition $definition, array $lines, Model $user): int
    {
        return $draft->revisions()->create([
            'definition' => [...$definition->toArray(), 'summary_records' => $this->summaryRecords($draft)],
            'change_summary' => $lines,
            'created_by' => $user->getKey(),
        ])->getKey();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function summaryRecords(CustomReport $draft): array
    {
        $records = [];

        foreach ($draft->summaries()->orderBy('id')->get() as $summary) {
            $records[$summary->getKey()] = Arr::except($summary->setAppends([])->setHidden([])->setVisible([])->attributesToArray(), self::DEFINITION_SUMMARY_COLUMNS);
        }

        return $records;
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $records
     * @return array<int, int>
     */
    private function syncSummaries(CustomReport $draft, ReportDefinition $definition, array $records = []): array
    {
        $existing = $draft->summaries()->get()->keyBy(fn (Model $summary): mixed => $summary->getKey());
        $kept = [];

        foreach ($definition->summaries as $summary) {
            $attributes = ['name' => $summary->name, 'configuration' => $summary->configuration];
            $model = $summary->id === null ? null : $existing->get($summary->id);

            if ($model === null) {
                $kept[] = $this->createSummary($draft, $summary, $attributes, $records)->getKey();

                continue;
            }

            $model->update($attributes);
            $kept[] = $model->getKey();
        }

        $existing->reject(fn (Model $summary): bool => in_array($summary->getKey(), $kept, true))
            ->each(fn (Model $summary): ?bool => $summary->delete());

        return array_values(array_unique([...$existing->keys()->all(), ...$kept]));
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int|string, array<string, mixed>>  $records
     */
    private function createSummary(CustomReport $draft, SummaryDefinition $summary, array $attributes, array $records): Model
    {
        $record = $summary->id === null ? null : ($records[$summary->id] ?? null);

        if ($record === null) {
            return $draft->summaries()->create($attributes);
        }

        $model = DataLens::customReportSummaryModel();
        $record = Arr::except($record, ['id']);

        if (isset($record['source_summary_id']) && ! $model::query()->whereKey($record['source_summary_id'])->exists()) {
            $record['source_summary_id'] = null;
        }

        $idIsFree = ! $model::query()->whereKey($summary->id)->exists();

        return $draft->summaries()->forceCreate([...$record, ...$attributes, ...($idIsFree ? ['id' => $summary->id] : [])]);
    }

    /**
     * @param  array<int, int>  $summaryIds
     */
    private function invalidateCaches(CustomReport $draft, array $summaryIds): void
    {
        DataLens::customReportSummaryModel()::query()
            ->whereKey($summaryIds)
            ->update(['cached_data' => null, 'cached_at' => null]);

        foreach ($summaryIds as $summaryId) {
            CacheManager::clearSummaryCache($summaryId);
        }

        CacheManager::clearReportCache($draft->getKey());
    }

    private function globalLogicOf(CustomReport $draft): string
    {
        return $draft->settings?->filters?->globalLogicOperator->value ?? FilterTree::OR;
    }

    /**
     * @param  array<int, int>  $draftSummaryIds
     */
    private function assertSummariesBelongTo(array $draftSummaryIds, ReportDefinition $definition): void
    {
        foreach ($definition->summaries as $summary) {
            if ($summary->id !== null && ! in_array($summary->id, $draftSummaryIds, true)) {
                throw InvalidReportDefinition::because(
                    __('data-lens::data-lens.builder.errors.unknown_summary', ['name' => $summary->name]),
                );
            }
        }
    }

    private function assertChangeable(CustomReport $draft, Model $user): void
    {
        if (! $draft->getAttribute('is_draft')) {
            throw NotADraft::create();
        }

        if ((string) $draft->getAttribute('creator_id') !== (string) $user->getKey()) {
            throw new AuthorizationException;
        }

        $this->assertInCurrentTenant($draft);
    }

    private function assertInCurrentTenant(CustomReport $report): void
    {
        $this->assertTenantResolved();

        if (Utils::isTenantEnabled() && (string) $report->getAttribute(Utils::getTenantKeyName()) !== (string) TenantResolver::getTenantId()) {
            throw InvalidReportDefinition::because(__('data-lens::data-lens.builder.errors.other_workspace'));
        }
    }

    private function assertTenantResolved(): void
    {
        if (Utils::isTenantEnabled() && TenantResolver::getTenantId() === null) {
            throw InvalidReportDefinition::because(__('data-lens::data-lens.builder.errors.tenant_required_to_change'));
        }
    }
}

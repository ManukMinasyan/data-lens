<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Cache\Events\CacheFlushed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Padmission\DataLens\Builder\InvalidReportDefinition;
use Padmission\DataLens\Builder\NotADraft;
use Padmission\DataLens\Builder\OriginalChangedSinceCopy;
use Padmission\DataLens\Builder\ReportChangeResult;
use Padmission\DataLens\Builder\ReportDefinition;
use Padmission\DataLens\Builder\ReportImpact;
use Padmission\DataLens\Builder\ReportInspector;
use Padmission\DataLens\Builder\ReportWriter;
use Padmission\DataLens\Builder\SummaryDependencyBroken;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Enums\ScheduleStatus;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportRevision;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Models\DataLensDashboardWidgetConfiguration;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Tests\Fixtures\Models\CustomReport as HostCustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\Tenant;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app()->setBasePath(dirname(__DIR__, 3));
    Filament::setCurrentPanel(Filament::getPanel('test'));

    DataLensPlugin::get()->modelDirectories([dirname(__DIR__, 2) . '/Fixtures/Models']);

    $this->creator = User::factory()->create();
    $this->recipient = User::factory()->create();
});

function publishWriter(): ReportWriter
{
    return app(ReportWriter::class);
}

function publishColumn(string $path): array
{
    $segments = explode('.', $path);
    $field = array_pop($segments);

    return [
        'field' => $field,
        'label' => str($field)->headline()->toString(),
        'type' => 'text',
        'classification' => 'simple',
        'relationship' => $segments === [] ? null : implode('.', $segments),
    ];
}

function publishDefinition(array $columns, array $summaries = []): ReportDefinition
{
    return ReportDefinition::from([
        'data_model' => Post::class,
        'columns' => array_map(fn (array | string $column): array => is_array($column) ? $column : publishColumn($column), $columns),
        'filter_groups' => [],
        'summaries' => $summaries,
    ]);
}

function publishSummary(string $name, ?int $id = null, string $groupField = 'user.name'): array
{
    return [
        'id' => $id,
        'name' => $name,
        'configuration' => ['grouping' => ['columns' => [['field_name' => $groupField]]], 'aggregations' => []],
    ];
}

function savedReport(User $creator, string $name = 'Sales', array $columns = ['title', 'user.name'], ?array $summaries = null): CustomReport
{
    $draft = publishWriter()->createDraft(
        $creator,
        $name,
        publishDefinition($columns, $summaries ?? [publishSummary('By author')]),
    )->report;

    return publishWriter()->publish($draft, $creator);
}

function applyTo(CustomReport $draft, User $user, ReportDefinition $definition): CustomReport
{
    return publishWriter()->apply($draft, $definition, $user)->report;
}

function storeIdlessFilters(CustomReport $report, string $operator = 'is_not_null'): void
{
    $condition = fn (string $field): array => ['type' => 'field_expression', 'data' => ['field' => $field, 'operator' => $operator, 'value' => null, 'value_start' => null, 'value_end' => null]];

    DB::table($report->getTable())->where('id', $report->id)->update(['filters' => json_encode([[
        'type' => 'filter_group',
        'data' => ['logic_operator' => 'and', 'expressions' => [
            $condition('title'),
            ['type' => 'relationship_expression', 'data' => ['type' => 'has', 'parent_relationship' => 'user', 'child_relationship' => null, 'fields' => [$condition('name')]]],
        ]],
    ]])]);
}

function publishTenantSetup(int $tenantId): void
{
    config([
        'data-lens.tenant_aware' => true,
        'data-lens.cache.tenant_resolver' => fn (): int => $tenantId,
    ]);
}

it('copies a report into a private working copy', function (): void {
    $original = savedReport($this->creator);
    $original->forceFill(['shared_with_tenant' => true, 'settings' => ['filters' => ['global_logic_operator' => 'and'], 'api' => ['enabled' => true]]])->save();
    $original->users()->attach($this->recipient);
    CustomReportSchedule::factory()->create(['custom_report_id' => $original->id]);
    $originalSummary = $original->summaries()->first();
    $originalSummary->update(['cached_data' => ['rows' => [1]], 'cache_enabled' => false, 'widget_configurations' => [['id' => 'w1']]]);
    $originalUuid = $original->fresh()->api_uuid;

    $copy = publishWriter()->workingCopyFor($original->fresh(), $this->creator);
    $copySummary = $copy->summaries()->first();

    expect($copy->id)->not->toBe($original->id)
        ->and($copy->fresh()->is_draft)->toBeTrue()
        ->and($copy->draft_of_id)->toBe($original->id)
        ->and($copy->name)->toBe('Sales')
        ->and($copy->creator_id)->toBe($this->creator->id)
        ->and($copy->api_uuid)->not->toBe($originalUuid)
        ->and($copy->getApiSettings()->enabled)->toBeFalse()
        ->and($copy->settings->filters->globalLogicOperator->value)->toBe('and')
        ->and($copy->shared_with_tenant)->toBeFalsy()
        ->and($copy->users)->toBeEmpty()
        ->and($copy->schedules)->toBeEmpty()
        ->and($copy->getRawOriginal('columns'))->toBe($original->getRawOriginal('columns'))
        ->and($copySummary->name)->toBe('By author')
        ->and($copySummary->source_summary_id)->toBe($originalSummary->id)
        ->and($copySummary->cache_enabled)->toBeFalse()
        ->and($copySummary->widget_configurations)->toBe([['id' => 'w1']])
        ->and($copySummary->cached_data)->toBeNull();
});

it('returns the same working copy on a second call', function (): void {
    $original = savedReport($this->creator);

    $first = publishWriter()->workingCopyFor($original, $this->creator);
    $second = publishWriter()->workingCopyFor($original->fresh(), $this->creator);

    expect($second->id)->toBe($first->id)
        ->and(CustomReport::query()->where('draft_of_id', $original->id)->count())->toBe(1);
});

it('returns a draft unchanged when its creator asks for a working copy', function (): void {
    $draft = publishWriter()->createDraft($this->creator, 'Payments', publishDefinition(['title']))->report;

    expect(publishWriter()->workingCopyFor($draft, $this->creator)->id)->toBe($draft->id)
        ->and(fn (): CustomReport => publishWriter()->workingCopyFor($draft, $this->recipient))->toThrow(AuthorizationException::class);
});

it('refuses a working copy to a user who cannot see the report', function (): void {
    $original = savedReport($this->creator);

    expect(fn (): CustomReport => publishWriter()->workingCopyFor($original, $this->recipient))->toThrow(AuthorizationException::class)
        ->and(CustomReport::query()->where('is_draft', true)->count())->toBe(0);
});

it('refuses its creator a draft the host view policy denies', function (): void {
    $draft = publishWriter()->createDraft($this->creator, 'Payments', publishDefinition(['title']))->report;
    Gate::before(fn ($user, string $ability): ?bool => $ability === 'view' ? false : null);

    expect(fn (): CustomReport => publishWriter()->workingCopyFor($draft, $this->creator))->toThrow(AuthorizationException::class);
});

it('keeps the original tenant on a working copy', function (): void {
    $tenant = Tenant::create(['name' => 'Tenant 1']);
    publishTenantSetup($tenant->id);
    $original = savedReport($this->creator);

    $copy = publishWriter()->workingCopyFor($original, $this->creator);

    expect($original->fresh()->tenant_id)->toBe($tenant->id)
        ->and($copy->fresh()->tenant_id)->toBe($tenant->id);
});

it('refuses a working copy of a report from another workspace', function (): void {
    $tenant = Tenant::create(['name' => 'Tenant 1']);
    $other = Tenant::create(['name' => 'Tenant 2']);
    publishTenantSetup($tenant->id);
    $original = savedReport($this->creator);
    publishTenantSetup($other->id);

    expect(fn (): CustomReport => publishWriter()->workingCopyFor($original, $this->creator))
        ->toThrow(InvalidReportDefinition::class, 'belongs to another workspace');
});

it('publishes a creator\'s changes onto the original and keeps its identity', function (): void {
    $original = savedReport($this->creator);
    $original->forceFill(['settings' => ['filters' => ['global_logic_operator' => 'or'], 'api' => ['enabled' => true]]])->save();
    $original->users()->attach($this->recipient);
    CustomReportSchedule::factory()->create(['custom_report_id' => $original->id]);
    $original = $original->fresh();
    $uuid = $original->api_uuid;
    $copy = publishWriter()->workingCopyFor($original, $this->creator);
    $copy = applyTo($copy, $this->creator, publishDefinition(['title', 'content', 'user.name'], [publishSummary('By author', $copy->summaries()->first()->id)]));

    $saved = publishWriter()->publish($copy, $this->creator);

    expect($saved->id)->toBe($original->id)
        ->and($saved->api_uuid)->toBe($uuid)
        ->and($saved->name)->toBe('Sales')
        ->and($saved->getApiSettings()->enabled)->toBeTrue()
        ->and($saved->creator_id)->toBe($this->creator->id)
        ->and($saved->users->pluck('id')->all())->toBe([$this->recipient->id])
        ->and($saved->schedules)->toHaveCount(1)
        ->and(collect($saved->columns->toCollection())->pluck('field')->all())->toBe(['title', 'content', 'name'])
        ->and(CustomReport::query()->find($copy->id))->toBeNull()
        ->and($saved->is_draft)->toBeFalse();
});

it('renames the original only when a name is given', function (): void {
    $original = savedReport($this->creator);
    $copy = publishWriter()->workingCopyFor($original, $this->creator);

    $renamed = publishWriter()->publish($copy, $this->creator, 'Sales by author');

    expect($renamed->id)->toBe($original->id)
        ->and($renamed->name)->toBe('Sales by author');
});

it('updates summaries in place so dashboard widgets survive', function (): void {
    $original = savedReport($this->creator);
    $summary = $original->summaries()->first();
    DataLensDashboardWidgetConfiguration::query()->create(['custom_report_id' => $original->id, 'summary_id' => $summary->id, 'widget_id' => 'w1']);
    $copy = publishWriter()->workingCopyFor($original, $this->creator);
    $copySummary = $copy->summaries()->first();
    $copy = applyTo($copy, $this->creator, publishDefinition(['title', 'user.name'], [
        ['id' => $copySummary->id, 'name' => 'Per author', 'configuration' => publishSummary('x', null, 'title')['configuration']],
    ]));

    $saved = publishWriter()->publish($copy, $this->creator);

    expect($saved->summaries->pluck('id')->all())->toBe([$summary->id])
        ->and($summary->fresh()->name)->toBe('Per author')
        ->and($summary->fresh()->configuration['grouping']['columns'][0]['field_name'])->toBe('title')
        ->and(DataLensDashboardWidgetConfiguration::query()->where('summary_id', $summary->id)->count())->toBe(1);
});

it('carries summary settings and a rename made on the working copy back to the original', function (): void {
    $original = savedReport($this->creator);
    $summary = $original->summaries()->first();
    $copy = publishWriter()->workingCopyFor($original, $this->creator);
    $copy->summaries()->first()->update(['cache_enabled' => true, 'widget_configurations' => [['type' => 'chart']]]);
    $copy->update(['name' => 'Sales by author']);

    $saved = publishWriter()->publish($copy->fresh(), $this->creator);

    expect($saved->id)->toBe($original->id)
        ->and($saved->name)->toBe('Sales by author')
        ->and($summary->fresh()->cache_enabled)->toBeTrue()
        ->and($summary->fresh()->widget_configurations)->toBe([['type' => 'chart']]);
});

it('adds new summaries and deletes dropped ones on publish', function (): void {
    $original = savedReport($this->creator, summaries: [publishSummary('By author'), publishSummary('By title', null, 'title')]);
    $kept = $original->summaries()->where('name', 'By author')->first();
    $copy = publishWriter()->workingCopyFor($original, $this->creator);
    $copyKept = $copy->summaries()->where('name', 'By author')->first();
    $copy = applyTo($copy, $this->creator, publishDefinition(['title', 'user.name'], [
        publishSummary('By author', $copyKept->id),
        publishSummary('Authors again', null, 'user.name'),
    ]));

    $saved = publishWriter()->publish($copy, $this->creator);

    expect($saved->summaries()->orderBy('id')->pluck('name')->all())->toBe(['By author', 'Authors again'])
        ->and($saved->summaries()->orderBy('id')->first()->id)->toBe($kept->id)
        ->and(CustomReportSummary::query()->where('name', 'By title')->count())->toBe(0)
        ->and(CustomReportSummary::query()->where('custom_report_id', $copy->id)->count())->toBe(0);
});

it('saves a recipient\'s copy as their own report named Copy of', function (): void {
    $original = savedReport($this->creator);
    $original->users()->attach($this->recipient);
    $originalColumns = $original->getRawOriginal('columns');
    $copy = publishWriter()->workingCopyFor($original->fresh(), $this->recipient);

    $saved = publishWriter()->publish($copy, $this->recipient);

    expect($saved->id)->toBe($copy->id)
        ->and($saved->name)->toBe('Copy of Sales')
        ->and($saved->creator_id)->toBe($this->recipient->id)
        ->and($saved->fresh()->is_draft)->toBeFalse()
        ->and($saved->draft_of_id)->toBeNull()
        ->and($original->fresh()->getRawOriginal('columns'))->toBe($originalColumns)
        ->and($original->summaries()->count())->toBe(1);
});

it('saves a working copy as a new report and leaves the original untouched', function (): void {
    $original = savedReport($this->creator);
    $originalColumns = $original->getRawOriginal('columns');
    $copy = publishWriter()->workingCopyFor($original, $this->creator);
    $copy = applyTo($copy, $this->creator, publishDefinition(['title'], [publishSummary('By author', $copy->summaries()->first()->id)]));

    $saved = publishWriter()->publishAsNew($copy, $this->creator, 'Sales by month');

    expect($saved->id)->toBe($copy->id)
        ->and($saved->fresh()->is_draft)->toBeFalse()
        ->and($saved->draft_of_id)->toBeNull()
        ->and($saved->name)->toBe('Sales by month')
        ->and($saved->summaries->pluck('source_summary_id')->filter())->toBeEmpty()
        ->and($saved->summaries)->toHaveCount(1)
        ->and($saved->revisions()->count())->toBe(0)
        ->and($original->fresh()->getRawOriginal('columns'))->toBe($originalColumns)
        ->and($original->fresh()->name)->toBe('Sales')
        ->and($original->summaries()->count())->toBe(1);
});

it('saves a plain draft as a new report under the given name', function (): void {
    $draft = publishWriter()->createDraft($this->creator, 'Payments', publishDefinition(['title']))->report;

    $saved = publishWriter()->publishAsNew($draft, $this->creator, 'Payments 2026');

    expect($saved->fresh()->is_draft)->toBeFalse()
        ->and($saved->name)->toBe('Payments 2026')
        ->and($saved->revisions()->count())->toBe(0);
});

it('refuses publishAsNew on a saved report or another user\'s draft', function (): void {
    $saved = savedReport($this->creator);
    $draft = publishWriter()->createDraft($this->creator, 'Payments', publishDefinition(['title']))->report;

    expect(fn (): CustomReport => publishWriter()->publishAsNew($saved, $this->creator, 'Other'))->toThrow(NotADraft::class)
        ->and(fn (): CustomReport => publishWriter()->publishAsNew($draft, $this->recipient, 'Other'))->toThrow(AuthorizationException::class)
        ->and($draft->fresh()->is_draft)->toBeTrue();
});

it('refuses publish on a saved report or another user\'s draft', function (): void {
    $saved = savedReport($this->creator);
    $draft = publishWriter()->createDraft($this->creator, 'Payments', publishDefinition(['title']))->report;

    expect(fn (): CustomReport => publishWriter()->publish($saved, $this->creator))->toThrow(NotADraft::class)
        ->and(fn (): CustomReport => publishWriter()->publish($draft, $this->recipient))->toThrow(AuthorizationException::class);
});

it('refuses a draft that was published since the caller loaded it', function (): void {
    $draft = publishWriter()->createDraft($this->creator, 'Payments', publishDefinition(['title']))->report;
    $stale = $draft->fresh();
    DB::table($draft->getTable())->where('id', $draft->id)->update(['is_draft' => false]);

    expect(fn (): CustomReport => publishWriter()->publish($stale, $this->creator))->toThrow(NotADraft::class)
        ->and(fn (): CustomReport => publishWriter()->publishAsNew($stale, $this->creator, 'Other'))->toThrow(NotADraft::class)
        ->and(fn () => publishWriter()->discard($stale, $this->creator))->toThrow(NotADraft::class);
});

it('blocks publish when a summary groups by a column the copy removed', function (): void {
    $writer = ['field' => 'name', 'label' => 'Writer', 'type' => 'text', 'classification' => 'simple', 'relationship' => 'user'];
    $original = savedReport($this->creator, columns: ['title', $writer]);
    $originalColumns = $original->getRawOriginal('columns');
    $copy = publishWriter()->workingCopyFor($original, $this->creator);
    $copy = applyTo($copy, $this->creator, publishDefinition(['title'], [publishSummary('By author', $copy->summaries()->first()->id)]));

    $exception = null;

    try {
        publishWriter()->publish($copy->fresh(), $this->creator);
    } catch (SummaryDependencyBroken $e) {
        $exception = $e;
    }

    expect($exception)->toBeInstanceOf(SummaryDependencyBroken::class)
        ->and($exception->missingFields)->toBe(['By author' => ['user.name']])
        ->and($exception->getMessage())->toContain('By author')->toContain('Writer')
        ->and($original->fresh()->getRawOriginal('columns'))->toBe($originalColumns)
        ->and($copy->fresh()->is_draft)->toBeTrue()
        ->and(CustomReport::query()->find($copy->id))->not->toBeNull();
});

it('blocks publish when a summary totals a column the copy removed', function (): void {
    $totals = [
        'id' => null,
        'name' => 'Totals',
        'configuration' => [
            'grouping' => ['columns' => [['field_name' => 'title']]],
            'aggregations' => [['id' => 'rows', 'source_column' => 'content', 'function' => 'count', 'label' => 'Rows']],
        ],
    ];
    $original = savedReport($this->creator, columns: ['title', 'content'], summaries: [$totals]);
    $copy = publishWriter()->workingCopyFor($original, $this->creator);
    $copy = applyTo($copy, $this->creator, publishDefinition(['title'], [[...$totals, 'id' => $copy->summaries()->first()->id]]));

    expect(fn (): CustomReport => publishWriter()->publish($copy, $this->creator))
        ->toThrow(SummaryDependencyBroken::class, 'Totals')
        ->and($original->fresh()->summaries()->count())->toBe(1);
});

it('publishes a summary that counts rows by key', function (): void {
    $countByKey = [
        'id' => null,
        'name' => 'Posts per title',
        'configuration' => [
            'grouping' => ['columns' => [['field_name' => 'title']]],
            'aggregations' => [['id' => 'total', 'source_column' => 'id', 'function' => 'count', 'label' => 'Total']],
        ],
    ];
    $original = savedReport($this->creator, columns: ['title'], summaries: [$countByKey]);
    $copy = publishWriter()->workingCopyFor($original, $this->creator);
    $copy = applyTo($copy, $this->creator, publishDefinition(['title', 'content'], [[...$countByKey, 'id' => $copy->summaries()->first()->id]]));

    expect(publishWriter()->publish($copy, $this->creator)->id)->toBe($original->id)
        ->and(publishWriter()->publishAsNew(
            publishWriter()->createDraft($this->creator, 'Plain', publishDefinition(['title'], [$countByKey]))->report,
            $this->creator,
            'Plain saved',
        )->summaries)->toHaveCount(1);
});

it('publishes a plain draft whose summary uses a column it never had', function (): void {
    $draft = publishWriter()->createDraft($this->creator, 'Payments', publishDefinition(['title'], [publishSummary('By author')]))->report;

    expect(publishWriter()->publish($draft, $this->creator)->fresh()->is_draft)->toBeFalse();
});

it('publishes a summary on a column hidden by a switched-off feature', function (): void {
    $aggregate = ['field' => 'id', 'label' => 'Orders', 'type' => 'number', 'aggregate_function' => 'count', 'relationship' => 'orders', 'classification' => 'aggregate'];
    $aggregateName = ColumnData::from($aggregate)->getFullName();
    $original = CustomReport::factory()->createSimple([
        'data_model' => User::class,
        'creator_id' => $this->creator->id,
        'columns' => [publishColumn('name'), $aggregate],
    ]);
    $original->summaries()->create(publishSummary('By orders', null, $aggregateName));
    $copy = publishWriter()->workingCopyFor($original->fresh(), $this->creator);
    config(['data-lens.features.aggregation.columns_enabled' => false]);

    expect(publishWriter()->publish($copy, $this->creator)->id)->toBe($original->id);
});

it('refuses a draft change that removes a column a summary reads, and keeps one that does not', function (): void {
    $aggregate = ['field' => 'id', 'label' => 'Orders', 'type' => 'number', 'aggregate_function' => 'count', 'relationship' => 'orders', 'classification' => 'aggregate'];
    $aggregateName = ColumnData::from($aggregate)->getFullName();
    $definition = fn (array $columns, ?int $summaryId): ReportDefinition => ReportDefinition::from([
        'data_model' => User::class,
        'columns' => $columns,
        'filter_groups' => [],
        'summaries' => [publishSummary('By orders', $summaryId, $aggregateName)],
    ]);
    User::factory()->create();
    $draft = publishWriter()->createDraft($this->creator, 'Users', $definition([publishColumn('name'), publishColumn('email'), $aggregate], null))->report;
    $summaryId = $draft->summaries()->first()->id;

    publishWriter()->apply($draft->fresh(), $definition([publishColumn('name'), $aggregate], $summaryId), $this->creator);

    expect(fn () => publishWriter()->apply($draft->fresh(), $definition([publishColumn('name')], $summaryId), $this->creator))
        ->toThrow(InvalidReportDefinition::class, 'The summary By orders uses Orders')
        ->and($draft->fresh()->columns->toCollection())->toHaveCount(2);
});

it('refuses a draft change that drops the report-only column a summary reads', function (array $virtual): void {
    $columns = [publishColumn('name'), ...$virtual];
    $definition = fn (array $columns, array $summaries): ReportDefinition => ReportDefinition::from([
        'data_model' => User::class, 'columns' => $columns, 'filter_groups' => [], 'summaries' => $summaries,
    ]);
    User::factory()->create();
    $draft = publishWriter()->createDraft($this->creator, 'Users', $definition($columns, []))->report;
    $optionKey = array_search($virtual[0]['label'], app(ReportDataService::class)->summaryFieldOptions($draft->fresh()), true);
    $summaryId = publishWriter()->apply($draft->fresh(), $definition($columns, [publishSummary('By it', null, $optionKey)]), $this->creator)
        ->report->summaries()->first()->id;
    $remaining = [publishColumn('name')];

    expect(fn () => publishWriter()->apply($draft->fresh(), $definition($remaining, [publishSummary('By it', $summaryId, $optionKey)]), $this->creator))
        ->toThrow(InvalidReportDefinition::class, 'The summary By it uses');
})->with([
    'total' => [[['field' => 'id', 'label' => 'Orders', 'type' => 'number', 'aggregate_function' => 'count', 'relationship' => 'orders', 'classification' => 'aggregate']]],
    'calculated' => [[['field' => 'calc_total', 'label' => 'Doubled id', 'type' => 'number', 'classification' => 'calculated', 'calculated_expression' => ['leftOperand' => 'id', 'operation' => '*', 'rightOperand' => '2', 'leftOperandType' => 'column', 'rightOperandType' => 'constant']]]],
    'fallback' => [[['field' => 'fb_name', 'label' => 'Best name', 'type' => 'text', 'classification' => 'fallback', 'fallback' => ['sources' => [['type' => 'column', 'field' => 'name']], 'treat_blank_as_missing' => true]]]],
    'second of two totals' => [[
        ['field' => 'id', 'label' => 'Orders filtered', 'type' => 'number', 'aggregate_function' => 'count', 'relationship' => 'orders', 'classification' => 'aggregate'],
        ['field' => 'id', 'label' => 'Orders', 'type' => 'number', 'aggregate_function' => 'count', 'relationship' => 'orders', 'classification' => 'aggregate'],
    ]],
]);

it('refuses a draft change that renames the total a summary reads by dropping its sibling', function (): void {
    $total = fn (string $label): array => ['field' => 'id', 'label' => $label, 'type' => 'number', 'aggregate_function' => 'count', 'relationship' => 'orders', 'classification' => 'aggregate'];
    $definition = fn (array $columns, array $summaries): ReportDefinition => ReportDefinition::from([
        'data_model' => User::class, 'columns' => $columns, 'filter_groups' => [], 'summaries' => $summaries,
    ]);
    User::factory()->create();
    $columns = [publishColumn('name'), $total('Orders filtered'), $total('Orders')];
    $draft = publishWriter()->createDraft($this->creator, 'Users', $definition($columns, []))->report;
    $optionKey = array_search('Orders filtered', app(ReportDataService::class)->summaryFieldOptions($draft->fresh()), true);
    $summaryId = publishWriter()->apply($draft->fresh(), $definition($columns, [publishSummary('By it', null, $optionKey)]), $this->creator)
        ->report->summaries()->first()->id;

    expect(fn () => publishWriter()->apply($draft->fresh(), $definition([publishColumn('name'), $total('Orders filtered')], [publishSummary('By it', $summaryId, $optionKey)]), $this->creator))
        ->toThrow(InvalidReportDefinition::class, 'The summary By it uses Orders filtered');
});

it('keeps a draft change that drops a plain column while a fallback shares a kept column name', function (): void {
    $fallback = ['field' => 'fb_title', 'label' => 'Best title', 'type' => 'text', 'classification' => 'fallback', 'alias' => ['alias' => 'title', 'use_for_exports' => false, 'use_for_schedules' => false], 'fallback' => ['sources' => [['type' => 'column', 'field' => 'title']], 'treat_blank_as_missing' => true]];
    $definition = fn (array $columns, ?int $summaryId): ReportDefinition => publishDefinition($columns, [publishSummary('By thing', $summaryId, 'title')]);
    $draft = publishWriter()->createDraft($this->creator, 'Posts', $definition(['content', 'title', $fallback], null))->report;

    $result = publishWriter()->apply($draft->fresh(), $definition(['title', $fallback], $draft->summaries()->first()->id), $this->creator);

    expect($result->report->columns->toCollection())->toHaveCount(2);
});

it('lets a draft drop a plain column its summary also reads from the model, and undo adding it', function (): void {
    $definition = fn (array $columns, ?int $summaryId): ReportDefinition => publishDefinition($columns, [publishSummary('By content', $summaryId, 'content')]);
    $draft = publishWriter()->createDraft($this->creator, 'Posts', $definition(['title'], null))->report;
    $summaryId = $draft->summaries()->first()->id;
    $added = publishWriter()->apply($draft->fresh(), $definition(['title', 'content'], $summaryId), $this->creator);

    publishWriter()->undo($draft->fresh(), $added->revisionId, $this->creator);
    publishWriter()->apply($draft->fresh(), $definition(['title', 'content'], $summaryId), $this->creator);
    publishWriter()->apply($draft->fresh(), $definition(['title'], $summaryId), $this->creator);

    expect(collect($draft->fresh()->columns->toCollection())->pluck('field')->all())->toBe(['title']);
});

it('publishes a summary that was already broken on the original', function (): void {
    $original = savedReport($this->creator, columns: ['title']);
    $copy = publishWriter()->workingCopyFor($original, $this->creator);

    expect(publishWriter()->publish($copy, $this->creator)->id)->toBe($original->id);
});

it('lets a recipient save a copy whose summary lost a column', function (): void {
    $original = savedReport($this->creator);
    $original->users()->attach($this->recipient);
    $copy = publishWriter()->workingCopyFor($original->fresh(), $this->recipient);
    $copy = publishWriter()->apply($copy, publishDefinition(['title'], [publishSummary('By author', $copy->summaries()->first()->id)]), $this->recipient)->report;

    expect(publishWriter()->publish($copy, $this->recipient)->name)->toBe('Copy of Sales');
});

it('tells a recipient to save as new when they can no longer see the original', function (): void {
    $original = savedReport($this->creator);
    $original->users()->attach($this->recipient);
    $copy = publishWriter()->workingCopyFor($original->fresh(), $this->recipient);
    $original->users()->detach($this->recipient);

    expect(fn (): CustomReport => publishWriter()->publish($copy, $this->recipient))
        ->toThrow(AuthorizationException::class, 'Save it as a new report instead.')
        ->and($copy->fresh()->is_draft)->toBeTrue()
        ->and(publishWriter()->publishAsNew($copy, $this->recipient, 'Mine')->fresh()->is_draft)->toBeFalse();
});

it('refuses to save a working copy over an original its creator can no longer view', function (): void {
    $original = savedReport($this->creator);
    $copy = publishWriter()->workingCopyFor($original, $this->creator);
    $copy = applyTo($copy, $this->creator, publishDefinition(['title'], [publishSummary('By author', $copy->summaries()->first()->id)]));
    Gate::before(fn ($user, string $ability): ?bool => $ability === 'view' ? false : null);

    expect(fn (): CustomReport => publishWriter()->publish($copy, $this->creator))
        ->toThrow(AuthorizationException::class, 'Save it as a new report instead.')
        ->and(collect($original->fresh()->columns->toCollection())->pluck('field')->all())->toBe(['title', 'name'])
        ->and($copy->fresh()->is_draft)->toBeTrue();
});

it('refuses to save a working copy over an original that changed after the copy was made', function (): void {
    $original = savedReport($this->creator);
    $copy = publishWriter()->workingCopyFor($original, $this->creator);
    $this->travel(2)->seconds();
    $original->fresh()->update(['columns' => [publishColumn('title'), publishColumn('content')]]);

    expect(fn (): CustomReport => publishWriter()->publish($copy, $this->creator))
        ->toThrow(OriginalChangedSinceCopy::class, 'Save your changes as a new report')
        ->and(collect($original->fresh()->columns->toCollection())->pluck('field')->all())->toBe(['title', 'content'])
        ->and($copy->fresh()->is_draft)->toBeTrue()
        ->and(publishWriter()->publishAsNew($copy, $this->creator, 'Mine')->fresh()->is_draft)->toBeFalse();
});

it('refuses to save a working copy over an original that gained a summary after the copy was made', function (): void {
    $original = savedReport($this->creator);
    $copy = publishWriter()->workingCopyFor($original, $this->creator);
    $this->travel(2)->seconds();
    $added = $original->summaries()->create(publishSummary('Added later', null, 'title'));

    expect(fn (): CustomReport => publishWriter()->publish($copy, $this->creator))->toThrow(OriginalChangedSinceCopy::class)
        ->and($added->fresh())->not->toBeNull();
});

it('saves a working copy over an original whose API or tenant sharing changed meanwhile, and keeps them', function (string $edit): void {
    $original = savedReport($this->creator);
    $copy = publishWriter()->workingCopyFor($original, $this->creator);
    $this->travel(2)->seconds();
    $changed = $original->fresh();
    match ($edit) {
        'new API link' => $changed->regenerateApiUuid(),
        'API switched on' => $changed->updateApiSettings($changed->getApiSettings()->additional(['enabled' => true])),
        'tenant sharing switched on' => $changed->update(['shared_with_tenant' => true]),
    };
    $kept = $changed->fresh();
    $copy = applyTo($copy, $this->creator, publishDefinition(['title', 'content', 'user.name'], [publishSummary('By author', $copy->summaries()->first()->id)]));

    $saved = publishWriter()->publish($copy, $this->creator);

    expect($saved->id)->toBe($original->id)
        ->and(collect($saved->columns->toCollection())->pluck('field')->all())->toBe(['title', 'content', 'name'])
        ->and($saved->api_uuid)->toBe($kept->api_uuid)
        ->and($saved->getApiSettings()->toArray())->toBe($kept->getApiSettings()->toArray())
        ->and($saved->shared_with_tenant)->toBe($kept->shared_with_tenant);
})->with(['new API link', 'API switched on', 'tenant sharing switched on']);

it('saves a working copy over an untouched original whose filter groups and conditions have no ids', function (): void {
    $original = savedReport($this->creator);
    storeIdlessFilters($original);
    $copy = publishWriter()->workingCopyFor($original->fresh(), $this->creator);

    expect(publishWriter()->publish($copy->fresh(), $this->creator)->id)->toBe($original->id);
});

it('saves a working copy over an id-less original whose API or tenant sharing changed after its filters were read', function (string $edit): void {
    $original = savedReport($this->creator);
    storeIdlessFilters($original);
    $copy = publishWriter()->workingCopyFor($original->fresh(), $this->creator);
    $storedBefore = DB::table($original->getTable())->where('id', $original->id)->value('filters');
    $changed = $original->fresh();
    expect($changed->filters)->not->toBeNull();
    match ($edit) {
        'new API link' => $changed->regenerateApiUuid(),
        'API switched on' => $changed->updateApiSettings($changed->getApiSettings()->additional(['enabled' => true])),
        'tenant sharing switched on' => $changed->update(['shared_with_tenant' => true]),
    };

    expect(DB::table($original->getTable())->where('id', $original->id)->value('filters'))->not->toBe($storedBefore)
        ->and(publishWriter()->publish($copy->fresh(), $this->creator)->id)->toBe($original->id);
})->with(['new API link', 'API switched on', 'tenant sharing switched on']);

it('refuses a working copy when a condition of an id-less original changed', function (): void {
    $original = savedReport($this->creator);
    storeIdlessFilters($original);
    $copy = publishWriter()->workingCopyFor($original->fresh(), $this->creator);
    storeIdlessFilters($original, 'is_null');

    expect(fn (): CustomReport => publishWriter()->publish($copy->fresh(), $this->creator))->toThrow(OriginalChangedSinceCopy::class);
});

it('refuses a working copy when the original was renamed or changed in the same second the copy was made', function (string $edit): void {
    $original = savedReport($this->creator);
    $copy = publishWriter()->workingCopyFor($original, $this->creator);
    match ($edit) {
        'renamed' => $original->fresh()->update(['name' => 'Sales by month']),
        'columns' => $original->fresh()->update(['columns' => [publishColumn('title'), publishColumn('content')]]),
        'summary' => $original->summaries()->first()->update(['name' => 'Renamed summary']),
        'summary deleted' => $original->summaries()->first()->delete(),
        'summary widget' => $original->summaries()->first()->update(['widget_configurations' => [['type' => 'bar', 'label' => 'By author']]]),
        'summary cache switch' => $original->summaries()->first()->update(['cache_enabled' => ! $original->summaries()->first()->cache_enabled]),
        'summary processing' => $original->summaries()->first()->update(['processing_strategy' => $original->summaries()->first()->processing_strategy === 'sql' ? 'collection' : 'sql']),
    };

    expect(fn (): CustomReport => publishWriter()->publish($copy, $this->creator))->toThrow(OriginalChangedSinceCopy::class);
})->with(['renamed', 'columns', 'summary', 'summary deleted', 'summary widget', 'summary cache switch', 'summary processing']);

it('falls back to the update time for a working copy made before fingerprints', function (): void {
    $original = savedReport($this->creator);
    $copy = publishWriter()->workingCopyFor($original, $this->creator);
    $copy->forceFill(['source_fingerprint' => null])->saveQuietly();
    $this->travel(2)->seconds();
    $original->fresh()->regenerateApiUuid();

    expect(fn (): CustomReport => publishWriter()->publish($copy->fresh(), $this->creator))->toThrow(OriginalChangedSinceCopy::class);
});

it('still saves a working copy over an original nobody changed meanwhile', function (): void {
    $original = savedReport($this->creator);
    $copy = publishWriter()->workingCopyFor($original, $this->creator);
    $this->travel(2)->seconds();
    $copy = applyTo($copy, $this->creator, publishDefinition(['title', 'content', 'user.name'], [publishSummary('By author', $copy->summaries()->first()->id)]));

    expect(publishWriter()->publish($copy, $this->creator)->id)->toBe($original->id);
});

it('lets publishAsNew move a broken summary to the new report', function (): void {
    $original = savedReport($this->creator);
    $copy = publishWriter()->workingCopyFor($original, $this->creator);
    $copy = applyTo($copy, $this->creator, publishDefinition(['title'], [publishSummary('By author', $copy->summaries()->first()->id)]));

    $saved = publishWriter()->publishAsNew($copy->fresh(), $this->creator, 'Sales by title');

    expect($saved->summaries)->toHaveCount(1)
        ->and($saved->draft_of_id)->toBeNull();
});

it('saves a copy as a plain report when its original was deleted', function (): void {
    $original = savedReport($this->creator);
    $copy = publishWriter()->workingCopyFor($original, $this->creator);
    $original->delete();

    $saved = publishWriter()->publish($copy->fresh(), $this->creator);

    expect($saved->id)->toBe($copy->id)
        ->and($saved->fresh()->is_draft)->toBeFalse()
        ->and($saved->draft_of_id)->toBeNull()
        ->and($saved->name)->toBe('Sales');
});

it('recreates a summary on the original when its source was deleted meanwhile under a copy made before fingerprints', function (): void {
    // Copies without a fingerprint compare timestamps at one-second precision; a slow run
    // crossing a second between the copy and the delete would read as a change.
    $this->freezeSecond();
    $original = savedReport($this->creator);
    $copy = publishWriter()->workingCopyFor($original, $this->creator);
    $copy->forceFill(['source_fingerprint' => null])->saveQuietly();
    $original->summaries()->first()->delete();

    $saved = publishWriter()->publish($copy->fresh(), $this->creator);

    expect($saved->id)->toBe($original->id)
        ->and($saved->summaries)->toHaveCount(1)
        ->and($saved->summaries->first()->name)->toBe('By author');
});

it('publishes a plain draft with its name and auto-share', function (): void {
    $tenant = Tenant::create(['name' => 'Tenant 1']);
    publishTenantSetup($tenant->id);
    config(['data-lens.features.sharing.auto_share_with_tenant' => true]);
    $draft = publishWriter()->createDraft($this->creator, 'Payments', publishDefinition(['title', 'user.name'], [publishSummary('By author')]))->report;

    $saved = publishWriter()->publish($draft, $this->creator, 'Payments 2026');

    expect($saved->id)->toBe($draft->id)
        ->and($saved->fresh()->is_draft)->toBeFalse()
        ->and($saved->name)->toBe('Payments 2026')
        ->and($saved->fresh()->shared_with_tenant)->toBeTrue()
        ->and($saved->revisions()->count())->toBe(0);
});

it('does not share a published plain draft without auto-share', function (): void {
    $draft = publishWriter()->createDraft($this->creator, 'Payments', publishDefinition(['title']))->report;

    expect(publishWriter()->publish($draft, $this->creator)->fresh()->shared_with_tenant)->toBeFalsy();
});

it('discards a draft with its revisions and summaries', function (): void {
    $draft = publishWriter()->createDraft($this->creator, 'Payments', publishDefinition(['title', 'user.name'], [publishSummary('By author')]))->report;
    $summaryId = $draft->summaries()->first()->id;

    publishWriter()->discard($draft, $this->creator);

    expect(CustomReport::query()->find($draft->id))->toBeNull()
        ->and(CustomReportRevision::query()->where('custom_report_id', $draft->id)->count())->toBe(0)
        ->and(CustomReportSummary::query()->find($summaryId))->toBeNull();
});

it('refuses to discard a saved report', function (): void {
    $saved = savedReport($this->creator);

    expect(fn () => publishWriter()->discard($saved, $this->creator))->toThrow(NotADraft::class)
        ->and(CustomReport::query()->find($saved->id))->not->toBeNull();
});

it('refuses to discard another user\'s draft', function (): void {
    $draft = publishWriter()->createDraft($this->creator, 'Payments', publishDefinition(['title']))->report;

    expect(fn () => publishWriter()->discard($draft, $this->recipient))->toThrow(AuthorizationException::class)
        ->and(CustomReport::query()->find($draft->id))->not->toBeNull();
});

it('refuses to discard a draft from another workspace', function (): void {
    $tenant = Tenant::create(['name' => 'Tenant 1']);
    publishTenantSetup($tenant->id);
    $draft = publishWriter()->createDraft($this->creator, 'Payments', publishDefinition(['title']))->report;
    publishTenantSetup(Tenant::create(['name' => 'Tenant 2'])->id);

    expect(fn () => publishWriter()->discard($draft, $this->creator))
        ->toThrow(InvalidReportDefinition::class, 'belongs to another workspace')
        ->and(CustomReport::query()->find($draft->id))->not->toBeNull();
});

it('keeps the panel on a working copy made outside a panel request', function (): void {
    $original = savedReport($this->creator);
    Filament::setCurrentPanel(null);
    app()->useAppPath(dirname(__DIR__, 2) . '/Fixtures');

    $copy = publishWriter()->workingCopyFor($original->fresh(), $this->creator);

    expect($original->fresh()->panel_id)->toBe('test')
        ->and($copy->fresh()->panel_id)->toBe('test');
});

it('clears caches after a publish commits', function (): void {
    $original = savedReport($this->creator);
    $copy = publishWriter()->workingCopyFor($original, $this->creator);
    $baseLevel = DB::transactionLevel();
    $levels = [];
    Event::listen(CacheFlushed::class, function () use (&$levels): void {
        $levels[] = DB::transactionLevel();
    });

    publishWriter()->publish($copy, $this->creator);

    expect(end($levels))->toBe($baseLevel);
});

it('counts who and what a save would affect', function (): void {
    $original = savedReport($this->creator, summaries: [publishSummary('By author'), publishSummary('By title', null, 'title')]);
    $original->forceFill(['settings' => ['filters' => ['global_logic_operator' => 'or'], 'api' => ['enabled' => true]]])->save();
    $original->users()->attach([$this->recipient->id, User::factory()->create()->id, $this->creator->id]);
    CustomReportSchedule::factory()->create(['custom_report_id' => $original->id, 'status' => ScheduleStatus::ACTIVE]);
    CustomReportSchedule::factory()->create(['custom_report_id' => $original->id, 'status' => ScheduleStatus::PAUSED]);
    DataLensDashboardWidgetConfiguration::query()->create(['custom_report_id' => $original->id, 'summary_id' => $original->summaries()->first()->id, 'widget_id' => 'w1']);

    expect(publishWriter()->impactOf($original->fresh()))->toEqual(new ReportImpact(
        sharedUsers: 2,
        schedules: 1,
        summaries: 2,
        dashboardWidgets: 1,
        apiEnabled: true,
    ));
});

it('counts tenant members once when the report is shared with the tenant', function (): void {
    $tenant = Tenant::create(['name' => 'Tenant 1']);
    publishTenantSetup($tenant->id);
    config(['data-lens.features.sharing.tenant_sharing_enabled' => true]);
    $creator = User::factory()->create(['tenant_id' => $tenant->id]);
    $colleague = User::factory()->create(['tenant_id' => $tenant->id]);
    User::factory()->create(['tenant_id' => $tenant->id]);
    User::factory()->create(['tenant_id' => Tenant::create(['name' => 'Tenant 2'])->id]);
    $original = savedReport($creator);
    $original->users()->attach([$colleague->id, $this->recipient->id]);

    $private = publishWriter()->impactOf($original->fresh());
    $original->update(['shared_with_tenant' => true]);
    $shared = publishWriter()->impactOf($original->fresh());

    expect($private->sharedUsers)->toBe(2)
        ->and($shared->sharedUsers)->toBe(3);
});

it('tells the user which column to remove from an old report', function (): void {
    $original = savedReport($this->creator);
    $original->forceFill(['columns' => [...json_decode($original->getRawOriginal('columns'), true), publishColumn('old_field')]])->save();
    $copy = publishWriter()->workingCopyFor($original->fresh(), $this->creator);
    $definition = app(ReportInspector::class)->definitionOf($copy);

    expect(fn (): ReportChangeResult => publishWriter()->apply($copy, $definition, $this->creator))
        ->toThrow(InvalidReportDefinition::class, 'The column Old Field isn\'t available for this report. Remove it from the report to continue.');
});

function blockedModelReport(User $creator, array $attributes = []): CustomReport
{
    return CustomReport::factory()->createSimple([
        'name' => 'Reports about reports',
        'creator_id' => $creator->getKey(),
        'data_model' => HostCustomReport::class,
        'columns' => [publishColumn('name')],
        ...$attributes,
    ]);
}

it('refuses a working copy of a report on a Data Lens model', function (): void {
    $report = blockedModelReport($this->creator);

    expect(fn () => publishWriter()->workingCopyFor($report, $this->creator))
        ->toThrow(InvalidReportDefinition::class);

    expect(CustomReport::query()->where('is_draft', true)->count())->toBe(0);
});

it('refuses to publish a draft on a Data Lens model as a new report', function (): void {
    $draft = blockedModelReport($this->creator, ['is_draft' => true]);

    expect(fn () => publishWriter()->publish($draft, $this->creator))
        ->toThrow(InvalidReportDefinition::class)
        ->and(fn () => publishWriter()->publishAsNew($draft, $this->creator, 'Everyone'))
        ->toThrow(InvalidReportDefinition::class);

    expect($draft->fresh()->is_draft)->toBeTrue();
});

it('refuses to publish a draft over a report on a Data Lens model', function (): void {
    $original = blockedModelReport($this->creator);
    $draft = blockedModelReport($this->creator, ['is_draft' => true, 'draft_of_id' => $original->getKey()]);

    expect(fn () => publishWriter()->publish($draft, $this->creator))
        ->toThrow(InvalidReportDefinition::class);

    expect($draft->fresh()->is_draft)->toBeTrue();
});

it('still lets the creator discard a draft on a Data Lens model', function (): void {
    $draft = blockedModelReport($this->creator, ['is_draft' => true]);

    publishWriter()->discard($draft, $this->creator);

    expect(CustomReport::query()->whereKey($draft->getKey())->exists())->toBeFalse();
});

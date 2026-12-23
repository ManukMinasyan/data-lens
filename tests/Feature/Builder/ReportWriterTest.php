<?php

declare(strict_types=1);

use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Cache\Events\CacheFlushed;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Padmission\DataLens\Builder\InvalidReportDefinition;
use Padmission\DataLens\Builder\NotADraft;
use Padmission\DataLens\Builder\ReportDefinition;
use Padmission\DataLens\Builder\ReportInspector;
use Padmission\DataLens\Builder\ReportWriter;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportRevision;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Services\SummaryDataService;
use Padmission\DataLens\Support\Utils;
use Padmission\DataLens\Tests\Fixtures\Filters\PostFilterAllowlist;
use Padmission\DataLens\Tests\Fixtures\Models\CustomReport as HostCustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\CustomReportSummaryWithAppends;
use Padmission\DataLens\Tests\Fixtures\Models\CustomReportSummaryWithVisible;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\Tenant;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app()->setBasePath(dirname(__DIR__, 3));
    Filament::setCurrentPanel(Filament::getPanel('test'));

    DataLensPlugin::get()->modelDirectories([dirname(__DIR__, 2) . '/Fixtures/Models']);

    $this->user = User::factory()->create();
});

function reportWriter(): ReportWriter
{
    return app(ReportWriter::class);
}

function writerColumn(string $path, ?string $label = null): array
{
    $segments = explode('.', $path);
    $field = array_pop($segments);

    return [
        'field' => $field,
        'label' => $label ?? str($field)->headline()->toString(),
        'type' => 'text',
        'classification' => 'simple',
        'relationship' => $segments === [] ? null : implode('.', $segments),
    ];
}

function writerDefinition(array $columns, array $filterGroups = [], array $summaries = [], string $model = Post::class): ReportDefinition
{
    return ReportDefinition::from([
        'data_model' => $model,
        'columns' => array_map(
            fn (array | string $column): array => is_array($column) ? $column : writerColumn($column),
            $columns,
        ),
        'filter_groups' => $filterGroups,
        'summaries' => $summaries,
    ]);
}

function writerTitleFilter(string $prefix, string $id = 'group-one'): array
{
    return [[
        'type' => 'filter_group',
        'id' => $id,
        'data' => ['logic_operator' => 'and', 'expressions' => [
            ['type' => 'field_expression', 'id' => "{$id}-condition", 'data' => ['field' => 'title', 'operator' => 'starts_with', 'value' => $prefix]],
        ]],
    ]];
}

function writerSummary(string $name, ?int $id = null, string $groupField = 'user.name'): array
{
    return [
        'id' => $id,
        'name' => $name,
        'configuration' => ['grouping' => ['columns' => [['field_name' => $groupField]]], 'aggregations' => []],
    ];
}

function writerDraftFor(User $user, array $columns = ['title']): CustomReport
{
    return reportWriter()->createDraft($user, 'Payments', writerDefinition($columns))->report;
}

it('creates a private draft and stores its first revision', function (): void {
    $tenant = Tenant::create(['name' => 'Tenant 1']);
    config([
        'data-lens.tenant_aware' => true,
        'data-lens.features.sharing.auto_share_with_tenant' => true,
        'data-lens.cache.tenant_resolver' => fn (): int => $tenant->id,
    ]);

    $result = reportWriter()->createDraft($this->user, 'Payments', writerDefinition(['title']));

    expect(Utils::isAutoShareWithTenant())->toBeTrue()
        ->and($result->report->is_draft)->toBeTrue()
        ->and($result->report->name)->toBe('Payments')
        ->and($result->report->creator_id)->toBe($this->user->id)
        ->and($result->report->fresh()->shared_with_tenant)->toBeFalsy()
        ->and($result->report->getApiSettings()->enabled)->toBeFalse()
        ->and($result->report->settings->filters->globalLogicOperator->value)->toBe('or')
        ->and($result->changeSummary)->toBe(['Added column Title'])
        ->and($result->report->revisions()->count())->toBe(1)
        ->and($result->report->revisions()->first()->getKey())->toBe($result->revisionId)
        ->and($result->report->revisions()->first()->definition['columns'])->toHaveCount(1);
});

it('reports the row count from the validation run', function (): void {
    Post::factory()->count(3)->create();

    expect(reportWriter()->createDraft($this->user, 'Payments', writerDefinition(['title']))->rowCount)->toBe(3);
});

it('sets the current tenant on a draft created outside a request', function (): void {
    $tenant = Tenant::create(['name' => 'Tenant 1']);
    config([
        'data-lens.tenant_aware' => true,
        'data-lens.cache.tenant_resolver' => fn (): int => $tenant->id,
    ]);

    $result = reportWriter()->createDraft($this->user, 'Payments', writerDefinition(['title']));

    expect($result->report->fresh()->tenant_id)->toBe($tenant->id);
});

function writerTenantMessage(): string
{
    return 'This report can\'t be changed without a workspace. Open it from inside a workspace.';
}

it('refuses to write when tenant awareness is on and no tenant resolves', function (): void {
    config(['data-lens.tenant_aware' => true]);

    expect(fn () => reportWriter()->createDraft($this->user, 'Payments', writerDefinition(['title'])))
        ->toThrow(InvalidReportDefinition::class, writerTenantMessage())
        ->and(CustomReport::query()->count())->toBe(0);
});

it('refuses to apply or undo when tenant awareness is on and no tenant resolves', function (): void {
    $tenant = Tenant::create(['name' => 'Tenant 1']);
    config(['data-lens.tenant_aware' => true, 'data-lens.cache.tenant_resolver' => fn (): int => $tenant->id]);
    $draft = writerDraftFor($this->user);
    $firstRevisionId = $draft->revisions()->first()->getKey();
    config(['data-lens.cache.tenant_resolver' => null]);

    expect(fn () => reportWriter()->apply($draft, writerDefinition(['title', 'content']), $this->user))
        ->toThrow(InvalidReportDefinition::class, writerTenantMessage())
        ->and(fn () => reportWriter()->undo($draft, $firstRevisionId, $this->user))
        ->toThrow(InvalidReportDefinition::class, writerTenantMessage())
        ->and($draft->revisions()->count())->toBe(1);
});

it('refuses to change a draft that belongs to another workspace', function (): void {
    $first = Tenant::create(['name' => 'Tenant 1']);
    $second = Tenant::create(['name' => 'Tenant 2']);
    config(['data-lens.tenant_aware' => true, 'data-lens.cache.tenant_resolver' => fn (): int => $first->id]);
    $draft = writerDraftFor($this->user);
    config(['data-lens.cache.tenant_resolver' => fn (): int => $second->id]);

    expect(fn () => reportWriter()->apply($draft, writerDefinition(['title', 'content']), $this->user))
        ->toThrow(InvalidReportDefinition::class, 'This report belongs to another workspace. Open it from inside that workspace.')
        ->and($draft->revisions()->count())->toBe(1);
});

it('writes nothing when a new draft is invalid', function (): void {
    expect(fn () => reportWriter()->createDraft($this->user, 'Payments', writerDefinition(['not_a_column'])))
        ->toThrow(InvalidReportDefinition::class)
        ->and(CustomReport::query()->count())->toBe(0)
        ->and(CustomReportRevision::query()->count())->toBe(0);
});

it('refuses a new draft that lists a column outside the allowlist', function (): void {
    expect(fn () => reportWriter()->createDraft($this->user, 'Payments', writerDefinition(['content']), new PostFilterAllowlist))
        ->toThrow(InvalidReportDefinition::class, 'The column Content isn\'t available for this report.')
        ->and(CustomReport::query()->count())->toBe(0);
});

it('refuses a new draft whose summary already has an id', function (): void {
    expect(fn () => reportWriter()->createDraft($this->user, 'Payments', writerDefinition(['title'], summaries: [writerSummary('By author', 99)])))
        ->toThrow(InvalidReportDefinition::class, 'isn\'t part of this report')
        ->and(CustomReport::query()->count())->toBe(0);
});

it('stores the previous state and reports what changed', function (): void {
    $draft = writerDraftFor($this->user);

    $result = reportWriter()->apply($draft, writerDefinition(['title', 'user.name']), $this->user);

    expect($result->changeSummary)->toBe(['Added column Name'])
        ->and(CustomReportRevision::query()->find($result->revisionId)->definition['columns'])->toHaveCount(1)
        ->and(CustomReportRevision::query()->find($result->revisionId)->change_summary)->toBe(['Added column Name'])
        ->and($result->report->fresh()->columns->toCollection())->toHaveCount(2);
});

it('describes renames, removals, filters and model changes in plain language', function (): void {
    $draft = writerDraftFor($this->user, ['title', 'content']);

    $renamed = reportWriter()->apply($draft, writerDefinition([writerColumn('title', 'Headline'), 'content']), $this->user);
    $removed = reportWriter()->apply($draft->fresh(), writerDefinition([writerColumn('title', 'Headline')]), $this->user);
    $filtered = reportWriter()->apply($draft->fresh(), writerDefinition([writerColumn('title', 'Headline')], writerTitleFilter('A')), $this->user);
    $unfiltered = reportWriter()->apply($draft->fresh(), writerDefinition([writerColumn('title', 'Headline')]), $this->user);
    $switched = reportWriter()->apply($draft->fresh(), writerDefinition(['name'], model: User::class), $this->user);

    expect($renamed->changeSummary)->toBe(['Renamed column Title to Headline'])
        ->and($removed->changeSummary)->toBe(['Removed column Content'])
        ->and($filtered->changeSummary)->toBe(['Filtered to Title starts with “A”'])
        ->and($unfiltered->changeSummary)->toBe(['Removed all filters'])
        ->and($switched->changeSummary[0])->toStartWith('Changed the data to ')
        ->and($switched->changeSummary)->toContain('Removed column Headline', 'Added column Name');
});

it('names the added or removed column when two columns read the same field', function (): void {
    $draft = writerDraftFor($this->user, [writerColumn('title', 'Title')]);

    $added = reportWriter()->apply($draft, writerDefinition([writerColumn('title', 'Title'), writerColumn('title', 'Alias')]), $this->user);
    $removedFirst = reportWriter()->apply($draft->fresh(), writerDefinition([writerColumn('title', 'Alias')]), $this->user);
    $addedBack = reportWriter()->apply($draft->fresh(), writerDefinition([writerColumn('title', 'Title'), writerColumn('title', 'Alias')]), $this->user);
    $unchanged = reportWriter()->apply($draft->fresh(), writerDefinition([writerColumn('title', 'Title'), writerColumn('title', 'Alias')]), $this->user);

    $renamed = reportWriter()->apply($draft->fresh(), writerDefinition([writerColumn('title', 'Title'), writerColumn('title', 'Headline')]), $this->user);
    $reordered = reportWriter()->apply($draft->fresh(), writerDefinition([writerColumn('title', 'Headline'), writerColumn('title', 'Title')]), $this->user);

    expect($renamed->changeSummary)->toBe(['Renamed column Alias to Headline'])
        ->and($reordered->changeSummary)->toBe(['Reordered columns'])
        ->and($added->changeSummary)->toBe(['Added column Alias'])
        ->and($removedFirst->changeSummary)->toBe(['Removed column Title'])
        ->and($addedBack->changeSummary)->toBe(['Added column Title'])
        ->and($unchanged->changeSummary)->toBe([]);
});

it('ignores filter ids when comparing filters', function (): void {
    $draft = writerDraftFor($this->user);
    reportWriter()->apply($draft, writerDefinition(['title'], writerTitleFilter('A', 'first')), $this->user);

    $again = reportWriter()->apply($draft->fresh(), writerDefinition(['title'], writerTitleFilter('A', 'second')), $this->user);

    expect($again->changeSummary)->toBe([]);
});

it('does not report a filter change when a stored nested condition reads the same', function (array $stored): void {
    $draft = writerDraftFor($this->user);
    $group = fn (array $condition): array => [[
        'type' => 'filter_group',
        'data' => ['logic_operator' => 'and', 'expressions' => [
            ['type' => 'relationship_expression', 'data' => ['type' => 'has', 'parent_relationship' => 'user', 'child_relationship' => null, 'fields' => [
                ['type' => 'field_expression', 'data' => ['field' => 'name', 'operator' => 'in', 'value_start' => null, 'value_end' => null, ...$condition]],
            ]]],
        ]],
    ]];
    DB::table($draft->getTable())->where('id', $draft->id)->update(['filters' => json_encode($group($stored))]);

    $applied = reportWriter()->apply($draft->fresh(), writerDefinition(['title'], $group(['value' => ['Ada', 'Grace']])), $this->user);

    expect($applied->changeSummary)->toBe([]);
})->with([
    'stored as sent' => [['value' => ['Ada', 'Grace']]],
]);

it('reports a filter change when a legacy value_array condition comes back as a value', function (): void {
    $draft = writerDraftFor($this->user);
    $group = fn (array $condition): array => [[
        'type' => 'filter_group',
        'data' => ['logic_operator' => 'and', 'expressions' => [
            ['type' => 'relationship_expression', 'data' => ['type' => 'has', 'parent_relationship' => 'user', 'child_relationship' => null, 'fields' => [
                ['type' => 'field_expression', 'data' => ['field' => 'name', 'operator' => 'in', 'value_start' => null, 'value_end' => null, ...$condition]],
            ]]],
        ]],
    ]];
    DB::table($draft->getTable())->where('id', $draft->id)->update(['filters' => json_encode($group(['value' => null, 'value_array' => ['Ada', 'Grace']]))]);

    $applied = reportWriter()->apply($draft->fresh(), writerDefinition(['title'], $group(['value' => ['Ada', 'Grace']])), $this->user);

    expect($applied->changeSummary)->toHaveCount(1);
});

it('validates a change before it locks the draft', function (): void {
    $draft = writerDraftFor($this->user);
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });

    reportWriter()->apply($draft->fresh(), writerDefinition(['title', 'content']), $this->user);

    $firstCount = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'count('));
    $firstLock = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'for update'));

    expect($firstCount)->not->toBeFalse()
        ->and($firstLock)->not->toBeFalse()
        ->and($firstCount)->toBeLessThan($firstLock);
});

it('refuses an undo of the newest change as stale when the draft changed while it was validated', function (): void {
    $draft = writerDraftFor($this->user);
    $applied = reportWriter()->apply($draft->fresh(), writerDefinition(['title', 'content']), $this->user);
    $changed = false;
    DB::listen(function ($query) use (&$changed, $draft): void {
        if (! $changed && str_contains(strtolower($query->sql), 'count(')) {
            $changed = true;
            DB::table($draft->getTable())->where('id', $draft->id)->update(['columns' => json_encode([writerColumn('title'), writerColumn('user.name')]), 'updated_at' => now()->addSecond()]);
        }
    });

    expect(fn () => reportWriter()->undo($draft->fresh(), $applied->revisionId, $this->user, $applied->revisionId))
        ->toThrow(InvalidReportDefinition::class, writerUndoStale());
});

it('refuses a change when the draft changed while it was validated', function (): void {
    $draft = writerDraftFor($this->user);
    $changed = false;
    DB::listen(function ($query) use (&$changed, $draft): void {
        if (! $changed && str_contains(strtolower($query->sql), 'count(')) {
            $changed = true;
            DB::table($draft->getTable())->where('id', $draft->id)->update(['columns' => json_encode([writerColumn('title'), writerColumn('user.name')]), 'updated_at' => now()->addSecond()]);
        }
    });

    expect(fn () => reportWriter()->apply($draft->fresh(), writerDefinition(['title', 'content']), $this->user))
        ->toThrow(InvalidReportDefinition::class);

    expect(collect($draft->fresh()->columns->toCollection())->pluck('field')->all())->toBe(['title', 'name']);
});

it('keeps the stored operator between filter groups', function (): void {
    $draft = writerDraftFor($this->user);
    $draft->update(['settings' => ['filters' => ['global_logic_operator' => 'and'], 'api' => ['enabled' => false]]]);

    reportWriter()->apply($draft->fresh(), writerDefinition(['title'], writerTitleFilter('A')), $this->user);

    expect($draft->fresh()->settings->filters->globalLogicOperator->value)->toBe('and');
});

it('refuses to apply to a saved report', function (): void {
    $saved = CustomReport::factory()->createSimple([
        'data_model' => Post::class,
        'creator_id' => $this->user->id,
        'columns' => [writerColumn('title')],
    ])->fresh();

    expect(fn () => reportWriter()->apply($saved, writerDefinition(['title', 'content']), $this->user))
        ->toThrow(NotADraft::class, 'Only a draft can be changed this way. Open a working copy first.');
});

it('refuses to apply to another user\'s draft', function (): void {
    $draft = writerDraftFor($this->user);
    $other = User::factory()->create();

    expect(fn () => reportWriter()->apply($draft, writerDefinition(['title', 'content']), $other))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => reportWriter()->undo($draft, $draft->revisions()->first()->getKey(), $other))
        ->toThrow(AuthorizationException::class);
});

it('leaves the draft and its revisions unchanged when a change is invalid', function (): void {
    $draft = writerDraftFor($this->user);
    $before = $draft->fresh()->getRawOriginal('columns');

    expect(fn () => reportWriter()->apply($draft, writerDefinition(['title', 'not_a_column']), $this->user))
        ->toThrow(InvalidReportDefinition::class)
        ->and($draft->fresh()->getRawOriginal('columns'))->toBe($before)
        ->and($draft->revisions()->count())->toBe(1);
});

it('updates kept summaries in place, adds new ones and deletes dropped ones', function (): void {
    $draft = reportWriter()->createDraft($this->user, 'Payments', writerDefinition(['title', 'user.name'], summaries: [
        writerSummary('Kept'),
        writerSummary('Dropped'),
    ]))->report;
    [$kept, $dropped] = $draft->summaries()->orderBy('id')->get()->all();

    $result = reportWriter()->apply($draft->fresh(), writerDefinition(['title', 'user.name'], summaries: [
        writerSummary('Kept renamed', $kept->id),
        writerSummary('Added', null, 'title'),
    ]), $this->user);

    $summaries = $draft->summaries()->orderBy('id')->get();

    expect($summaries->pluck('name')->all())->toBe(['Kept renamed', 'Added'])
        ->and($summaries[0]->id)->toBe($kept->id)
        ->and(CustomReportSummary::query()->find($dropped->id))->toBeNull()
        ->and($result->changeSummary)->toBe([
            'Changed summary Kept renamed',
            'Added summary Added',
            'Removed summary Dropped',
        ]);
});

it('refuses a summary id that belongs to another report', function (): void {
    $draft = writerDraftFor($this->user, ['title', 'user.name']);
    $foreign = CustomReportSummary::factory()->create([
        'custom_report_id' => CustomReport::factory()->createSimple(['data_model' => Post::class, 'creator_id' => $this->user->id])->id,
    ]);

    expect(fn () => reportWriter()->apply($draft, writerDefinition(['title', 'user.name'], summaries: [writerSummary('Stolen', $foreign->id)]), $this->user))
        ->toThrow(InvalidReportDefinition::class, 'isn\'t part of this report')
        ->and($foreign->fresh()->name)->not->toBe('Stolen');
});

it('keeps an aggregate column hidden by a disabled feature when applying an inspected definition', function (): void {
    $draft = CustomReport::factory()->createSimple([
        'data_model' => User::class,
        'creator_id' => $this->user->id,
        'is_draft' => true,
        'columns' => [
            writerColumn('name'),
            ['field' => 'id', 'label' => 'Orders', 'type' => 'number', 'aggregate_function' => 'count', 'relationship' => 'orders', 'classification' => 'aggregate'],
        ],
    ])->fresh();

    config(['data-lens.features.aggregation.columns_enabled' => false]);

    $definition = app(ReportInspector::class)->definitionOf($draft);
    reportWriter()->apply($draft, $definition, $this->user);

    $stored = json_decode($draft->fresh()->getRawOriginal('columns'), true);

    expect($stored)->toHaveCount(2)
        ->and(collect($stored)->pluck('classification')->all())->toContain('aggregate');
});

it('undoes a change and stores the undone state as a revision', function (): void {
    $draft = writerDraftFor($this->user);
    $applied = reportWriter()->apply($draft, writerDefinition(['title', 'user.name']), $this->user);

    $undone = reportWriter()->undo($draft->fresh(), $applied->revisionId, $this->user);

    expect($undone->changeSummary)->toBe(['Removed column Name'])
        ->and($undone->report->columns->toCollection())->toHaveCount(1)
        ->and($draft->fresh()->revisions()->count())->toBe(3)
        ->and(CustomReportRevision::query()->find($undone->revisionId)->definition['columns'])->toHaveCount(2);
});

it('undoes back to the first state', function (): void {
    $draft = writerDraftFor($this->user);
    $first = $draft->revisions()->first();
    reportWriter()->apply($draft, writerDefinition(['title', 'content']), $this->user);

    $undone = reportWriter()->undo($draft->fresh(), $first->getKey(), $this->user);

    expect($undone->report->columns->toCollection()->pluck('field')->all())->toBe(['title']);
});

it('recreates a summary that was dropped since the revision', function (): void {
    $draft = reportWriter()->createDraft($this->user, 'Payments', writerDefinition(['title', 'user.name'], summaries: [writerSummary('By author')]))->report;
    $dropped = reportWriter()->apply($draft->fresh(), writerDefinition(['title', 'user.name']), $this->user);

    $undone = reportWriter()->undo($draft->fresh(), $dropped->revisionId, $this->user);

    expect($draft->summaries()->pluck('name')->all())->toBe(['By author'])
        ->and($undone->changeSummary)->toBe(['Added summary By author']);
});

it('refuses to undo to a revision whose summary cannot run', function (): void {
    Post::factory()->create(['title' => 'First']);
    $draft = reportWriter()->createDraft($this->user, 'Payments', writerDefinition(['title']))->report;
    $applied = reportWriter()->apply($draft, writerDefinition(['title', 'content']), $this->user);
    $stored = $draft->revisions()->findOrFail($applied->revisionId)->definition;
    $stored['summaries'] = [['id' => null, 'name' => 'Broken', 'configuration' => ['grouping' => ['columns' => [['field_name' => 'ghost.name']]], 'aggregations' => []]]];
    $draft->revisions()->whereKey($applied->revisionId)->update(['definition' => json_encode($stored)]);

    expect(fn () => reportWriter()->undo($draft->fresh(), $applied->revisionId, $this->user))
        ->toThrow(InvalidReportDefinition::class, 'The summary Broken can\'t run with these settings.');
});

it('refuses to undo with another report\'s revision', function (): void {
    $draft = writerDraftFor($this->user);
    $other = writerDraftFor($this->user, ['content']);
    $otherRevisionId = $other->revisions()->first()->getKey();

    expect(fn () => reportWriter()->undo($draft, $otherRevisionId, $this->user))
        ->toThrow(ModelNotFoundException::class)
        ->and($draft->fresh()->revisions()->count())->toBe(1);
});

it('counts rows with the operator stored on the draft', function (): void {
    foreach (['Apple', 'Banana', 'Cherry'] as $title) {
        Post::factory()->create(['title' => $title]);
    }
    $draft = writerDraftFor($this->user);
    $draft->update(['settings' => ['filters' => ['global_logic_operator' => 'and'], 'api' => ['enabled' => false]]]);
    $groups = array_merge(writerTitleFilter('A', 'one'), writerTitleFilter('B', 'two'));

    $result = reportWriter()->apply($draft->fresh(), writerDefinition(['title'], $groups), $this->user);

    expect($result->rowCount)->toBe(0)
        ->and(app(ReportDataService::class)->getCount($result->report))->toBe(0);
});

it('refuses a draft that was published since the caller loaded it', function (): void {
    $draft = writerDraftFor($this->user);
    $stale = $draft->fresh();
    DB::table($draft->getTable())->where('id', $draft->id)->update(['is_draft' => false]);

    expect(fn () => reportWriter()->apply($stale, writerDefinition(['title', 'content']), $this->user))
        ->toThrow(NotADraft::class)
        ->and(fn () => reportWriter()->undo($stale, $draft->revisions()->first()->getKey(), $this->user))
        ->toThrow(NotADraft::class)
        ->and($draft->revisions()->count())->toBe(1);
});

it('refuses a draft whose owner changed since the caller loaded it', function (): void {
    $draft = writerDraftFor($this->user);
    $stale = $draft->fresh();
    DB::table($draft->getTable())->where('id', $draft->id)->update(['creator_id' => User::factory()->create()->id]);

    expect(fn () => reportWriter()->apply($stale, writerDefinition(['title', 'content']), $this->user))
        ->toThrow(AuthorizationException::class);
});

it('takes the snapshot from the stored row, not the caller\'s instance', function (): void {
    $draft = writerDraftFor($this->user);
    $stale = $draft->fresh();
    reportWriter()->apply($draft->fresh(), writerDefinition(['title', 'content']), $this->user);

    $result = reportWriter()->apply($stale, writerDefinition(['title', 'user.name']), $this->user);

    expect($result->changeSummary)->toBe(['Removed column Content', 'Added column Name'])
        ->and(collect(CustomReportRevision::query()->find($result->revisionId)->definition['columns'])->pluck('field')->all())
        ->toBe(['title', 'content']);
});

it('restores a dropped summary with its id and identity columns', function (): void {
    $other = CustomReportSummary::factory()->create([
        'custom_report_id' => CustomReport::factory()->createSimple(['data_model' => Post::class, 'creator_id' => $this->user->id])->id,
    ]);
    $draft = reportWriter()->createDraft($this->user, 'Payments', writerDefinition(['title', 'user.name'], summaries: [writerSummary('By author')]))->report;
    $summary = $draft->summaries()->first();
    $widgets = [['id' => 'w1', 'placement' => 'header', 'is_active' => true]];
    $summary->forceFill(['source_summary_id' => $other->id, 'widget_configurations' => $widgets, 'cache_enabled' => false])->save();
    $dropped = reportWriter()->apply($draft->fresh(), writerDefinition(['title', 'user.name']), $this->user);

    reportWriter()->undo($draft->fresh(), $dropped->revisionId, $this->user);

    $restored = $draft->summaries()->first();

    expect($restored->id)->toBe($summary->id)
        ->and($restored->source_summary_id)->toBe($other->id)
        ->and($restored->widget_configurations)->toEqual($widgets)
        ->and($restored->cache_enabled)->toBeFalse()
        ->and($restored->name)->toBe('By author');
});

it('restores a dropped summary on a host summary model that changes what it serializes', function (string $hostSummaryModel): void {
    $summaryModel = DataLens::customReportSummaryModel();
    DataLens::useCustomReportSummaryModel($hostSummaryModel);

    try {
        $draft = reportWriter()->createDraft($this->user, 'Payments', writerDefinition(['title', 'user.name'], summaries: [writerSummary('By author')]))->report;
        $summary = $draft->summaries()->first();
        $summary->forceFill(['cache_enabled' => false])->save();
        $dropped = reportWriter()->apply($draft->fresh(), writerDefinition(['title', 'user.name']), $this->user);

        reportWriter()->undo($draft->fresh(), $dropped->revisionId, $this->user);

        $restored = $draft->summaries()->first();

        expect($restored->id)->toBe($summary->id)
            ->and($restored->cache_enabled)->toBeFalse();
    } finally {
        DataLens::useCustomReportSummaryModel($summaryModel);
    }
})->with([
    'appended and hidden attributes' => CustomReportSummaryWithAppends::class,
    'a visible list' => CustomReportSummaryWithVisible::class,
]);

it('restores a dropped summary without a source that no longer exists', function (): void {
    $other = CustomReportSummary::factory()->create([
        'custom_report_id' => CustomReport::factory()->createSimple(['data_model' => Post::class, 'creator_id' => $this->user->id])->id,
    ]);
    $draft = reportWriter()->createDraft($this->user, 'Payments', writerDefinition(['title', 'user.name'], summaries: [writerSummary('By author')]))->report;
    $draft->summaries()->first()->update(['source_summary_id' => $other->id]);
    $dropped = reportWriter()->apply($draft->fresh(), writerDefinition(['title', 'user.name']), $this->user);
    $other->delete();

    reportWriter()->undo($draft->fresh(), $dropped->revisionId, $this->user);

    expect($draft->summaries()->first()->source_summary_id)->toBeNull();
});

it('clears caches after the write commits', function (): void {
    $draft = reportWriter()->createDraft($this->user, 'Payments', writerDefinition(['title', 'user.name'], summaries: [writerSummary('By author')]))->report;
    $baseLevel = DB::transactionLevel();
    $levels = [];
    Event::listen(CacheFlushed::class, function () use (&$levels): void {
        $levels[] = DB::transactionLevel();
    });

    reportWriter()->apply($draft->fresh(), writerDefinition(['title'], summaries: []), $this->user);

    expect(count($levels))->toBeGreaterThan(1)
        ->and(end($levels))->toBe($baseLevel);
});

it('describes a column reorder and a changed column in plain language', function (): void {
    $draft = writerDraftFor($this->user, ['title', 'content']);

    $reordered = reportWriter()->apply($draft, writerDefinition(['content', 'title']), $this->user);
    $changed = reportWriter()->apply($draft->fresh(), writerDefinition([array_merge(writerColumn('content'), ['type' => 'date']), 'title']), $this->user);

    expect($reordered->changeSummary)->toBe(['Reordered columns'])
        ->and($changed->changeSummary)->toBe(['Changed column Content']);
});

function writerUndoStale(): string
{
    return 'This change can\'t be undone because the report changed after it.';
}

it('undoes when the expected revision is still the newest and nothing changed since', function (): void {
    $draft = writerDraftFor($this->user);
    $applied = reportWriter()->apply($draft, writerDefinition(['title', 'content']), $this->user);

    $undone = reportWriter()->undo($draft->fresh(), $applied->revisionId, $this->user, $applied->revisionId);

    expect($undone->report->columns->toCollection())->toHaveCount(1);
});

it('refuses an undo when a newer revision exists', function (): void {
    $draft = writerDraftFor($this->user);
    $first = reportWriter()->apply($draft, writerDefinition(['title', 'content']), $this->user);
    reportWriter()->apply($draft->fresh(), writerDefinition(['title', 'user.name']), $this->user);

    expect(fn () => reportWriter()->undo($draft->fresh(), $first->revisionId, $this->user, $first->revisionId))
        ->toThrow(InvalidReportDefinition::class, writerUndoStale())
        ->and($draft->revisions()->count())->toBe(3);
});

it('refuses an undo when the draft was edited after the expected revision', function (): void {
    $draft = writerDraftFor($this->user);
    $applied = reportWriter()->apply($draft, writerDefinition(['title', 'content']), $this->user);
    DB::table($draft->getTable())->where('id', $draft->id)->update(['updated_at' => now()->addHour()]);

    expect(fn () => reportWriter()->undo($draft->fresh(), $applied->revisionId, $this->user, $applied->revisionId))
        ->toThrow(InvalidReportDefinition::class, writerUndoStale())
        ->and($draft->revisions()->count())->toBe(2);
});

it('undoes without the expectation even when the draft was edited since', function (): void {
    $draft = writerDraftFor($this->user);
    $applied = reportWriter()->apply($draft, writerDefinition(['title', 'content']), $this->user);
    DB::table($draft->getTable())->where('id', $draft->id)->update(['updated_at' => now()->addHour()]);

    $undone = reportWriter()->undo($draft->fresh(), $applied->revisionId, $this->user);

    expect($undone->report->columns->toCollection())->toHaveCount(1);
});

it('accepts its own revision when the write crosses a second boundary', function (): void {
    $draft = writerDraftFor($this->user);
    $reportTable = $draft->getTable();
    DB::listen(function ($query) use ($reportTable): void {
        if (str_starts_with(strtolower($query->sql), "update `{$reportTable}`") && ! Carbon::hasTestNow()) {
            Carbon::setTestNow(now()->addSeconds(5));
        }
    });

    $applied = reportWriter()->apply($draft->fresh(), writerDefinition(['title', 'content']), $this->user);
    $undone = reportWriter()->undo($draft->fresh(), $applied->revisionId, $this->user, $applied->revisionId);
    Carbon::setTestNow();

    expect($undone->report->columns->toCollection())->toHaveCount(1);
});

it('bumps the report when a summary is edited by hand', function (): void {
    $draft = reportWriter()->createDraft($this->user, 'Payments', writerDefinition(['title', 'user.name'], summaries: [writerSummary('By author')]))->report;
    DB::table($draft->getTable())->where('id', $draft->id)->update(['updated_at' => now()->subDays(30)]);

    $draft->summaries()->first()->update(['name' => 'Renamed by hand']);

    expect($draft->fresh()->updated_at->isAfter(now()->subMinute()))->toBeTrue();
});

it('does not bump the report when only the summary cache metadata is cleared', function (): void {
    $draft = reportWriter()->createDraft($this->user, 'Payments', writerDefinition(['title', 'user.name'], summaries: [writerSummary('By author')]))->report;
    $summary = $draft->summaries()->first();
    DB::table($summary->getTable())->where('id', $summary->id)->update(['cached_data' => json_encode(['record_count' => 3]), 'cached_at' => now()]);
    DB::table($draft->getTable())->where('id', $draft->id)->update(['updated_at' => now()->subDays(30)]);

    app(SummaryDataService::class)->clearSummaryCache($summary->fresh());

    expect($draft->fresh()->updated_at->isBefore(now()->subDay()))->toBeTrue();
});

it('writes summary cache metadata without saving the report', function (bool $clear): void {
    $draft = reportWriter()->createDraft($this->user, 'Payments', writerDefinition(['title', 'user.name'], summaries: [writerSummary('By author')]))->report;
    $summary = $draft->summaries()->first();
    $summary->forceFill(['cache_enabled' => true])->save();
    $summary = $summary->fresh();
    $reportSaves = 0;
    Event::listen('eloquent.saved: ' . DataLens::customReportModel(), function () use (&$reportSaves): void {
        $reportSaves++;
    });

    if ($clear) {
        app(SummaryDataService::class)->getSummaryData($summary);
        $summary = $summary->fresh();
        $reportSaves = 0;
    }

    $clear ? app(SummaryDataService::class)->clearSummaryCache($summary) : app(SummaryDataService::class)->getSummaryData($summary);

    expect($reportSaves)->toBe(0)
        ->and($summary->fresh()->cached_at === null)->toBe($clear);
})->with(['generated' => false, 'cleared' => true]);

it('ends a write with the report stamped at the revision time', function (): void {
    $draft = reportWriter()->createDraft($this->user, 'Payments', writerDefinition(['title', 'user.name'], summaries: [writerSummary('By author')]))->report;
    $summaryId = $draft->summaries()->first()->id;

    $applied = reportWriter()->apply($draft->fresh(), writerDefinition(['title', 'user.name'], summaries: [writerSummary('Renamed', $summaryId)]), $this->user);

    expect($draft->fresh()->updated_at->equalTo(CustomReportRevision::query()->find($applied->revisionId)->created_at))->toBeTrue();
});

it('refuses to create a draft on a report model and stores nothing', function (): void {
    expect(fn () => reportWriter()->createDraft($this->user, 'Reports', writerDefinition(['name'], model: HostCustomReport::class)))
        ->toThrow(InvalidReportDefinition::class);

    expect(CustomReport::query()->count())->toBe(0);
});

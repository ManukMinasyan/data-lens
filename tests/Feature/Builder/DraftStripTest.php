<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Padmission\DataLens\Builder\NotADraft;
use Padmission\DataLens\Builder\ReportDefinition;
use Padmission\DataLens\Builder\ReportWriter;
use Padmission\DataLens\Builder\SummaryDependencyBroken;
use Padmission\DataLens\Data\Filters\AggregateFilterExpression;
use Padmission\DataLens\Data\Filters\FieldExpression;
use Padmission\DataLens\Data\Filters\RelationshipExpression;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Enums\ScheduleStatus;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Models\DataLensDashboardWidgetConfiguration;
use Padmission\DataLens\Resources\CustomReportResource;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Spatie\LaravelData\Casts\DateTimeInterfaceCast;
use Spatie\LaravelData\Casts\EnumCast;
use Spatie\LaravelData\Support\DataConfig;
use Spatie\LaravelData\Support\DataContainer;
use Spatie\LaravelData\Transformers\EnumTransformer;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app()->setBasePath(dirname(__DIR__, 3));
    Filament::setCurrentPanel(Filament::getPanel('test'));

    config(['data.transformers' => [BackedEnum::class => EnumTransformer::class]]);
    app()->forgetInstance(DataConfig::class);
    resetDataContainer();

    DataLensPlugin::get()->modelDirectories([dirname(__DIR__, 2) . '/Fixtures/Models']);

    $this->creator = User::factory()->create();
    $this->recipient = User::factory()->create();
});

function resetDataContainer(): void
{
    $property = new ReflectionProperty(DataContainer::class, 'instance');
    $property->setValue(null, (new ReflectionClass(DataContainer::class))->newInstanceWithoutConstructor());
}

afterEach(fn () => resetDataContainer());

function stripDefinition(array $columns, array $summaries = []): ReportDefinition
{
    return ReportDefinition::from([
        'data_model' => Post::class,
        'columns' => array_map(function (array | string $column): array {
            if (is_array($column)) {
                return $column;
            }

            return [
                'field' => $column,
                'label' => str($column)->headline()->toString(),
                'type' => 'text',
                'classification' => 'simple',
                'relationship' => null,
            ];
        }, $columns),
        'filter_groups' => [],
        'summaries' => $summaries,
    ]);
}

function stripSummary(string $name, ?int $id = null, string $groupField = 'title'): array
{
    return [
        'id' => $id,
        'name' => $name,
        'configuration' => ['grouping' => ['columns' => [['field_name' => $groupField]]], 'aggregations' => []],
    ];
}

function stripWriter(): ReportWriter
{
    return app(ReportWriter::class);
}

function stripSavedReport(User $creator, string $name = 'Sales', array $summaries = []): CustomReport
{
    $draft = stripWriter()->createDraft($creator, $name, stripDefinition(['title', 'content'], $summaries))->report;

    return stripWriter()->publish($draft, $creator);
}

function stripEnableFormDataCasts(): void
{
    config(['data.casts' => [
        DateTimeInterface::class => DateTimeInterfaceCast::class,
        BackedEnum::class => EnumCast::class,
    ]]);
    app()->forgetInstance(DataConfig::class);
    app(DataConfig::class)->enforceMorphMap([
        'field_expression' => FieldExpression::class,
        'relationship_expression' => RelationshipExpression::class,
        'aggregate_expression' => AggregateFilterExpression::class,
    ]);
    resetDataContainer();
}

function stripView(User $user, CustomReport $record): Testable
{
    return Livewire::actingAs($user)->test(ViewCustomReport::class, ['record' => $record->getRouteKey()]);
}

function stripUrl(CustomReport $record): string
{
    return CustomReportResource::getUrl('view', ['record' => $record]);
}

it('saves a plain draft under a name', function (): void {
    $draft = stripWriter()->createDraft($this->creator, 'Payments', stripDefinition(['title']))->report;

    stripView($this->creator, $draft)
        ->assertSee('Draft report')
        ->assertSee('Only you can see this.')
        ->assertActionHasLabel('publishDraft', 'Save report')
        ->mountAction('publishDraft')
        ->assertActionDataSet(['name' => 'Payments'])
        ->setActionData(['name' => 'Q3 payments'])
        ->callMountedAction()
        ->assertNotified('Report saved')
        ->assertRedirect(stripUrl($draft));

    expect($draft->fresh())->is_draft->toBeFalse()->name->toBe('Q3 payments');
});

it('requires a name to save a plain draft', function (): void {
    $draft = stripWriter()->createDraft($this->creator, 'Payments', stripDefinition(['title']))->report;

    stripView($this->creator, $draft)
        ->callAction('publishDraft', data: ['name' => ''])
        ->assertHasActionErrors(['name' => 'required']);

    expect($draft->fresh()->is_draft)->toBeTrue();
});

it('shows who a creator\'s save affects', function (): void {
    $original = stripSavedReport($this->creator, summaries: [stripSummary('By title'), stripSummary('By content', null, 'content')]);
    $original->users()->attach([$this->recipient->id, User::factory()->create()->id]);
    CustomReportSchedule::factory()->create(['custom_report_id' => $original->id, 'status' => ScheduleStatus::ACTIVE]);
    DataLensDashboardWidgetConfiguration::query()->create(['custom_report_id' => $original->id, 'summary_id' => $original->summaries()->first()->id, 'widget_id' => 'w1']);
    $original->forceFill(['settings' => ['filters' => ['global_logic_operator' => 'or'], 'api' => ['enabled' => true]]])->save();
    $copy = stripWriter()->workingCopyFor($original->fresh(), $this->creator);
    $kept = $copy->summaries()->where('name', 'By title')->first();
    stripWriter()->apply($copy, stripDefinition(['title', 'content'], [stripSummary('By title', $kept->id)]), $this->creator);

    stripView($this->creator, $copy)
        ->assertSee('Editing a draft of Sales')
        ->assertActionHasLabel('publishDraft', 'Save changes')
        ->mountAction('publishDraft')
        ->assertMountedActionModalSee([
            'Shared with 2 people',
            '1 schedule sends it',
            '1 dashboard widget shows it',
            'Its API link stays live',
            '1 summary is updated in place',
            'Deletes summary By content',
        ]);
});

it('titles the save confirmation after what it does', function (): void {
    $original = stripSavedReport($this->creator);
    $copy = stripWriter()->workingCopyFor($original, $this->creator);

    stripView($this->creator, $copy)
        ->mountAction('publishDraft')
        ->assertMountedActionModalSee(['Save changes to Sales?', 'This replaces the saved version of Sales with your changes.'])
        ->assertMountedActionModalDontSee('Are you sure');

    $original->users()->attach($this->recipient);
    $recipientCopy = stripWriter()->workingCopyFor($original, $this->recipient);

    stripView($this->recipient, $recipientCopy)
        ->mountAction('publishDraft')
        ->assertMountedActionModalSee('Save as my copy')
        ->assertMountedActionModalDontSee('Are you sure');
});

it('names the summaries in the blocked save message for one and for several', function (): void {
    $one = (new SummaryDependencyBroken(['By city' => ['city']]))->getMessage();
    $several = (new SummaryDependencyBroken(['By city' => ['city'], 'By month' => ['month']]))->getMessage();

    expect($one)->toBe("Save is blocked. By city can't work without the columns this version removes (City). Fix this or put the columns back.")
        ->and($several)->toContain('By city, By month can\'t work without');
});

it('asks for no impact when nothing else depends on the report', function (): void {
    $original = stripSavedReport($this->creator);
    $copy = stripWriter()->workingCopyFor($original, $this->creator);

    stripView($this->creator, $copy)
        ->mountAction('publishDraft')
        ->assertMountedActionModalDontSee('Saving changes the report other people already use.');
});

it('saves a creator\'s working copy onto the original and opens it', function (): void {
    $original = stripSavedReport($this->creator);
    $copy = stripWriter()->workingCopyFor($original, $this->creator);
    stripWriter()->apply($copy, stripDefinition(['title']), $this->creator);

    stripView($this->creator, $copy)
        ->callAction('publishDraft')
        ->assertNotified('Report saved')
        ->assertRedirect(stripUrl($original));

    expect(CustomReport::query()->find($copy->id))->toBeNull()
        ->and(collect($original->fresh()->columns)->pluck('field')->all())->toBe(['title']);
});

it('saves a column edited in the slideover of a working copy onto the original', function (): void {
    stripEnableFormDataCasts();

    $original = stripSavedReport($this->creator);
    $copy = stripWriter()->workingCopyFor($original, $this->creator);

    $view = stripView($this->creator, $copy)->mountAction('edit');
    $columnKey = array_keys($view->get('mountedActions.0.data.columns'))[0];

    $view
        ->set("mountedActions.0.data.columns.{$columnKey}.label", 'Renamed title')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    stripView($this->creator, $copy->fresh())
        ->callAction('publishDraft')
        ->assertRedirect(stripUrl($original));

    expect(CustomReport::query()->find($copy->id))->toBeNull()
        ->and(collect($original->fresh()->columns)->map(fn (array $column): array => [$column['field'], $column['label']])->all())
        ->toBe([['title', 'Renamed title'], ['content', 'Content']]);
});

function stripPostsTotalDefinition(?string $classification): ReportDefinition
{
    return ReportDefinition::from([
        'data_model' => User::class,
        'columns' => [array_filter([
            'field' => 'id',
            'label' => 'Posts',
            'type' => 'number',
            'classification' => $classification,
            'aggregate_function' => 'count',
            'relationship' => 'posts',
            'settings' => ['aggregate_filters_logic_operator' => 'and'],
        ], fn (mixed $value): bool => $value !== null)],
        'filter_groups' => [],
        'summaries' => [],
    ]);
}

it('keeps a builder total column a total when the slideover saves it', function (?string $classification): void {
    stripEnableFormDataCasts();
    $draft = stripWriter()->createDraft($this->creator, 'Posts per person', stripPostsTotalDefinition($classification))->report;

    stripView($this->creator, $draft)
        ->mountAction('edit')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(collect(json_decode($draft->fresh()->getRawOriginal('columns')))->map(fn (object $column): array => [
        $column->classification, $column->aggregate_function, $column->settings->classification,
    ])->all())->toBe([['aggregate', 'count', 'aggregate']]);
})->with([
    'sent as a total' => ['aggregate'],
    'sent without a classification' => [null],
]);

it('reports no change when the same total column is applied again', function (): void {
    stripEnableFormDataCasts();
    $draft = stripWriter()->createDraft($this->creator, 'Posts per person', stripPostsTotalDefinition('aggregate'))->report;

    expect(stripWriter()->apply($draft, stripPostsTotalDefinition('aggregate'), $this->creator)->changeSummary)->toBe([]);
});

it('offers Save as my copy to someone who did not create the original', function (): void {
    $original = stripSavedReport($this->creator);
    $original->users()->attach($this->recipient);
    $copy = stripWriter()->workingCopyFor($original, $this->recipient);

    stripView($this->recipient, $copy)
        ->assertActionHasLabel('publishDraft', 'Save as my copy')
        ->mountAction('publishDraft')
        ->assertMountedActionModalSee('This saves your working copy as your own report named Copy of Sales. The original stays as it is.')
        ->callMountedAction()
        ->assertNotified('Report saved')
        ->assertRedirect(stripUrl($copy));

    expect($copy->fresh())->is_draft->toBeFalse()->name->toBe('Copy of Sales')
        ->and($original->fresh()->name)->toBe('Sales');
});

function stripBrokenCopy(User $creator): array
{
    $writerColumn = ['field' => 'name', 'label' => 'Writer', 'type' => 'text', 'classification' => 'simple', 'relationship' => 'user'];
    $draft = stripWriter()->createDraft($creator, 'Sales', stripDefinition(['title', $writerColumn], [stripSummary('By author', null, 'user.name')]))->report;
    $original = stripWriter()->publish($draft, $creator);
    $copy = stripWriter()->workingCopyFor($original, $creator);
    $copy = stripWriter()->apply($copy, stripDefinition(['title'], [stripSummary('By author', $copy->summaries()->first()->id, 'user.name')]), $creator)->report;

    return [$original, $copy, $original->getRawOriginal('columns')];
}

it('offers Fix the summary or Save as new report when a summary would break', function (): void {
    [, $copy] = stripBrokenCopy($this->creator);

    stripView($this->creator, $copy)
        ->callAction('publishDraft')
        ->assertActionMounted('saveAsNewReport')
        ->assertMountedActionModalSee(['By author', 'Fix the summary', 'Save as new report'])
        ->assertMountedActionModalDontSee('Cancel');

    expect($copy->fresh()->is_draft)->toBeTrue();
});

it('saves as a new report from the broken summary prompt', function (): void {
    [$original, $copy, $originalColumns] = stripBrokenCopy($this->creator);

    stripView($this->creator, $copy)
        ->callAction('publishDraft')
        ->assertActionDataSet(['name' => 'Copy of Sales'])
        ->setActionData(['name' => 'Sales by month'])
        ->callMountedAction()
        ->assertNotified('Report saved')
        ->assertRedirect(stripUrl($copy));

    expect($copy->fresh())->is_draft->toBeFalse()->name->toBe('Sales by month')
        ->and($original->fresh()->getRawOriginal('columns'))->toBe($originalColumns);
});

it('keeps the draft when the broken summary prompt is closed', function (): void {
    [$original, $copy] = stripBrokenCopy($this->creator);

    stripView($this->creator, $copy)
        ->callAction('publishDraft')
        ->unmountAction();

    expect($copy->fresh()->is_draft)->toBeTrue()
        ->and(CustomReport::query()->find($original->id))->not->toBeNull();
});

it('offers Save as new report to a recipient who lost access to the original', function (): void {
    $original = stripSavedReport($this->creator);
    $original->users()->attach($this->recipient);
    $copy = stripWriter()->workingCopyFor($original, $this->recipient);
    $original->users()->detach($this->recipient);

    stripView($this->recipient, $copy)
        ->callAction('publishDraft')
        ->assertActionMounted('saveAsNewReport')
        ->assertMountedActionModalSee(['You can no longer see the report this copy was made from.', 'Cancel'])
        ->assertMountedActionModalDontSee('Fix the summary');

    expect($copy->fresh()->is_draft)->toBeTrue();
});

it('offers Save as new report instead of Save changes when the host no longer lets the creator update the original', function (): void {
    $original = stripSavedReport($this->creator);
    $copy = stripWriter()->workingCopyFor($original, $this->creator);
    $copy = stripWriter()->apply($copy, stripDefinition(['title']), $this->creator)->report;
    Gate::before(fn ($user, string $ability): ?bool => $ability === 'update' ? false : null);

    stripView($this->creator, $copy)
        ->callAction('publishDraft')
        ->assertActionMounted('saveAsNewReport')
        ->assertMountedActionModalSee(["You can't change Sales. Save your changes as a new report instead.", 'Cancel']);

    expect($copy->fresh()->is_draft)->toBeTrue()
        ->and($original->fresh()->columns->toCollection())->toHaveCount(2);
});

it('tells a creator who may neither update the original nor create reports why nothing can be saved', function (): void {
    $original = stripSavedReport($this->creator);
    $copy = stripWriter()->workingCopyFor($original, $this->creator);
    Gate::before(fn ($user, string $ability): ?bool => in_array($ability, ['update', 'create'], true) ? false : null);

    stripView($this->creator, $copy)
        ->callAction('publishDraft')
        ->assertNotified("You can't change Sales or create reports.")
        ->assertActionNotMounted('saveAsNewReport');

    expect($copy->fresh()->is_draft)->toBeTrue();
});

it('refuses to save a draft as a report when the host does not let the user create reports', function (string $action, array $data): void {
    $draft = stripWriter()->createDraft($this->creator, 'Payments', stripDefinition(['title']))->report;
    Gate::before(fn ($user, string $ability): ?bool => $ability === 'create' ? false : null);

    stripView($this->creator, $draft)
        ->callAction($action, $data)
        ->assertNotified("You can't create reports.");

    expect($draft->fresh()->is_draft)->toBeTrue();
})->with([
    'save report' => ['publishDraft', ['name' => 'Payments']],
    'save as new report' => ['saveAsNewReport', ['name' => 'Copy of Payments']],
]);

it('refuses Save as my copy when the host does not let the recipient create reports', function (): void {
    $original = stripSavedReport($this->creator);
    $original->users()->attach($this->recipient);
    $copy = stripWriter()->workingCopyFor($original->fresh(), $this->recipient);
    Gate::before(fn ($user, string $ability): ?bool => $ability === 'create' ? false : null);

    stripView($this->recipient, $copy)
        ->callAction('publishDraft')
        ->assertNotified("You can't create reports.");

    expect($copy->fresh()->is_draft)->toBeTrue();
});

it('offers Save as new report when the original changed after the working copy was made', function (): void {
    $original = stripSavedReport($this->creator);
    $copy = stripWriter()->workingCopyFor($original, $this->creator);
    $this->travel(2)->seconds();
    $original->fresh()->update(['name' => 'Renamed meanwhile']);

    stripView($this->creator, $copy)
        ->callAction('publishDraft')
        ->assertActionMounted('saveAsNewReport')
        ->assertMountedActionModalSee(['changed after you started editing it', 'Cancel'])
        ->assertMountedActionModalDontSee('Fix the summary');

    expect($copy->fresh()->is_draft)->toBeTrue()
        ->and($original->fresh()->name)->toBe('Renamed meanwhile');
});

it('suggests Copy of the draft name when a plain draft is saved as a new report', function (): void {
    $draft = stripWriter()->createDraft($this->creator, 'Payments', stripDefinition(['title']))->report;

    stripView($this->creator, $draft)
        ->mountAction('saveAsNewReport')
        ->assertActionDataSet(['name' => 'Copy of Payments']);
});

it('discards a working copy and returns to the original', function (): void {
    $original = stripSavedReport($this->creator);
    $copy = stripWriter()->workingCopyFor($original, $this->creator);

    stripView($this->creator, $copy)
        ->mountAction('discardDraft')
        ->assertMountedActionModalSee('Discard this draft? This can\'t be undone.')
        ->callMountedAction()
        ->assertRedirect(stripUrl($original));

    expect(CustomReport::query()->find($copy->id))->toBeNull()
        ->and(CustomReport::query()->find($original->id))->not->toBeNull();
});

it('discards a plain draft and returns to the list', function (): void {
    $draft = stripWriter()->createDraft($this->creator, 'Payments', stripDefinition(['title']))->report;

    stripView($this->creator, $draft)
        ->callAction('discardDraft')
        ->assertRedirect(CustomReportResource::getUrl('index'));

    expect(CustomReport::query()->find($draft->id))->toBeNull();
});

it('offers Discard and no Delete on a draft or a working copy', function (): void {
    $draft = stripWriter()->createDraft($this->creator, 'Payments', stripDefinition(['title']))->report;
    $copy = stripWriter()->workingCopyFor(stripSavedReport($this->creator), $this->creator);

    foreach ([$draft, $copy] as $report) {
        stripView($this->creator, $report)
            ->assertActionVisible('discardDraft')
            ->assertActionHidden('delete');
    }
});

it('shows no strip and no save on a saved report', function (): void {
    $saved = stripSavedReport($this->creator);

    stripView($this->creator, $saved)
        ->assertDontSee('Draft report')
        ->assertDontSee('Editing a draft of')
        ->assertActionHidden('publishDraft')
        ->assertActionHidden('discardDraft')
        ->assertActionVisible('delete');
});

it('shows the intro only when the save reaches other people', function (): void {
    $apiOnly = stripSavedReport($this->creator);
    $apiOnly->forceFill(['settings' => ['filters' => ['global_logic_operator' => 'or'], 'api' => ['enabled' => true]]])->save();
    $apiCopy = stripWriter()->workingCopyFor($apiOnly->fresh(), $this->creator);

    stripView($this->creator, $apiCopy)
        ->mountAction('publishDraft')
        ->assertMountedActionModalSee(['Saving changes the report other people already use.', 'Its API link stays live']);

    $summaryOnly = stripSavedReport($this->creator, 'Orders', [stripSummary('By title'), stripSummary('By content', null, 'content')]);
    $summaryCopy = stripWriter()->workingCopyFor($summaryOnly, $this->creator);
    stripWriter()->apply($summaryCopy, stripDefinition(['title', 'content'], [stripSummary('By title', $summaryCopy->summaries()->where('name', 'By title')->first()->id)]), $this->creator);

    stripView($this->creator, $summaryCopy)
        ->mountAction('publishDraft')
        ->assertMountedActionModalSee('Deletes summary By content')
        ->assertMountedActionModalDontSee('Saving changes the report other people already use.');
});

it('treats a working copy whose original cannot be found like a plain draft', function (): void {
    $original = stripSavedReport($this->creator);
    $copy = stripWriter()->workingCopyFor($original, $this->creator);
    CustomReport::addGlobalScope('hideOriginal', fn ($query) => $query->where($query->qualifyColumn('id'), '!=', $original->id));

    stripView($this->creator, $copy)
        ->assertSee('Draft report')
        ->assertDontSee('Editing a draft of')
        ->assertActionHasLabel('publishDraft', 'Save report')
        ->mountAction('publishDraft')
        ->assertActionDataSet(['name' => 'Sales'])
        ->setActionData(['name' => 'Sales again'])
        ->callMountedAction()
        ->assertRedirect(stripUrl($copy));

    expect($copy->fresh())->is_draft->toBeFalse()->name->toBe('Sales again');
});

it('suggests the draft name when the original cannot be found', function (): void {
    $original = stripSavedReport($this->creator);
    $copy = stripWriter()->workingCopyFor($original, $this->creator);
    CustomReport::addGlobalScope('hideOriginal', fn ($query) => $query->where($query->qualifyColumn('id'), '!=', $original->id));

    stripView($this->creator, $copy)
        ->mountAction('saveAsNewReport')
        ->assertActionDataSet(['name' => 'Copy of Sales']);
});

it('returns a recipient to the list when they can no longer see the original', function (): void {
    $original = stripSavedReport($this->creator);
    $original->users()->attach($this->recipient);
    $copy = stripWriter()->workingCopyFor($original, $this->recipient);
    $original->users()->detach($this->recipient);

    stripView($this->recipient, $copy)
        ->callAction('discardDraft')
        ->assertRedirect(CustomReportResource::getUrl('index'));

    expect(CustomReport::query()->find($copy->id))->toBeNull();
});

class CombinedTabsViewCustomReport extends ViewCustomReport
{
    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }
}

it('renders the report info once when the host combines relation manager tabs with content', function (): void {
    config(['data-lens.features.report_info_section_visible' => true]);
    $saved = stripSavedReport($this->creator);
    $copy = stripWriter()->workingCopyFor($saved, $this->creator);

    $html = Livewire::actingAs($this->creator)
        ->test(CombinedTabsViewCustomReport::class, ['record' => $copy->getRouteKey()])
        ->assertSee('Editing a draft of Sales')
        ->html();

    expect(substr_count($html, __('data-lens::data-lens.resource.info_section_description')))->toBe(1);
});

it('renders the report info once with the strip when the info section is on', function (): void {
    config(['data-lens.features.report_info_section_visible' => true]);
    $copy = stripWriter()->workingCopyFor(stripSavedReport($this->creator), $this->creator);

    $html = stripView($this->creator, $copy)->assertSee('Editing a draft of Sales')->html();

    expect(substr_count($html, __('data-lens::data-lens.resource.info_section_description')))->toBe(1);
});

it('sends the page to the list when the draft vanishes while an action runs', function (string $action, string $writerMethod, array $data): void {
    $draft = stripWriter()->createDraft($this->creator, 'Payments', stripDefinition(['title']))->report;
    $tab = stripView($this->creator, $draft);
    $this->mock(ReportWriter::class)->shouldReceive($writerMethod)->andThrow(new ModelNotFoundException);

    $tab
        ->callAction($action, data: $data)
        ->assertNotified('This draft was already saved or discarded.')
        ->assertRedirect(CustomReportResource::getUrl('index'));
})->with([
    'save report' => ['publishDraft', 'publish', ['name' => 'Again']],
    'save as new report' => ['saveAsNewReport', 'publishAsNew', ['name' => 'Again']],
    'discard' => ['discardDraft', 'discard', []],
]);

it('opens the report when another tab saved the draft while an action runs', function (string $action, string $writerMethod, array $data): void {
    $draft = stripWriter()->createDraft($this->creator, 'Payments', stripDefinition(['title']))->report;
    $tab = stripView($this->creator, $draft);
    $this->mock(ReportWriter::class)->shouldReceive($writerMethod)->andThrow(NotADraft::create());

    $tab
        ->callAction($action, data: $data)
        ->assertNotified('This draft was already saved or discarded.')
        ->assertRedirect(stripUrl($draft));
})->with([
    'save report' => ['publishDraft', 'publish', ['name' => 'Again']],
    'save as new report' => ['saveAsNewReport', 'publishAsNew', ['name' => 'Again']],
    'discard' => ['discardDraft', 'discard', []],
]);

it('shows a danger notification when the report can no longer be saved as built', function (string $action): void {
    $draft = stripWriter()->createDraft($this->creator, 'Payments', stripDefinition(['title']))->report;
    $staleTab = stripView($this->creator, $draft);
    config(['data-lens.included_models' => [User::class]]);

    $staleTab
        ->callAction($action, data: ['name' => 'Again'])
        ->assertNotified()
        ->assertNoRedirect();

    expect($draft->fresh()->is_draft)->toBeTrue();
})->with(['publishDraft', 'saveAsNewReport']);

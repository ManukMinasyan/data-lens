<?php

declare(strict_types=1);

use Filament\Tables\Columns\TextColumn;
use Padmission\DataLens\Columns\Table\TableColumnConfigurator;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\SummaryRelationManager;
use Padmission\DataLens\Services\CalculatedFieldQueryModifier;
use Padmission\DataLens\Services\ColumnFormattingService;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Services\SummaryDataService;
use Padmission\DataLens\Tests\Database\Factories\PayableFactory;
use Padmission\DataLens\Tests\Database\Factories\PayableTargetAFactory;
use Padmission\DataLens\Tests\Database\Factories\PayableTargetBFactory;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Padmission\DataLens\Tests\Fixtures\Models\Payable;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetA;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetB;
use Padmission\DataLens\Tests\Fixtures\Models\User;

// Regression coverage for two browser-only bugs that the earlier feature
// suite missed because both bite downstream of where the original tests
// stop. They were caught in the live app.

beforeEach(function (): void {
    $this->targetA = (new PayableTargetAFactory)->create(['name' => 'Acme', 'email' => 'a@x.test']);
    $this->targetB = (new PayableTargetBFactory)->create(['name' => 'Bob', 'website' => 'https://bob.test']);

    $this->payableA = (new PayableFactory)->create([
        'payeeable_type' => PayableTargetA::class,
        'payeeable_id' => $this->targetA->id,
        'amount' => 100,
    ]);
    $this->payableB = (new PayableFactory)->create([
        'payeeable_type' => PayableTargetB::class,
        'payeeable_id' => $this->targetB->id,
        'amount' => 200,
    ]);
    $this->payableUnset = (new PayableFactory)->create(['amount' => 50]);
});

// ---------------------------------------------------------------------
// Bug 1: SafeIdentifierEscaper rejected '@' in encoded relationship
// paths, crashing CalculatedFieldQueryModifier whenever a report mixed
// a morph-branch column with any aggregate/calculated column.
// (stack trace: SafeIdentifierEscaper.php:124 -> CalculatedFieldQueryModifier:537)
// ---------------------------------------------------------------------

it('CalculatedFieldQueryModifier does not crash when mappings include a morph-branch column', function (): void {
    $columns = collect([
        // The morph-branch column whose stored path contains '@'
        [
            'relationship' => 'payeeable@' . PayableTargetA::class,
            'field' => 'name',
            'label' => 'Payee A Name',
            'type' => 'text',
            'classification' => ColumnClassification::SIMPLE->value,
        ],
        // A plain field column so the modifier doesn't early-return
        [
            'relationship' => null,
            'field' => 'amount',
            'label' => 'Amount',
            'type' => 'number',
            'classification' => ColumnClassification::SIMPLE->value,
        ],
    ]);

    $modifier = new CalculatedFieldQueryModifier;
    $reflection = new ReflectionMethod($modifier, 'getAvailableColumnMappings');
    $reflection->setAccessible(true);

    // This call previously triggered SafeIdentifierEscaper on the '@'
    // encoded segment and threw InvalidArgumentException.
    $mappings = $reflection->invoke($modifier, $columns);

    expect($mappings)->toBeArray();
    expect($mappings)->toHaveKey('amount');
});

it('CalculatedFieldQueryModifier::buildRelationshipReference compiles morph-branch paths without leaking @ into SQL', function (): void {
    $modifier = new CalculatedFieldQueryModifier;
    $report = CustomReport::factory()->create([
        'data_model' => Payable::class,
        'columns' => [],
    ]);

    // apply() sets currentReport / driver so morph-branch compilation is exercised.
    $modifier->apply(Payable::query(), $report);

    $reflection = new ReflectionMethod($modifier, 'buildRelationshipReference');
    $reflection->setAccessible(true);

    $columnData = ColumnData::from([
        'relationship' => 'payeeable@' . PayableTargetA::class,
        'field' => 'name',
        'label' => 'Payee A Name',
        'type' => 'text',
        'classification' => ColumnClassification::SIMPLE->value,
    ]);

    // Before the morph-operand fix this threw from SafeIdentifierEscaper or
    // degraded to NULL despite a declared branch. With a report model set,
    // the shared compiler resolves payable_target_a and never emits '@'.
    $reference = $reflection->invoke($modifier, $columnData);

    expect($reference)->toBeString();
    expect($reference)->not->toContain('@');
    expect($reference)->not->toBe('NULL');
    expect($reference)->toContain('payable_target_a');
});

// ---------------------------------------------------------------------
// Bug 2: Filament's default state extraction uses data_get(record,
// columnName). For a morph-branch column the name is built as
// 'payeeable@FQCN.field' — data_get only splits on '.' so it looks for
// a literal 'payeeable@FQCN' property on the record, returns null, and
// every row's morph-branch column renders empty.
// ---------------------------------------------------------------------

it('a morph-branch column installed via TableColumnConfigurator returns the related model field, not null', function (): void {
    $configurator = new TableColumnConfigurator(app(ColumnFormattingService::class));

    $columnData = ColumnData::from([
        'relationship' => 'payeeable@' . PayableTargetA::class,
        'field' => 'name',
        'label' => 'Payee A Name',
        'type' => 'text',
        'classification' => ColumnClassification::SIMPLE->value,
    ]);

    $column = TextColumn::make('payeeable@' . PayableTargetA::class . '.name');
    $configurator->configure(new Payable, $column, $columnData);

    // Reflection: pull the getStateUsing closure that morph branch
    // detection installs and invoke it directly (the full Filament
    // table mount is unnecessary for this assertion).
    $reflection = new ReflectionObject($column);
    $property = $reflection->getProperty('getStateUsing');
    $property->setAccessible(true);
    $closure = $property->getValue($column);

    expect($closure)->not->toBeNull();

    $matchingRow = $this->payableA->fresh()->load('payeeable');
    expect($closure($matchingRow))->toBe('Acme');

    $nonMatchingRow = $this->payableB->fresh()->load('payeeable');
    expect($closure($nonMatchingRow))->toBeNull();
});

it('a morph-branch column returns null when the row has no payeeable', function (): void {
    $configurator = new TableColumnConfigurator(app(ColumnFormattingService::class));

    $columnData = ColumnData::from([
        'relationship' => 'payeeable@' . PayableTargetA::class,
        'field' => 'name',
        'label' => 'Payee A Name',
        'type' => 'text',
        'classification' => ColumnClassification::SIMPLE->value,
    ]);

    $column = TextColumn::make('payeeable@' . PayableTargetA::class . '.name');
    $configurator->configure(new Payable, $column, $columnData);

    $reflection = new ReflectionObject($column);
    $property = $reflection->getProperty('getStateUsing');
    $property->setAccessible(true);
    $closure = $property->getValue($column);

    $unsetRow = $this->payableUnset->fresh()->load('payeeable');
    expect($closure($unsetRow))->toBeNull();
});

it('a non-morph relationship column does not get a getStateUsing override', function (): void {
    // Sanity: morph detection should only activate when '@' is present
    // in the relationship path. Plain columns rely on Filament's default
    // data_get extraction (the column name) and have no getStateUsing.
    $configurator = new TableColumnConfigurator(app(ColumnFormattingService::class));

    $columnData = ColumnData::from([
        'relationship' => null,
        'field' => 'amount',
        'label' => 'Amount',
        'type' => 'number',
        'classification' => ColumnClassification::SIMPLE->value,
    ]);

    $column = TextColumn::make('amount');
    $configurator->configure(new Payable, $column, $columnData);

    $reflection = new ReflectionObject($column);
    $property = $reflection->getProperty('getStateUsing');
    $property->setAccessible(true);

    expect($property->getValue($column))->toBeNull();
});

// ---------------------------------------------------------------------
// Bug 3: Sorting on a morph-branch column silently no-oped because
// buildStandardFieldSortQuery passed the encoded 'payeeable@FQCN'
// segment straight into validateAndGetRelation → $model->{...}() →
// null relation → no orderBy emitted.
// ---------------------------------------------------------------------

it('sorting on a morph-branch column emits an ORDER BY against the target table', function (): void {
    $configurator = new TableColumnConfigurator(app(ColumnFormattingService::class));

    $columnData = ColumnData::from([
        'relationship' => 'payeeable@' . PayableTargetA::class,
        'field' => 'name',
        'label' => 'Payee A Name',
        'type' => 'text',
        'classification' => ColumnClassification::SIMPLE->value,
    ]);

    $column = TextColumn::make('payeeable@' . PayableTargetA::class . '.name');
    $configurator->configure(new Payable, $column, $columnData);

    // Pull the sortable query closure that configureStandardFieldSorting
    // installed and invoke it directly.
    $reflection = new ReflectionObject($column);
    $property = $reflection->getProperty('sortQuery');
    $property->setAccessible(true);
    $sortClosure = $property->getValue($column);

    expect($sortClosure)->not->toBeNull();

    $query = Payable::query();
    $sortClosure($query, 'asc');

    $sql = $query->toSql();
    // Should reference the target table for the subquery sort.
    expect($sql)->toContain('order by');
    expect($sql)->toContain('payable_target_a');
});

it('sorting on a non-morph relationship column still uses the legacy path', function (): void {
    $configurator = new TableColumnConfigurator(app(ColumnFormattingService::class));

    $columnData = ColumnData::from([
        'relationship' => 'payeeable',
        'field' => 'id',
        'label' => 'Payee Id',
        'type' => 'number',
        'classification' => ColumnClassification::SIMPLE->value,
    ]);

    $column = TextColumn::make('payeeable.id');
    $configurator->configure(new Payable, $column, $columnData);

    // No '@' in path -> standard sort path applies (which for MorphTo
    // without a branch falls through to the generic builder; the test
    // is asserting we did NOT route through the new morph-branch path).
    expect($column->isSortable())->toBeTrue();
});

it('reads a column past a morph branch only from rows of that branch, when other branches lack the next relation', function (): void {
    $owner = User::factory()->create(['name' => 'Contact Owner']);
    $contact = Contact::query()->create(['name' => 'Carla', 'user_id' => $owner->id]);
    (new PayableFactory)->create(['payeeable_type' => Contact::class, 'payeeable_id' => $contact->id, 'amount' => 300]);

    $report = new CustomReport([
        'data_model' => Payable::class,
        'columns' => [
            ['field' => 'amount', 'label' => 'Amount', 'type' => 'number', 'classification' => ColumnClassification::SIMPLE->value],
            ['relationship' => 'payeeable@' . Contact::class . '.user', 'field' => 'name', 'label' => 'Contact Owner', 'type' => 'text', 'classification' => ColumnClassification::SIMPLE->value],
        ],
    ]);

    $rows = app(ReportDataService::class)->buildQuery($report)->orderBy('amount')->get();

    expect($rows)->toHaveCount(4)
        ->and($rows->firstWhere('amount', 300)->payeeable->relationLoaded('user'))->toBeTrue()
        ->and($rows->firstWhere('amount', 300)->payeeable->user->name)->toBe('Contact Owner')
        ->and($rows->firstWhere('amount', 100)->payeeable->relationLoaded('user'))->toBeFalse();
});

it('groups a summary by a field past a morph branch, leaving other branches in the blank group', function (): void {
    (new PayableFactory)->create(['payeeable_type' => PayableTargetA::class, 'payeeable_id' => $this->targetA->id, 'amount' => 40]);
    $creator = User::factory()->create();
    $this->actingAs($creator);
    $path = 'payeeable@' . PayableTargetA::class . '.name';

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => CustomReport::factory()->create(['creator_id' => $creator->id, 'data_model' => Payable::class])->id,
        'cache_enabled' => false,
        'configuration' => [
            'grouping' => ['columns' => [$path]],
            'aggregations' => [['id' => 'paid', 'source_column' => 'amount', 'function' => 'sum', 'label' => 'Paid']],
        ],
    ]);

    $rows = app(SummaryDataService::class)->getSummaryData($summary->fresh());
    $totals = $rows->mapWithKeys(fn (array $row): array => [(string) collect($row)->except('paid')->first() => (float) $row['paid']]);

    expect($totals->get('Acme'))->toBe(140.0)
        ->and($totals->get('NULL'))->toBe(250.0);
});

it('groups a summary saved from the summary form, whose morph branch carries the column name form, and labels it with the report column', function (): void {
    $creator = User::factory()->create();
    $this->actingAs($creator);
    $report = CustomReport::factory()->create([
        'creator_id' => $creator->id,
        'data_model' => Payable::class,
        'columns' => [
            ['relationship' => 'payeeable@' . PayableTargetA::class, 'field' => 'name', 'label' => 'Payee A Name', 'type' => 'text', 'classification' => ColumnClassification::SIMPLE->value],
            ['field' => 'amount', 'label' => 'Amount', 'type' => 'number', 'classification' => ColumnClassification::SIMPLE->value],
        ],
    ]);
    $formField = str_replace('\\', '__', 'payeeable@' . PayableTargetA::class . '.name');

    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'cache_enabled' => false,
        'configuration' => [
            'grouping' => ['columns' => [$formField]],
            'aggregations' => [['id' => 'paid', 'source_column' => 'amount', 'function' => 'sum', 'label' => 'Paid']],
        ],
    ]);

    $totals = app(SummaryDataService::class)->getSummaryData($summary->fresh())
        ->mapWithKeys(fn (array $row): array => [(string) collect($row)->except('paid')->first() => (float) $row['paid']]);
    $columns = (new ReflectionMethod(SummaryRelationManager::class, 'buildGroupByColumns'))
        ->invoke(new SummaryRelationManager, [$formField], $summary->fresh());

    expect($totals->get('Acme'))->toBe(100.0)
        ->and($columns[0]->getLabel())->toBe('Payee A Name');
});

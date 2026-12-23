<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Livewire\Livewire;
use Padmission\DataLens\Builder\InvalidReportDefinition;
use Padmission\DataLens\Builder\ReportInspector;
use Padmission\DataLens\Columns\Table\Aggregate\AggregateColumn;
use Padmission\DataLens\Columns\Table\TableColumnBuilder;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Data\Filters\AggregateFilterExpression;
use Padmission\DataLens\Data\Filters\AggregateFilterExpressionContent;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\CalculatedFieldOperation;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Exports\CustomReportExport;
use Padmission\DataLens\Exports\MinimalTableProvider;
use Padmission\DataLens\Filters\Table\Strategies\AggregateFilterStrategy;
use Padmission\DataLens\Jobs\DataLensExportResultsJob;
use Padmission\DataLens\Jobs\NotifyExportFailedJob;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Models\DataLensExport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\ResultsRelationManager;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\ResultsRelationManagerWithFilters;
use Padmission\DataLens\Services\AggregateQueryModifier;
use Padmission\DataLens\Services\ExportRangePartitioner;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Services\SummaryDataService;
use Padmission\DataLens\Support\AggregateColumnNaming;
use Padmission\DataLens\Tests\Fixtures\Models\Country;
use Padmission\DataLens\Tests\Fixtures\Models\CountryWithReportingUsers;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\Payable;
use Padmission\DataLens\Tests\Fixtures\Models\PayableTargetA;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\PostWithReportingAuthor;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\Fixtures\Models\UserWithReports;
use Padmission\DataLens\Widgets\CustomDashboards\DataLensReportTableWidget;

require_once __DIR__ . '/../Support/custom-dashboards-plugin-stubs.php';

uses(RefreshDatabase::class);

function countFilter(string $field, string $operator, mixed $value = null): array
{
    $data = [
        'field' => $field,
        'operator' => $operator,
    ];

    if ($value !== null) {
        $data['value'] = $value;
    }

    return [
        [
            'type' => 'filter_group',
            'data' => [
                'logic_operator' => 'and',
                'expressions' => [
                    [
                        'type' => 'field_expression',
                        'data' => $data,
                    ],
                ],
            ],
        ],
    ];
}

function makeCountColumn(string $label, ?array $filters = null): array
{
    return [
        'field' => 'id',
        'label' => $label,
        'type' => ColumnType::NUMBER->value,
        'aggregate_function' => AggregateFunction::COUNT->value,
        'relationship' => 'orders',
        'classification' => ColumnClassification::AGGREGATE->value,
        'settings' => [
            'aggregate_filters' => $filters,
        ],
    ];
}

it('returns distinct values for multiple count aggregates on the same relationship', function () {
    $user = User::factory()->create();

    Order::factory()->count(4)->create(['user_id' => $user->id, 'status' => 'paid', 'shipped_at' => null]);
    Order::factory()->count(2)->create(['user_id' => $user->id, 'status' => 'pending', 'shipped_at' => null]);
    Order::factory()->count(1)->create(['user_id' => $user->id, 'status' => 'paid', 'shipped_at' => now()]);

    $columns = [
        makeCountColumn('Unshipped Orders', countFilter('shipped_at', 'is_null')),
        makeCountColumn('Paid Orders', countFilter('status', 'in', ['paid'])),
        makeCountColumn('Pending Orders', countFilter('status', 'in', ['pending'])),
    ];

    $report = new CustomReport([
        'data_model' => User::class,
        'columns' => $columns,
    ]);

    $columnDatas = collect($report->columns)
        ->map(fn (mixed $column): ColumnData => $column instanceof ColumnData ? $column : ColumnData::from($column));
    $aliases = $columnDatas
        ->map(fn (ColumnData $column): string => AggregateColumnNaming::alias($column, $columnDatas))
        ->all();

    expect(array_values(array_unique($aliases)))->toHaveCount(3);

    $results = (new AggregateQueryModifier)->apply(User::query()->whereKey($user->id), $report)->get();
    $record = $results->first();

    expect((int) $record->{$aliases[0]})->toBe(6)
        ->and((int) $record->{$aliases[1]})->toBe(5)
        ->and((int) $record->{$aliases[2]})->toBe(2);

    $productionRecord = app(ReportDataService::class)
        ->buildQuery($report)
        ->whereKey($user->id)
        ->first();

    expect((int) $productionRecord->{$aliases[0]})->toBe(6)
        ->and((int) $productionRecord->{$aliases[1]})->toBe(5)
        ->and((int) $productionRecord->{$aliases[2]})->toBe(2);

    $aggregateColumn = app(AggregateColumn::class);
    $columnDatas->values()->each(function (ColumnData $columnData, int $index) use ($aggregateColumn, $columnDatas, $user, $aliases): void {
        $column = $aggregateColumn->make($user, $columnData, $columnDatas);

        expect($column->getName())->toBe($aliases[$index]);
    });

    $apiRows = app(ReportDataService::class)->getAllData($report);

    expect($apiRows->contains(function (array $row) use ($aliases): bool {
        return (int) ($row[$aliases[0]] ?? -1) === 6
            && (int) ($row[$aliases[1]] ?? -1) === 5
            && (int) ($row[$aliases[2]] ?? -1) === 2;
    }))->toBeTrue();
});

it('leaves a single unfiltered count alias as relationship_count', function () {
    $user = User::factory()->create();
    Order::factory()->count(3)->create(['user_id' => $user->id]);

    $report = new CustomReport([
        'data_model' => User::class,
        'columns' => [
            makeCountColumn('Orders'),
        ],
    ]);

    $record = (new AggregateQueryModifier)->apply(User::query()->whereKey($user->id), $report)->first();

    expect((int) $record->orders_count)->toBe(3);
});

it('applies filtered aggregate values when a calculated field references them', function () {
    $user = User::factory()->create();

    Order::factory()->count(4)->create(['user_id' => $user->id, 'status' => 'paid', 'shipped_at' => null]);
    Order::factory()->count(2)->create(['user_id' => $user->id, 'status' => 'pending', 'shipped_at' => null]);
    Order::factory()->count(1)->create(['user_id' => $user->id, 'status' => 'paid', 'shipped_at' => now()]);

    $paidColumn = makeCountColumn('Paid Orders', countFilter('status', 'in', ['paid']));
    $paidAlias = AggregateColumnNaming::aliasFromArray($paidColumn, [$paidColumn]);

    $report = new CustomReport([
        'data_model' => User::class,
        'columns' => [
            $paidColumn,
            [
                'field' => 'paid_times_ten',
                'label' => 'Paid × 10',
                'type' => ColumnType::NUMBER->value,
                'classification' => ColumnClassification::CALCULATED->value,
                'calculated_expression' => [
                    'leftOperand' => $paidAlias,
                    'operation' => CalculatedFieldOperation::MULTIPLY->value,
                    'rightOperand' => '10',
                    'leftOperandType' => 'column',
                    'rightOperandType' => 'constant',
                ],
            ],
        ],
    ]);

    $query = app(ReportDataService::class)->buildQuery($report)->whereKey($user->id);
    $record = $query->first();

    expect((int) $record->{$paidAlias})->toBe(5)
        ->and((float) $record->calculated_paid_times_ten)->toBe(50.0)
        ->and(strtolower($query->toSql()))->toContain('status');
});

it('resolves a legacy filtered aggregate operand without losing bindings', function () {
    $user = User::factory()->create();

    Order::factory()->count(4)->create(['user_id' => $user->id, 'status' => 'paid', 'shipped_at' => null]);
    Order::factory()->count(2)->create(['user_id' => $user->id, 'status' => 'pending', 'shipped_at' => null]);
    Order::factory()->count(1)->create(['user_id' => $user->id, 'status' => 'paid', 'shipped_at' => now()]);

    $paidColumn = makeCountColumn('Paid Orders', countFilter('status', 'in', ['paid']));

    $report = new CustomReport([
        'data_model' => User::class,
        'columns' => [
            $paidColumn,
            [
                'field' => 'paid_times_ten',
                'label' => 'Paid × 10',
                'type' => ColumnType::NUMBER->value,
                'classification' => ColumnClassification::CALCULATED->value,
                'calculated_expression' => [
                    'leftOperand' => 'orders_count_id',
                    'operation' => CalculatedFieldOperation::MULTIPLY->value,
                    'rightOperand' => '10',
                    'leftOperandType' => 'column',
                    'rightOperandType' => 'constant',
                ],
            ],
        ],
    ]);

    $record = app(ReportDataService::class)->buildQuery($report)->whereKey($user->id)->first();

    expect((float) $record->calculated_paid_times_ten)->toBe(50.0);
});

it('counts HasManyThrough rows when a calculated column is also present', function () {
    $country = Country::create(['name' => 'Abode', 'code' => 'AB']);
    $resident = User::factory()->create(['country_id' => $country->id]);
    Post::create(['title' => 'One', 'content' => 'a', 'user_id' => $resident->id]);
    Post::create(['title' => 'Two', 'content' => 'b', 'user_id' => $resident->id]);

    $countColumn = [
        'field' => 'id',
        'label' => 'Posts',
        'type' => ColumnType::NUMBER->value,
        'aggregate_function' => AggregateFunction::COUNT->value,
        'relationship' => 'posts',
        'classification' => ColumnClassification::AGGREGATE->value,
    ];
    $alias = AggregateColumnNaming::aliasFromArray($countColumn, [$countColumn]);

    $report = new CustomReport([
        'data_model' => Country::class,
        'columns' => [
            $countColumn,
            [
                'field' => 'posts_times_ten',
                'label' => 'Posts × 10',
                'type' => ColumnType::NUMBER->value,
                'classification' => ColumnClassification::CALCULATED->value,
                'calculated_expression' => [
                    'leftOperand' => $alias,
                    'operation' => CalculatedFieldOperation::MULTIPLY->value,
                    'rightOperand' => '10',
                    'leftOperandType' => 'column',
                    'rightOperandType' => 'constant',
                ],
            ],
        ],
    ]);

    $record = app(ReportDataService::class)->buildQuery($report)->whereKey($country->id)->first();

    expect((int) $record->{$alias})->toBe(2)
        ->and((float) $record->calculated_posts_times_ten)->toBe(20.0);
});

it('excludes soft-deleted related rows from calculated aggregate operands', function () {
    $user = User::factory()->create();
    Post::create(['title' => 'Live A', 'content' => 'a', 'user_id' => $user->id]);
    Post::create(['title' => 'Live B', 'content' => 'b', 'user_id' => $user->id]);
    Post::create(['title' => 'Gone', 'content' => 'c', 'user_id' => $user->id])->delete();

    $countColumn = [
        'field' => 'id',
        'label' => 'Posts',
        'type' => ColumnType::NUMBER->value,
        'aggregate_function' => AggregateFunction::COUNT->value,
        'relationship' => 'posts',
        'classification' => ColumnClassification::AGGREGATE->value,
    ];
    $alias = AggregateColumnNaming::aliasFromArray($countColumn, [$countColumn]);

    $report = new CustomReport([
        'data_model' => User::class,
        'columns' => [
            $countColumn,
            [
                'field' => 'posts_times_ten',
                'label' => 'Posts × 10',
                'type' => ColumnType::NUMBER->value,
                'classification' => ColumnClassification::CALCULATED->value,
                'calculated_expression' => [
                    'leftOperand' => $alias,
                    'operation' => CalculatedFieldOperation::MULTIPLY->value,
                    'rightOperand' => '10',
                    'leftOperandType' => 'column',
                    'rightOperandType' => 'constant',
                ],
            ],
        ],
    ]);

    $record = app(ReportDataService::class)->buildQuery($report)->whereKey($user->id)->first();

    expect((int) $record->{$alias})->toBe(2)
        ->and((float) $record->calculated_posts_times_ten)->toBe(20.0);
});

function aggregateReportOn(string $model, string $function, string $relationship, string $field): CustomReport
{
    return CustomReport::factory()->createSimple([
        'name' => 'Aggregate report',
        'creator_id' => auth()->id() ?? User::factory()->create()->id,
        'data_model' => $model,
        'columns' => [[
            'field' => $field,
            'label' => 'Aggregate',
            'type' => ColumnType::TEXT->value,
            'aggregate_function' => $function,
            'relationship' => $relationship,
            'classification' => ColumnClassification::AGGREGATE->value,
        ]],
    ]);
}

function privateReportOf(UserWithReports $user): CustomReport
{
    $report = CustomReport::factory()->createSimple([
        'name' => 'Private payroll',
        'creator_id' => $user->id,
        'data_model' => Post::class,
    ]);

    $user->reports()->attach($report->id);

    return $report;
}

it('renders no value for an aggregate column that reaches a Data Lens model', function (): void {
    $user = UserWithReports::query()->findOrFail(User::factory()->create()->id);
    privateReportOf($user);
    $report = aggregateReportOn(UserWithReports::class, 'concatenate', 'reports', 'name');

    $rows = json_encode(app(ReportDataService::class)->getAllData($report)->all());

    expect($rows)->not->toContain('Private payroll');
});

it('renders no value when an aggregate column is built straight from a Data Lens relationship', function (): void {
    $user = UserWithReports::query()->findOrFail(User::factory()->create()->id);
    privateReportOf($user);
    $columnData = ColumnData::from([
        'field' => 'name',
        'label' => 'Aggregate',
        'type' => ColumnType::TEXT->value,
        'aggregate_function' => AggregateFunction::CONCATENATE->value,
        'relationship' => 'reports',
        'classification' => ColumnClassification::AGGREGATE->value,
    ]);

    $table = (new MinimalTableProvider)->getTable();
    $table->columns([app(AggregateColumn::class)->make($user, $columnData)]);
    $column = array_values($table->getColumns())[0];
    $column->record($user);

    expect(json_encode($column->getState()))->not->toContain('Private payroll');
});

it('still concatenates an ordinary relationship', function (): void {
    $user = User::factory()->create();
    Post::factory()->create(['user_id' => $user->id, 'title' => 'Alpha harbour']);
    $report = aggregateReportOn(User::class, 'concatenate', 'posts', 'title');

    $rows = json_encode(app(ReportDataService::class)->getAllData($report)->all());

    expect($rows)->toContain('Alpha harbour');
});

it('renders no value for a plain column that reaches a Data Lens model', function (): void {
    $user = UserWithReports::query()->findOrFail(User::factory()->create()->id);
    privateReportOf($user);
    $report = CustomReport::factory()->createSimple([
        'name' => 'Plain report',
        'creator_id' => $user->id,
        'data_model' => UserWithReports::class,
        'columns' => [[
            'field' => 'name',
            'label' => 'Report',
            'type' => ColumnType::TEXT->value,
            'relationship' => 'reports',
            'classification' => ColumnClassification::SIMPLE->value,
        ]],
    ]);

    expect(json_encode(app(ReportDataService::class)->getAllData($report)->all()))->not->toContain('Private payroll');
});

it('selects no aggregate over a Data Lens model', function (): void {
    $user = UserWithReports::query()->findOrFail(User::factory()->create()->id);
    privateReportOf($user);
    $report = aggregateReportOn(UserWithReports::class, 'count', 'reports', 'id');

    $record = app(ReportDataService::class)->buildQuery($report)->whereKey($user->id)->first();

    expect(collect(array_keys($record->getAttributes()))->filter(fn (string $key): bool => str_contains($key, 'reports')))->toBeEmpty();
});

function reportWithDroppedColumnFirst(): CustomReport
{
    $user = UserWithReports::query()->findOrFail(User::factory()->create(['name' => 'Ada Lovelace'])->id);
    privateReportOf($user);
    Post::factory()->create(['user_id' => $user->id]);

    return CustomReport::factory()->createSimple([
        'name' => 'Mixed report',
        'creator_id' => $user->id,
        'data_model' => UserWithReports::class,
        'columns' => [
            ['field' => 'name', 'label' => 'Report name', 'type' => ColumnType::TEXT->value, 'relationship' => 'reports', 'classification' => ColumnClassification::SIMPLE->value],
            ['field' => 'name', 'label' => 'User name', 'type' => ColumnType::TEXT->value, 'classification' => ColumnClassification::SIMPLE->value],
            ['field' => 'id', 'label' => 'Post count', 'type' => ColumnType::TEXT->value, 'aggregate_function' => 'count', 'relationship' => 'posts', 'classification' => ColumnClassification::AGGREGATE->value],
            ['field' => 'id', 'label' => 'Report count', 'type' => ColumnType::TEXT->value, 'aggregate_function' => 'count', 'relationship' => 'reports', 'classification' => ColumnClassification::AGGREGATE->value],
        ],
    ]);
}

it('names the virtual columns of the results filter after the columns that were kept', function (): void {
    $report = reportWithDroppedColumnFirst();
    $manager = new ResultsRelationManagerWithFilters;
    $manager->ownerRecord = $report;

    $names = (new ReflectionMethod($manager, 'getVirtualColumnNames'))->invoke($manager);

    expect($names)->toHaveCount(1)
        ->and($names[0])->toContain('posts');
});

it('labels sample values with the columns that produced them', function (): void {
    $description = app(ReportInspector::class)->describe(reportWithDroppedColumnFirst());

    expect($description->sampleRows)->not->toBeEmpty();

    $rows = collect($description->sampleRows)->keyBy('name');

    expect($rows->first())->toHaveKeys(['name', 'posts_count'])
        ->and((int) $rows['Ada Lovelace']['posts_count'])->toBe(1);
});

it('exports headings that match the exported values', function (): void {
    $report = reportWithDroppedColumnFirst();
    $export = new CustomReportExport($report, 'csv');
    $record = $export->query()->where('name', 'Ada Lovelace')->first();

    expect($export->headings())->toBe(['User name', 'Post count'])
        ->and($export->map($record)[0])->toBe('Ada Lovelace')
        ->and((int) $export->map($record)[1])->toBe(1);
});

it('drops a dotted field that reaches a Data Lens model without a stored relationship', function (): void {
    $user = UserWithReports::query()->findOrFail(User::factory()->create()->id);
    privateReportOf($user);
    $report = CustomReport::factory()->createSimple([
        'name' => 'Dotted report',
        'creator_id' => $user->id,
        'data_model' => UserWithReports::class,
        'columns' => [
            ['field' => 'reports.name', 'label' => 'Report', 'type' => ColumnType::TEXT->value, 'classification' => ColumnClassification::SIMPLE->value],
            ['field' => 'posts.title', 'label' => 'Post', 'type' => ColumnType::TEXT->value, 'classification' => ColumnClassification::SIMPLE->value],
        ],
    ]);

    expect(array_map(fn ($column): string => $column->getName(), TableColumnBuilder::all($report)))->toBe(['posts.title']);
});

function relationshipFilterReport(string $relationship, string $condition = 'has'): CustomReport
{
    $creator = User::factory()->create();

    return CustomReport::factory()->createSimple([
        'name' => 'Filtered report',
        'creator_id' => $creator->id,
        'data_model' => UserWithReports::class,
        'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value, 'classification' => ColumnClassification::SIMPLE->value]],
        'filters' => [[
            'type' => 'filter_group',
            'data' => ['logic_operator' => 'and', 'expressions' => [[
                'type' => 'relationship_expression',
                'data' => [
                    'relationship' => $relationship,
                    'condition_type' => $condition,
                    'fields' => [],
                ],
            ]]],
        ]],
    ]);
}

it('matches nothing when a relationship filter reaches a Data Lens model', function (string $condition): void {
    $user = UserWithReports::query()->findOrFail(User::factory()->create()->id);
    privateReportOf($user);

    expect(app(ReportDataService::class)->buildQuery(relationshipFilterReport('reports', $condition))->count())->toBe(0);
})->with(['has', 'doesnt_have']);

it('still applies a relationship filter on an ordinary relationship', function (): void {
    $withPost = User::factory()->create();
    Post::factory()->create(['user_id' => $withPost->id]);
    User::factory()->create();

    $ids = app(ReportDataService::class)->buildQuery(relationshipFilterReport('posts'))->pluck('id')->all();

    expect($ids)->toBe([$withPost->id]);
});

it('matches nothing when an aggregate filter reaches a Data Lens model', function (): void {
    $user = UserWithReports::query()->findOrFail(User::factory()->create()->id);
    privateReportOf($user);
    $filter = new AggregateFilterExpression('aggregate_expression', new AggregateFilterExpressionContent(
        relationship: 'reports',
        field: 'id',
        operator: '>=',
        value: 0,
        aggregateFunction: 'COUNT',
        settings: [],
    ));

    $query = (new AggregateFilterStrategy)->apply(UserWithReports::query(), $filter, UserWithReports::class);

    expect($query->count())->toBe(0);
});

it('refuses to run a report whose data model is a Data Lens model', function (): void {
    $creator = User::factory()->create();
    CustomReport::factory()->createSimple(['name' => 'Private draft', 'creator_id' => $creator->id, 'data_model' => User::class, 'is_draft' => true]);
    $report = CustomReport::factory()->createSimple([
        'name' => 'Report of reports',
        'creator_id' => $creator->id,
        'data_model' => CustomReport::class,
        'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value, 'classification' => ColumnClassification::SIMPLE->value]],
    ]);

    expect(fn () => app(ReportDataService::class)->buildQuery($report))->toThrow(InvalidReportDefinition::class);
});

it('shows an empty results table and a notice for a report on a Data Lens model', function (): void {
    $creator = User::factory()->create();
    $this->actingAs($creator);
    $report = CustomReport::factory()->createSimple([
        'name' => 'Report of reports',
        'creator_id' => $creator->id,
        'data_model' => CustomReport::class,
        'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value, 'classification' => ColumnClassification::SIMPLE->value]],
    ]);

    Livewire::test(ResultsRelationManager::class, ['ownerRecord' => $report, 'pageClass' => ViewCustomReport::class])
        ->assertSuccessful()
        ->assertCountTableRecords(0)
        ->assertNotified();
});

it('drops a column whose relationship and dotted field together reach a Data Lens model', function (): void {
    $author = UserWithReports::query()->findOrFail(User::factory()->create()->id);
    $report = privateReportOf($author);
    Post::factory()->create(['user_id' => $author->id]);
    $dataReport = CustomReport::factory()->createSimple([
        'name' => 'Combined path report',
        'creator_id' => $author->id,
        'data_model' => PostWithReportingAuthor::class,
        'columns' => [
            ['field' => 'reports.name', 'label' => 'Report', 'type' => ColumnType::TEXT->value, 'relationship' => 'author', 'classification' => ColumnClassification::SIMPLE->value],
            ['field' => 'name', 'label' => 'Author', 'type' => ColumnType::TEXT->value, 'relationship' => 'author', 'classification' => ColumnClassification::SIMPLE->value],
        ],
    ]);

    expect(TableColumnBuilder::keptColumnData($dataReport)->pluck('field')->all())->toBe(['name'])
        ->and(json_encode(app(ReportDataService::class)->getSampleValues($dataReport, 5)))->not->toContain($report->name);
});

function summaryOverReports(string $path, string $role): CustomReportSummary
{
    $user = UserWithReports::query()->findOrFail(User::factory()->create()->id);
    privateReportOf($user);
    $report = CustomReport::factory()->createSimple([
        'name' => 'Users report',
        'creator_id' => $user->id,
        'data_model' => UserWithReports::class,
        'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value, 'classification' => ColumnClassification::SIMPLE->value]],
    ]);

    return CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'name' => 'Leaky summary',
        'cache_enabled' => false,
        'configuration' => [
            'grouping' => ['columns' => $role === 'grouping' ? [['field_name' => $path]] : []],
            'aggregations' => [['id' => 'leak', 'source_column' => $role === 'aggregation' ? $path : 'id', 'function' => 'max', 'label' => 'Leak']],
        ],
    ]);
}

it('renders no value for a summary path that reaches a Data Lens model', function (string $path, string $role): void {
    $rows = json_encode(app(SummaryDataService::class)->getSummaryData(summaryOverReports($path, $role))->all());

    expect($rows)->not->toContain('Private payroll');
})->with([
    'grouping by index' => ['reports.0.name', 'grouping'],
    'grouping by wildcard' => ['reports.*.name', 'grouping'],
    'grouping by relationship' => ['reports.name', 'grouping'],
    'aggregating by index' => ['reports.0.name', 'aggregation'],
]);

class ReportWalkCountingUser extends UserWithReports
{
    public static int $walks = 0;

    public function reports(): BelongsToMany
    {
        self::$walks++;

        return parent::reports();
    }
}

it('walks a dotted summary path once however many records it reads', function (): void {
    ReportWalkCountingUser::$walks = 0;
    $service = app(SummaryDataService::class);
    $extract = new ReflectionMethod($service, 'extractFieldValue');
    $records = collect(range(1, 5))->map(fn (): ReportWalkCountingUser => new ReportWalkCountingUser(['name' => 'Someone']));

    $firstValue = $extract->invoke($service, $records->first(), 'reports.name');
    $walksForFirstRecord = ReportWalkCountingUser::$walks;
    $otherValues = $records->skip(1)->map(fn (ReportWalkCountingUser $record): mixed => $extract->invoke($service, $record, 'reports.name'));

    expect([$firstValue, ...$otherValues->filter()->all()])->toBe([null])
        ->and($walksForFirstRecord)->toBeGreaterThan(0)
        ->and(ReportWalkCountingUser::$walks)->toBe($walksForFirstRecord)
        ->and($extract->invoke($service, $records->first(), 'name'))->toBe('Someone');
});

it('checks a polymorphic summary path on every row instead of reusing the first row\'s answer', function (array $order): void {
    $service = app(SummaryDataService::class);
    $extract = new ReflectionMethod($service, 'extractFieldValue');
    $payees = [
        'ordinary' => (new Payable(['payeeable_type' => PayableTargetA::class]))->setRelation('payeeable', new PayableTargetA(['name' => 'Ordinary payee'])),
        'report' => (new Payable(['payeeable_type' => CustomReport::class]))->setRelation('payeeable', new CustomReport(['name' => 'Private payroll'])),
    ];

    $values = collect($order)->mapWithKeys(fn (string $key): array => [$key => $extract->invoke($service, $payees[$key], 'payeeable.name')]);

    expect($values['ordinary'])->toBe('Ordinary payee')
        ->and($values['report'])->toBeNull();
})->with([
    'ordinary payee first' => [['ordinary', 'report']],
    'report payee first' => [['report', 'ordinary']],
]);

it('checks a summary path whose morph branch carries the column name form on every row', function (array $order): void {
    $service = app(SummaryDataService::class);
    $extract = new ReflectionMethod($service, 'extractFieldValue');
    $payees = [
        'ordinary' => (new Payable(['payeeable_type' => PayableTargetA::class]))->setRelation('payeeable', new PayableTargetA(['name' => 'Ordinary payee'])),
        'report' => (new Payable(['payeeable_type' => CustomReport::class]))->setRelation('payeeable', new CustomReport(['name' => 'Private payroll'])),
    ];
    $columnNameForm = fn (string $class): string => str_replace('\\', '__', "payeeable@{$class}.name");

    $reportBranch = collect($order)->mapWithKeys(fn (string $key): array => [$key => $extract->invoke($service, $payees[$key], $columnNameForm(CustomReport::class))]);
    $ordinaryBranch = collect($order)->mapWithKeys(fn (string $key): array => [$key => $extract->invoke($service, $payees[$key], $columnNameForm(PayableTargetA::class))]);

    expect($reportBranch->filter()->all())->toBe([])
        ->and($ordinaryBranch['ordinary'])->toBe('Ordinary payee');
})->with([
    'ordinary payee first' => [['ordinary', 'report']],
    'report payee first' => [['report', 'ordinary']],
]);

it('renders no value for a column whose morph branch names a Data Lens model in the column name form', function (): void {
    $user = User::factory()->create();
    $private = CustomReport::factory()->createSimple(['name' => 'Private payroll', 'creator_id' => $user->id, 'data_model' => Post::class]);
    $ordinary = PayableTargetA::create(['name' => 'Ordinary payee']);
    Payable::create(['payeeable_type' => PayableTargetA::class, 'payeeable_id' => $ordinary->id, 'amount' => 10]);
    Payable::create(['payeeable_type' => CustomReport::class, 'payeeable_id' => $private->id, 'amount' => 20]);
    $report = CustomReport::factory()->createSimple([
        'name' => 'Payables report',
        'creator_id' => $user->id,
        'data_model' => Payable::class,
        'columns' => [[
            'field' => 'name',
            'label' => 'Payee',
            'type' => ColumnType::TEXT->value,
            'relationship' => str_replace('\\', '__', 'payeeable@' . CustomReport::class),
            'classification' => ColumnClassification::SIMPLE->value,
        ]],
    ]);

    expect(json_encode(app(ReportDataService::class)->getAllData($report)->all()))->not->toContain('Private payroll');
});

it('checks a polymorphic link past the first step of a summary path against each row\'s own records', function (): void {
    $service = app(SummaryDataService::class);
    $extract = new ReflectionMethod($service, 'extractFieldValue');
    $through = fn (Model $payee): Payable => (new Payable(['payeeable_type' => Payable::class]))->setRelation(
        'payeeable',
        (new Payable(['payeeable_type' => $payee::class]))->setRelation('payeeable', $payee),
    );

    expect($extract->invoke($service, $through(new PayableTargetA(['name' => 'Ordinary payee'])), 'payeeable.payeeable.name'))->toBe('Ordinary payee')
        ->and($extract->invoke($service, $through(new CustomReport(['name' => 'Private payroll'])), 'payeeable.payeeable.name'))->toBeNull()
        ->and($extract->invoke($service, $through(new CustomReport(['name' => 'Private payroll'])), 'payeeable.payeeable'))->toBeNull()
        ->and($extract->invoke($service, $through(new CustomReport(['name' => 'Private payroll'])), 'payeeable'))->toBeString()->toContain('payeeable_type')->not->toContain('Private payroll');
});

it('renders no value for a summary path that indexes into a relation before reaching a Data Lens model', function (string $path): void {
    $country = CountryWithReportingUsers::create(['name' => 'Reporting', 'code' => 'RP']);
    $user = UserWithReports::query()->findOrFail(User::factory()->create(['country_id' => $country->id])->id);
    privateReportOf($user);
    $report = CustomReport::factory()->createSimple([
        'name' => 'Countries report',
        'creator_id' => $user->id,
        'data_model' => CountryWithReportingUsers::class,
        'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value, 'classification' => ColumnClassification::SIMPLE->value]],
    ]);
    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'name' => 'Leaky summary',
        'cache_enabled' => false,
        'configuration' => [
            'grouping' => ['columns' => [['field_name' => $path]]],
            'aggregations' => [['id' => 'leak', 'source_column' => 'id', 'function' => 'count', 'label' => 'Leak']],
        ],
    ]);

    expect(ModelService::reachesDataLensModel(CountryWithReportingUsers::class, str($path)->beforeLast('.')->toString()))->toBeTrue()
        ->and(json_encode(app(SummaryDataService::class)->getSummaryData($summary)->all()))->not->toContain('Private payroll');
})->with([
    'first index' => ['users.0.reports.0.name'],
    'second index' => ['users.1.reports.1.name'],
    'wildcard' => ['users.*.reports.*.name'],
    'first placeholder' => ['users.{first}.reports.{first}.name'],
    'last placeholder' => ['users.{last}.reports.{last}.name'],
]);

it('renders no value for a summary grouping that ends at a Data Lens record', function (string $path): void {
    $country = CountryWithReportingUsers::create(['name' => 'Reporting', 'code' => 'RP']);
    $user = UserWithReports::query()->findOrFail(User::factory()->create(['country_id' => $country->id])->id);
    privateReportOf($user);
    $report = CustomReport::factory()->createSimple([
        'name' => 'Countries report',
        'creator_id' => $user->id,
        'data_model' => CountryWithReportingUsers::class,
        'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value, 'classification' => ColumnClassification::SIMPLE->value]],
    ]);
    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'name' => 'Leaky summary',
        'cache_enabled' => false,
        'configuration' => [
            'grouping' => ['columns' => [['field_name' => $path]]],
            'aggregations' => [['id' => 'leak', 'source_column' => 'id', 'function' => 'count', 'label' => 'Leak']],
        ],
    ]);

    expect(json_encode(app(SummaryDataService::class)->getSummaryData($summary)->all()))->not->toContain('Private payroll');
})->with([
    'a related list' => ['users.0.reports'],
    'one related record' => ['users.{first}.reports.{first}'],
]);

function legacyReportOfReports(User $creator): CustomReport
{
    return CustomReport::factory()->createSimple([
        'name' => 'Report of reports',
        'creator_id' => $creator->id,
        'data_model' => CustomReport::class,
        'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value, 'classification' => ColumnClassification::SIMPLE->value]],
    ]);
}

it('notifies instead of downloading when a direct export hits a report on a Data Lens model', function (): void {
    config()->set('data-lens.exports.should_queue', false);
    $creator = User::factory()->create();
    $this->actingAs($creator);
    $report = legacyReportOfReports($creator);

    Livewire::test(ResultsRelationManager::class, ['ownerRecord' => $report, 'pageClass' => ViewCustomReport::class])
        ->callAction(TestAction::make('export')->table(), ['format' => 'csv'])
        ->assertNotified()
        ->assertNoFileDownloaded();
});

it('notifies instead of queueing when a queued XLSX export hits a report on a Data Lens model', function (): void {
    config()->set('data-lens.exports.should_queue', true);
    Bus::fake();
    $creator = User::factory()->create();
    $this->actingAs($creator);
    $report = legacyReportOfReports($creator);

    Livewire::test(ResultsRelationManager::class, ['ownerRecord' => $report, 'pageClass' => ViewCustomReport::class])
        ->callAction(TestAction::make('export')->table(), ['format' => 'xlsx'])
        ->assertNotified();

    Bus::assertNothingDispatched();
    expect(DataLensExport::query()->count())->toBe(0);
});

it('queues a csv export of a report on a Data Lens model and lets the job fail it', function (): void {
    config()->set('data-lens.exports.should_queue', true);
    Bus::fake();
    $creator = User::factory()->create();
    $this->actingAs($creator);
    $report = legacyReportOfReports($creator);

    Livewire::test(ResultsRelationManager::class, ['ownerRecord' => $report, 'pageClass' => ViewCustomReport::class])
        ->callAction(TestAction::make('export')->table(), ['format' => 'csv'])
        ->assertNotified();

    $export = DataLensExport::query()->sole();
    expect($export->status)->toBe(ExportStatus::Queued);
    $job = Bus::dispatched(DataLensExportResultsJob::class)->sole();

    expect(fn () => $job->handle(app(ExportRangePartitioner::class)))->toThrow(InvalidReportDefinition::class);
    $job->failed(new InvalidReportDefinition('refused'));

    expect($export->fresh()->status)->toBe(ExportStatus::Failed);
    Bus::assertNothingBatched();
    Bus::assertDispatchedTimes(NotifyExportFailedJob::class, 1);
});

it('shows an empty table and a notice in the dashboard table widget for a report on a Data Lens model', function (): void {
    $creator = User::factory()->create();
    $this->actingAs($creator);
    $report = legacyReportOfReports($creator);
    $report->update(['is_draft' => false]);

    Livewire::test(DataLensReportTableWidget::class, ['reportId' => $report->id])
        ->assertSuccessful()
        ->assertCountTableRecords(0)
        ->assertNotified();
});

it('returns no summary rows for a report on a Data Lens model', function (): void {
    $creator = User::factory()->create();
    $report = legacyReportOfReports($creator);
    $summary = CustomReportSummary::factory()->create([
        'custom_report_id' => $report->id,
        'name' => 'Legacy summary',
        'cache_enabled' => false,
        'configuration' => ['grouping' => ['columns' => [['field_name' => 'name']]], 'aggregations' => []],
    ]);

    expect(app(SummaryDataService::class)->getSummaryData($summary))->toBeEmpty();
});

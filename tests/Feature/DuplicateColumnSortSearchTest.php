<?php

declare(strict_types=1);

use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Facades\Log;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\ResultsRelationManager;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Support\AggregateColumnNaming;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\User;

function duplicateColumnOrdersReport(array $columns): CustomReport
{
    $creator = User::factory()->create();
    test()->actingAs($creator);

    return CustomReport::factory()->createSimple([
        'data_model' => Order::class,
        'creator_id' => $creator->id,
        'columns' => $columns,
    ]);
}

function duplicateColumnResults(CustomReport $report): Testable
{
    return Livewire::test(ResultsRelationManager::class, [
        'ownerRecord' => $report,
        'pageClass' => ViewCustomReport::class,
    ]);
}

it('sorts by either copy of a duplicated base column', function (string $columnName): void {
    $middle = Order::factory()->create(['total' => 50]);
    $low = Order::factory()->create(['total' => 10]);
    $high = Order::factory()->create(['total' => 90]);

    $report = duplicateColumnOrdersReport([
        ['field' => 'total', 'label' => 'Total', 'type' => ColumnType::NUMBER->value],
        ['field' => 'total', 'label' => 'Total Again', 'type' => ColumnType::NUMBER->value],
    ]);

    duplicateColumnResults($report)
        ->call('sortTable', $columnName)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$low, $middle, $high], inOrder: true)
        ->call('sortTable', $columnName, 'desc')
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$high, $middle, $low], inOrder: true);
})->with(['total__1', 'total__2']);

it('searches a duplicated base column', function (): void {
    $pending = Order::factory()->create(['status' => 'pending']);
    $completed = Order::factory()->create(['status' => 'completed']);

    $report = duplicateColumnOrdersReport([
        ['field' => 'status', 'label' => 'Status', 'type' => ColumnType::TEXT->value],
        ['field' => 'status', 'label' => 'Status Again', 'type' => ColumnType::TEXT->value],
    ]);

    duplicateColumnResults($report)
        ->searchTable('pend')
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$pending])
        ->assertCanNotSeeTableRecords([$completed]);
});

it('sorts and searches a duplicated relationship column', function (): void {
    $bravo = Order::factory()->for(User::factory()->state(['name' => 'Bravo']))->create();
    $alpha = Order::factory()->for(User::factory()->state(['name' => 'Alpha']))->create();
    $charlie = Order::factory()->for(User::factory()->state(['name' => 'Charlie']))->create();

    $report = duplicateColumnOrdersReport([
        ['field' => 'name', 'relationship' => 'user', 'label' => 'Customer', 'type' => ColumnType::TEXT->value],
        ['field' => 'name', 'relationship' => 'user', 'label' => 'Customer Again', 'type' => ColumnType::TEXT->value],
    ]);

    duplicateColumnResults($report)
        ->call('sortTable', 'user.name__2')
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$alpha, $bravo, $charlie], inOrder: true)
        ->searchTable('brav')
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$bravo])
        ->assertCanNotSeeTableRecords([$alpha, $charlie]);
});

it('sorts a legacy column that stores its relationship in the field name', function (): void {
    $bravo = Order::factory()->for(User::factory()->state(['name' => 'Bravo']))->create();
    $alpha = Order::factory()->for(User::factory()->state(['name' => 'Alpha']))->create();

    $report = duplicateColumnOrdersReport([
        ['field' => 'user.name', 'label' => 'Customer', 'type' => ColumnType::TEXT->value],
    ]);

    duplicateColumnResults($report)
        ->call('sortTable', 'user.name')
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$alpha, $bravo], inOrder: true);
});

it('sorts by either copy of a duplicated aggregate', function (string $copy): void {
    $creator = User::factory()->create();
    $this->actingAs($creator);
    $few = User::factory()->has(Order::factory()->count(1))->create();
    $many = User::factory()->has(Order::factory()->count(3))->create();
    $count = [
        'field' => 'id',
        'label' => 'Orders',
        'type' => ColumnType::NUMBER->value,
        'aggregate_function' => AggregateFunction::COUNT->value,
        'relationship' => 'orders',
        'classification' => ColumnClassification::AGGREGATE->value,
    ];
    $alias = AggregateColumnNaming::aliasFromArray($count, [$count, $count]);

    $report = CustomReport::factory()->createSimple([
        'data_model' => User::class,
        'creator_id' => $creator->id,
        'columns' => [$count, $count],
    ]);

    duplicateColumnResults($report)
        ->call('sortTable', "{$alias}__{$copy}", 'desc')
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$many, $few], inOrder: true)
        ->assertTableColumnStateSet("{$alias}__1", 3, $many)
        ->assertTableColumnStateSet("{$alias}__2", 3, $many);
})->with(['1', '2']);

it('shows the value of each row in every copy of a duplicated money column', function (): void {
    $cheap = Order::factory()->create(['total' => 42.5]);
    $dear = Order::factory()->create(['total' => 99.25]);

    $report = duplicateColumnOrdersReport([
        ['field' => 'total', 'label' => 'Total', 'type' => ColumnType::MONEY->value],
        ['field' => 'total', 'label' => 'Total Again', 'type' => ColumnType::MONEY->value],
    ]);

    duplicateColumnResults($report)
        ->assertTableColumnStateSet('total__1', 42.5, $cheap)
        ->assertTableColumnStateSet('total__2', 42.5, $cheap)
        ->assertTableColumnStateSet('total__1', 99.25, $dear)
        ->assertTableColumnStateSet('total__2', 99.25, $dear)
        ->assertSee('$42.50')
        ->assertSee('$99.25');
});

it('exports the formatted value of each copy of a duplicated column', function (): void {
    Order::factory()->create(['total' => 42.5]);

    $report = duplicateColumnOrdersReport([
        ['field' => 'total', 'label' => 'Total', 'type' => ColumnType::MONEY->value],
        ['field' => 'total', 'label' => 'Total Again', 'type' => ColumnType::MONEY->value],
    ]);

    // Exports resolve state on columns that belong to no table. A failure there
    // is logged and falls back to the raw attribute, so check the log too.
    Log::spy();

    $row = app(ReportDataService::class)->getAllData($report)->first();

    Log::shouldNotHaveReceived('error');
    expect($row['total__1'])->toBe('$42.50')
        ->and($row['total__2'])->toBe('$42.50');
});

it('loads the value of each copy of a duplicated column whose state is lazy loaded', function (): void {
    $order = Order::factory()->create(['status' => 'shipped-lazily']);

    $report = duplicateColumnOrdersReport([
        ['field' => 'status', 'label' => 'Status', 'type' => ColumnType::TEXT->value],
        ['field' => 'status', 'label' => 'Status Again', 'type' => ColumnType::TEXT->value],
    ]);

    TextColumn::configureUsing(
        fn (TextColumn $column): TextColumn => $column->lazyLoadedState(),
        during: function () use ($report, $order): void {
            $results = duplicateColumnResults($report)->instance();

            // Without a lazy-loading group, Filament loads one cell per request.
            foreach (['status__1', 'status__2'] as $column) {
                $html = $results->loadTableColumnStates([
                    'cell' => ['column' => $column, 'record' => (string) $order->getKey()],
                ]);

                expect($html['cell'])->toContain('shipped-lazily');
            }
        },
    );
});

it('shows the values of each copy of a duplicated list-valued relationship column', function (): void {
    $creator = User::factory()->create();
    $this->actingAs($creator);
    $customer = User::factory()->create();
    Order::factory()->for($customer)->create(['total' => 11]);
    Order::factory()->for($customer)->create(['total' => 22]);

    $report = CustomReport::factory()->createSimple([
        'data_model' => User::class,
        'creator_id' => $creator->id,
        'columns' => [
            ['field' => 'total', 'relationship' => 'orders', 'label' => 'Totals', 'type' => ColumnType::NUMBER->value],
            ['field' => 'total', 'relationship' => 'orders', 'label' => 'Totals Again', 'type' => ColumnType::NUMBER->value],
        ],
    ]);

    duplicateColumnResults($report)
        ->assertTableColumnStateSet('orders.total__1', ['11.00', '22.00'], $customer)
        ->assertTableColumnStateSet('orders.total__2', ['11.00', '22.00'], $customer);
});

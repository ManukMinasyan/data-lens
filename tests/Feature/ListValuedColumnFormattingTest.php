<?php

declare(strict_types=1);

use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Exports\CustomReportExport;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Services\StreamingExportWriter;
use Padmission\DataLens\Tests\Database\Factories\CustomReportFactory;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\User;
use Padmission\DataLens\Tests\Fixtures\Models\UserWithEnumStatusOrders;
use Spatie\SimpleExcel\SimpleExcelReader;

beforeEach(function (): void {
    config()->set('data-lens.date_formatting.default_date_format', 'm/d/Y');
    config()->set('data-lens.date_formatting.default_datetime_format', 'm/d/Y H:i');
});

/**
 * Mirrors the shape of a report whose relationship returns several records
 * (e.g. orders.shipped_at) next to one that returns a single record
 * (e.g. currentOrder.shipped_at).
 */
function createListValuedDateReport(): CustomReport
{
    $column = fn (string $label, ?string $relationship, string $field, ColumnType $type): array => [
        'label' => $label,
        'relationship' => $relationship,
        'field' => $field,
        'type' => $type->value,
        'classification' => ColumnClassification::SIMPLE->value,
    ];

    return (new CustomReportFactory)->createSimple([
        'data_model' => User::class,
        'columns' => [
            $column('Name', null, 'name', ColumnType::TEXT),
            $column('Order Shipped On', 'orders', 'shipped_at', ColumnType::DATE),
            $column('Order Delivered At', 'orders', 'delivered_at', ColumnType::DATE_TIME),
            $column('Order Status', 'orders', 'status', ColumnType::TEXT),
            $column('Current Order Shipped On', 'currentOrder', 'shipped_at', ColumnType::DATE),
        ],
    ]);
}

/**
 * @return array<string, array<int, string>> Data rows keyed by the Name column.
 */
function writeListValuedExport(CustomReport $report, string $extension): array
{
    $tempPath = sys_get_temp_dir() . '/' . uniqid('data_lens_list_export_', true) . '.' . $extension;

    try {
        app(StreamingExportWriter::class)->write(new CustomReportExport($report), $tempPath);

        $rows = iterator_to_array(
            SimpleExcelReader::create($tempPath)->noHeaderRow()->getRows(),
            false
        );
    } finally {
        if (file_exists($tempPath)) {
            unlink($tempPath);
        }
    }

    $headings = array_shift($rows);

    expect($headings)->toBe([
        'Name',
        'Order Shipped On',
        'Order Delivered At',
        'Order Status',
        'Current Order Shipped On',
    ]);

    return collect($rows)
        ->mapWithKeys(fn (array $row): array => [(string) $row[0] => array_map(strval(...), $row)])
        ->all();
}

it('formats a single date from a to-many relationship', function (): void {
    $user = User::factory()->create(['name' => 'Single Order']);
    Order::factory()->create([
        'user_id' => $user->id,
        'status' => 'active',
        'shipped_at' => '2026-06-16 10:00:00',
        'delivered_at' => '2026-06-17 14:30:00',
    ]);

    $row = (new CustomReportExport(createListValuedDateReport()))->map($user->fresh());

    expect($row)->toBe([
        'Single Order',
        ['06/16/2026'],
        ['06/17/2026 14:30'],
        ['active'],
        '06/16/2026',
    ]);
});

it('formats every date from a to-many relationship', function (): void {
    $user = User::factory()->create(['name' => 'Two Orders']);
    Order::factory()->create([
        'user_id' => $user->id,
        'status' => 'completed',
        'shipped_at' => '2026-06-16 10:00:00',
        'delivered_at' => '2026-06-17 14:30:00',
    ]);
    Order::factory()->create([
        'user_id' => $user->id,
        'status' => 'active',
        'shipped_at' => '2026-07-01 09:00:00',
        'delivered_at' => '2026-07-03 08:15:00',
    ]);

    $row = (new CustomReportExport(createListValuedDateReport()))->map($user->fresh());

    expect($row[1])->toEqualCanonicalizing(['06/16/2026', '07/01/2026'])
        ->and($row[2])->toEqualCanonicalizing(['06/17/2026 14:30', '07/03/2026 08:15'])
        ->and($row[3])->toEqualCanonicalizing(['completed', 'active'])
        ->and($row[4])->toBe('07/01/2026');
});

it('leaves to-many date columns blank when there are no related records', function (): void {
    $user = User::factory()->create(['name' => 'No Orders']);

    $row = (new CustomReportExport(createListValuedDateReport()))->map($user->fresh());

    expect($row[1])->toBeNull()
        ->and($row[2])->toBeNull()
        ->and($row[3])->toBeNull()
        ->and($row[4])->toBeNull();
});

it('writes formatted to-many dates to CSV and XLSX files', function (string $extension): void {
    $single = User::factory()->create(['name' => 'Single Order']);
    Order::factory()->create([
        'user_id' => $single->id,
        'status' => 'active',
        'shipped_at' => '2026-06-16 10:00:00',
        'delivered_at' => '2026-06-17 14:30:00',
    ]);

    $multiple = User::factory()->create(['name' => 'Two Orders']);
    Order::factory()->create([
        'user_id' => $multiple->id,
        'status' => 'completed',
        'shipped_at' => '2026-06-16 10:00:00',
        'delivered_at' => '2026-06-17 14:30:00',
    ]);
    Order::factory()->create([
        'user_id' => $multiple->id,
        'status' => 'active',
        'shipped_at' => '2026-07-01 09:00:00',
        'delivered_at' => '2026-07-03 08:15:00',
    ]);

    User::factory()->create(['name' => 'No Orders']);

    $rows = writeListValuedExport(createListValuedDateReport(), $extension);

    expect($rows['Single Order'])->toBe(['Single Order', '06/16/2026', '06/17/2026 14:30', 'active', '06/16/2026'])
        ->and(explode(', ', $rows['Two Orders'][1]))->toEqualCanonicalizing(['06/16/2026', '07/01/2026'])
        ->and(explode(', ', $rows['Two Orders'][2]))->toEqualCanonicalizing(['06/17/2026 14:30', '07/03/2026 08:15'])
        ->and(explode(', ', $rows['Two Orders'][3]))->toEqualCanonicalizing(['completed', 'active'])
        ->and($rows['Two Orders'][4])->toBe('07/01/2026')
        ->and($rows['No Orders'])->toBe(['No Orders', '', '', '', '']);
})->with(['csv', 'xlsx']);

/**
 * @return array<string, array<string, mixed>> API rows keyed by the Name column.
 */
function listValuedApiRows(CustomReport $report): array
{
    return collect(app(ReportDataService::class)->getData($report)->items())
        ->keyBy('name')
        ->all();
}

it('formats every date from a to-many relationship in the API', function (): void {
    $single = User::factory()->create(['name' => 'Single Order']);
    Order::factory()->create([
        'user_id' => $single->id,
        'status' => 'active',
        'shipped_at' => '2026-06-16 10:00:00',
        'delivered_at' => '2026-06-17 14:30:00',
    ]);

    $multiple = User::factory()->create(['name' => 'Two Orders']);
    Order::factory()->create([
        'user_id' => $multiple->id,
        'status' => 'completed',
        'shipped_at' => '2026-06-16 10:00:00',
        'delivered_at' => '2026-06-17 14:30:00',
    ]);
    Order::factory()->create([
        'user_id' => $multiple->id,
        'status' => 'active',
        'shipped_at' => '2026-07-01 09:00:00',
        'delivered_at' => '2026-07-03 08:15:00',
    ]);

    User::factory()->create(['name' => 'No Orders']);

    $rows = listValuedApiRows(createListValuedDateReport());

    expect($rows['Single Order'])->toBe([
        'name' => 'Single Order',
        'orders.shipped_at' => ['06/16/2026'],
        'orders.delivered_at' => ['06/17/2026 14:30'],
        'orders.status' => ['active'],
        'currentOrder.shipped_at' => '06/16/2026',
    ])
        ->and($rows['Two Orders']['orders.shipped_at'])->toEqualCanonicalizing(['06/16/2026', '07/01/2026'])
        ->and($rows['Two Orders']['orders.delivered_at'])->toEqualCanonicalizing(['06/17/2026 14:30', '07/03/2026 08:15'])
        ->and($rows['Two Orders']['currentOrder.shipped_at'])->toBe('07/01/2026')
        ->and($rows['No Orders']['orders.shipped_at'])->toBeNull()
        ->and($rows['No Orders']['orders.delivered_at'])->toBeNull();
});

it('divides every number from a to-many relationship', function (): void {
    $user = User::factory()->create(['name' => 'Two Orders']);
    Order::factory()->create(['user_id' => $user->id, 'total' => 1500]);
    Order::factory()->create(['user_id' => $user->id, 'total' => 2550]);

    $report = (new CustomReportFactory)->createSimple([
        'data_model' => User::class,
        'columns' => [
            [
                'label' => 'Name',
                'relationship' => null,
                'field' => 'name',
                'type' => ColumnType::TEXT->value,
                'classification' => ColumnClassification::SIMPLE->value,
            ],
            [
                'label' => 'Order Totals',
                'relationship' => 'orders',
                'field' => 'total',
                'type' => ColumnType::NUMBER->value,
                'classification' => ColumnClassification::SIMPLE->value,
                'format' => ['divide_by' => 100],
            ],
        ],
    ]);

    $exported = (new CustomReportExport($report))->map($user->fresh());

    expect($exported[1])->toEqualCanonicalizing([15, 25.5])
        ->and(listValuedApiRows($report)['Two Orders']['orders.total'])->toEqualCanonicalizing([15, 25.5]);
});

it('labels every enum from a to-many relationship', function (): void {
    $user = User::factory()->create(['name' => 'Two Orders']);
    Order::factory()->create(['user_id' => $user->id, 'status' => 'active']);
    Order::factory()->create(['user_id' => $user->id, 'status' => 'pending']);

    $report = (new CustomReportFactory)->createSimple([
        'data_model' => UserWithEnumStatusOrders::class,
        'columns' => [
            [
                'label' => 'Name',
                'relationship' => null,
                'field' => 'name',
                'type' => ColumnType::TEXT->value,
                'classification' => ColumnClassification::SIMPLE->value,
            ],
            [
                'label' => 'Order Statuses',
                'relationship' => 'enumStatusOrders',
                'field' => 'status',
                'type' => ColumnType::TEXT->value,
                'classification' => ColumnClassification::SIMPLE->value,
            ],
        ],
    ]);

    $exported = (new CustomReportExport($report))->map(UserWithEnumStatusOrders::find($user->id));

    expect($exported[1])->toEqualCanonicalizing(['Active', 'Pending'])
        ->and(listValuedApiRows($report)['Two Orders']['enumStatusOrders.status'])->toEqualCanonicalizing(['Active', 'Pending']);
});

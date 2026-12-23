<?php

declare(strict_types=1);

use Padmission\DataLens\Columns\Table\TableColumnBuilder;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Exports\CustomReportExport;
use Padmission\DataLens\Tests\Database\Factories\CustomReportFactory;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\User;

describe('Duplicate Column Deduplication', function () {
    test('columns with same field get unique names', function () {
        $report = (new CustomReportFactory)->createSimple([
            'data_model' => Order::class,
            'columns' => [
                [
                    'field' => 'total',
                    'label' => 'Total',
                    'type' => ColumnType::NUMBER->value,
                ],
                [
                    'field' => 'total',
                    'label' => 'Total (Formatted)',
                    'type' => ColumnType::NUMBER->value,
                    'alias' => [
                        'alias' => 'Total Formatted',
                        'use_for_exports' => true,
                        'use_for_schedules' => false,
                    ],
                ],
            ],
        ]);

        $columns = TableColumnBuilder::all($report);

        expect($columns)->toHaveCount(2);

        $names = array_map(fn ($col) => $col->getName(), $columns);

        expect($names[0])->toBe('total__1');
        expect($names[1])->toBe('total__2');
    });

    test('non-duplicate columns keep original names', function () {
        $report = (new CustomReportFactory)->createSimple([
            'data_model' => Order::class,
            'columns' => [
                [
                    'field' => 'total',
                    'label' => 'Total',
                    'type' => ColumnType::NUMBER->value,
                ],
                [
                    'field' => 'status',
                    'label' => 'Status',
                    'type' => ColumnType::TEXT->value,
                ],
            ],
        ]);

        $columns = TableColumnBuilder::all($report);

        expect($columns)->toHaveCount(2);

        $names = array_map(fn ($col) => $col->getName(), $columns);

        expect($names[0])->toBe('total');
        expect($names[1])->toBe('status');
    });

    test('deduplicated columns store original name in extra attributes', function () {
        $report = (new CustomReportFactory)->createSimple([
            'data_model' => Order::class,
            'columns' => [
                [
                    'field' => 'total',
                    'label' => 'Total',
                    'type' => ColumnType::NUMBER->value,
                ],
                [
                    'field' => 'total',
                    'label' => 'Total Alt',
                    'type' => ColumnType::NUMBER->value,
                ],
            ],
        ]);

        $columns = TableColumnBuilder::all($report);

        $extraAttrs = $columns[0]->getExtraAttributes();

        expect($extraAttrs)->toHaveKey('data-lens-original-name');
        expect($extraAttrs['data-lens-original-name'])->toBe('total');
    });

    test('three duplicate columns all get unique names', function () {
        $report = (new CustomReportFactory)->createSimple([
            'data_model' => Order::class,
            'columns' => [
                [
                    'field' => 'total',
                    'label' => 'Total 1',
                    'type' => ColumnType::NUMBER->value,
                ],
                [
                    'field' => 'total',
                    'label' => 'Total 2',
                    'type' => ColumnType::NUMBER->value,
                ],
                [
                    'field' => 'total',
                    'label' => 'Total 3',
                    'type' => ColumnType::NUMBER->value,
                ],
            ],
        ]);

        $columns = TableColumnBuilder::all($report);

        expect($columns)->toHaveCount(3);

        $names = array_map(fn ($col) => $col->getName(), $columns);

        expect($names[0])->toBe('total__1');
        expect($names[1])->toBe('total__2');
        expect($names[2])->toBe('total__3');
    });
});

describe('Duplicate Column Export', function () {
    test('export produces correct number of values per row for duplicate columns', function () {
        $report = (new CustomReportFactory)->createSimple([
            'data_model' => Order::class,
            'columns' => [
                [
                    'field' => 'total',
                    'label' => 'Total',
                    'type' => ColumnType::NUMBER->value,
                ],
                [
                    'field' => 'total',
                    'label' => 'Total (Copy)',
                    'type' => ColumnType::NUMBER->value,
                    'alias' => [
                        'alias' => 'Total Copy',
                        'use_for_exports' => true,
                        'use_for_schedules' => false,
                    ],
                ],
                [
                    'field' => 'status',
                    'label' => 'Status',
                    'type' => ColumnType::TEXT->value,
                ],
            ],
        ]);

        $user = User::factory()->create();
        Order::factory()->create([
            'user_id' => $user->id,
            'total' => 150.00,
            'status' => 'completed',
        ]);

        $export = new CustomReportExport($report);

        $headings = $export->headings();
        expect($headings)->toHaveCount(3);

        $record = Order::first();
        $row = $export->map($record);

        expect($row)->toHaveCount(3)
            ->and(count($row))->toBe(count($headings));
    });
});

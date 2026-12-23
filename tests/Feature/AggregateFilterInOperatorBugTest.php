<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Padmission\DataLens\Columns\Table\Aggregate\AggregateFilterApplier;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Data\ColumnSettingsData;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

describe('AggregateFilterApplier - in operator', function () {
    beforeEach(function () {
        $this->user = User::factory()->create();

        Order::factory()->count(3)->create(['user_id' => $this->user->id, 'status' => 'paid']);
        Order::factory()->count(2)->create(['user_id' => $this->user->id, 'status' => 'pending']);
    });

    test('correctly filters with in operator when value is stored as array', function () {
        $columnData = new ColumnData(
            field: 'id',
            label: 'Paid Orders Count',
            type: ColumnType::NUMBER,
            aggregateFunction: AggregateFunction::COUNT,
            relationship: 'orders',
            settings: new ColumnSettingsData(
                aggregateFilters: [
                    [
                        'type' => 'filter_group',
                        'data' => [
                            'logic_operator' => 'and',
                            'expressions' => [
                                [
                                    'type' => 'field_expression',
                                    'data' => [
                                        'field' => 'status',
                                        'operator' => 'in',
                                        'value' => ['paid'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ]
            )
        );

        $filterApplier = app(AggregateFilterApplier::class);
        $query = $this->user->orders()->getQuery();
        $filteredQuery = $filterApplier->applyFilters($query, $columnData);

        expect($filteredQuery->count())->toBe(3);
    });

    test('correctly handles legacy value_array format for in operator (regression)', function () {
        // Regression test: reproduces the previously-broken data format stored by AggregateConfigAction.
        // SelectInputBuilder.afterStateUpdated set value_array and nullified value, but the action
        // stored raw Builder form data without calling DataTransformer::transformForDatabase().
        // The fix ensures value_array is merged into value before the filter is applied.
        $columnData = new ColumnData(
            field: 'id',
            label: 'Paid Orders Count',
            type: ColumnType::NUMBER,
            aggregateFunction: AggregateFunction::COUNT,
            relationship: 'orders',
            settings: new ColumnSettingsData(
                aggregateFilters: [
                    [
                        'type' => 'filter_group',
                        'data' => [
                            'logic_operator' => 'and',
                            'expressions' => [
                                [
                                    'type' => 'field_expression',
                                    'data' => [
                                        'field' => 'status',
                                        'operator' => 'in',
                                        'value' => null,
                                        'value_array' => ['paid'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ]
            )
        );

        $filterApplier = app(AggregateFilterApplier::class);
        $query = $this->user->orders()->getQuery();
        $filteredQuery = $filterApplier->applyFilters($query, $columnData);

        // The filter should apply correctly and return only the 3 paid orders.
        // This test guards against regressions where the filter is skipped and all 5 orders are returned.
        expect($filteredQuery->count())->toBe(3);
    });

    test('correctly filters with not_in operator when value is stored as array', function () {
        $columnData = new ColumnData(
            field: 'id',
            label: 'Non-Paid Orders Count',
            type: ColumnType::NUMBER,
            aggregateFunction: AggregateFunction::COUNT,
            relationship: 'orders',
            settings: new ColumnSettingsData(
                aggregateFilters: [
                    [
                        'type' => 'filter_group',
                        'data' => [
                            'logic_operator' => 'and',
                            'expressions' => [
                                [
                                    'type' => 'field_expression',
                                    'data' => [
                                        'field' => 'status',
                                        'operator' => 'not_in',
                                        'value' => ['paid'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ]
            )
        );

        $filterApplier = app(AggregateFilterApplier::class);
        $query = $this->user->orders()->getQuery();
        $filteredQuery = $filterApplier->applyFilters($query, $columnData);

        expect($filteredQuery->count())->toBe(2);
    });

    test('correctly handles legacy value_array format for not_in operator (regression)', function () {
        // Regression test: same legacy data format issue as the in operator regression test,
        // but for the not_in operator. Ensures value_array is merged into value before applying.
        $columnData = new ColumnData(
            field: 'id',
            label: 'Non-Paid Orders Count',
            type: ColumnType::NUMBER,
            aggregateFunction: AggregateFunction::COUNT,
            relationship: 'orders',
            settings: new ColumnSettingsData(
                aggregateFilters: [
                    [
                        'type' => 'filter_group',
                        'data' => [
                            'logic_operator' => 'and',
                            'expressions' => [
                                [
                                    'type' => 'field_expression',
                                    'data' => [
                                        'field' => 'status',
                                        'operator' => 'not_in',
                                        'value' => null,
                                        'value_array' => ['paid'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ]
            )
        );

        $filterApplier = app(AggregateFilterApplier::class);
        $query = $this->user->orders()->getQuery();
        $filteredQuery = $filterApplier->applyFilters($query, $columnData);

        // The filter should apply correctly and return only the 2 pending orders.
        // This test guards against regressions where the filter is skipped and all 5 orders are returned.
        expect($filteredQuery->count())->toBe(2);
    });
});

describe('AggregateFilterApplier - text operators', function () {
    test('matches percent and underscore in the value literally', function (string $operator, string $value, int $expected) {
        $user = User::factory()->create();
        foreach (['50% off', '500 off', 'a_b', 'axb'] as $status) {
            Order::factory()->create(['user_id' => $user->id, 'status' => $status]);
        }

        $columnData = new ColumnData(
            field: 'id',
            label: 'Matching Orders',
            type: ColumnType::NUMBER,
            aggregateFunction: AggregateFunction::COUNT,
            relationship: 'orders',
            settings: new ColumnSettingsData(
                aggregateFilters: [
                    [
                        'type' => 'filter_group',
                        'data' => [
                            'logic_operator' => 'and',
                            'expressions' => [
                                [
                                    'type' => 'field_expression',
                                    'data' => ['field' => 'status', 'operator' => $operator, 'value' => $value],
                                ],
                            ],
                        ],
                    ],
                ]
            )
        );

        $filteredQuery = app(AggregateFilterApplier::class)->applyFilters($user->orders()->getQuery(), $columnData);

        expect($filteredQuery->count())->toBe($expected);
    })->with([
        'contains a percent sign' => ['contains', '0%', 1],
        'begins with an underscore pattern' => ['begins_with', 'a_', 1],
        'ends with a percent sign' => ['ends_with', '%', 0],
    ]);
});

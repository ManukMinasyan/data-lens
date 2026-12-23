<?php

declare(strict_types=1);

use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Data\ColumnSettingsData;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Support\AggregateColumnNaming;

function countColumn(string $label, array $filters = []): ColumnData
{
    return new ColumnData(
        field: 'id',
        label: $label,
        type: ColumnType::NUMBER,
        aggregateFunction: AggregateFunction::COUNT,
        relationship: 'orders',
        settings: new ColumnSettingsData(
            classification: ColumnClassification::AGGREGATE,
            aggregateFilters: $filters === [] ? null : $filters,
        ),
        classification: ColumnClassification::AGGREGATE,
    );
}

function statusInFilter(array $values): array
{
    return [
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
                            'value' => $values,
                        ],
                    ],
                ],
            ],
        ],
    ];
}

it('keeps the historical alias for a single count aggregate', function () {
    $column = countColumn('Orders');

    expect(AggregateColumnNaming::alias($column, [$column]))->toBe('orders_count');
});

it('keeps the historical alias for a single filtered count aggregate', function () {
    $column = countColumn('Paid Orders', statusInFilter(['paid']));

    expect(AggregateColumnNaming::alias($column, [$column]))->toBe('orders_count');
});

it('uniques count aliases when several filtered counts share a relationship', function () {
    $total = countColumn('All Orders');
    $paid = countColumn('Paid Orders', statusInFilter(['paid']));
    $pending = countColumn('Pending Orders', statusInFilter(['pending']));
    $siblings = [$total, $paid, $pending];

    $aliases = [
        AggregateColumnNaming::alias($total, $siblings),
        AggregateColumnNaming::alias($paid, $siblings),
        AggregateColumnNaming::alias($pending, $siblings),
    ];

    expect($aliases)->toHaveCount(3)
        ->and($aliases)->each->toStartWith('orders_count')
        ->and(array_values(array_unique($aliases)))->toHaveCount(3)
        ->and($aliases[0])->toBe('orders_count_all_orders')
        ->and($aliases[1])->toBe('orders_count_paid_orders')
        ->and($aliases[2])->toBe('orders_count_pending_orders');
});

it('does not keep the historical alias when every sibling is a filtered count', function () {
    $paid = countColumn('Paid Orders', statusInFilter(['paid']));
    $pending = countColumn('Pending Orders', statusInFilter(['pending']));
    $siblings = [$paid, $pending];

    expect(AggregateColumnNaming::alias($paid, $siblings))->not->toBe('orders_count')
        ->and(AggregateColumnNaming::alias($pending, $siblings))->not->toBe('orders_count')
        ->and(AggregateColumnNaming::alias($paid, $siblings))
        ->not->toBe(AggregateColumnNaming::alias($pending, $siblings));
});

it('keeps the alias when filters change but the label does not', function () {
    $paid = countColumn('Paid Orders', statusInFilter(['paid']));
    $pending = countColumn('Pending Orders', statusInFilter(['pending']));
    $paidAfterEdit = countColumn('Paid Orders', statusInFilter(['paid', 'refunded']));

    expect(AggregateColumnNaming::alias($paid, [$paid, $pending]))
        ->toBe(AggregateColumnNaming::alias($paidAfterEdit, [$paidAfterEdit, $pending]))
        ->and(AggregateColumnNaming::alias($paid, [$paid, $pending]))
        ->toBe('orders_count_paid_orders');
});

it('uniques aliases when identical labels have different filters', function () {
    $adults = countColumn('Household Members', statusInFilter(['adult']));
    $children = countColumn('Household Members', statusInFilter(['child']));
    $all = countColumn('All Orders');
    $siblings = [$adults, $children, $all];

    $adultAlias = AggregateColumnNaming::alias($adults, $siblings);
    $childAlias = AggregateColumnNaming::alias($children, $siblings);
    $allAlias = AggregateColumnNaming::alias($all, $siblings);

    expect($adultAlias)->toBe('orders_count_household_members_1')
        ->and($childAlias)->toBe('orders_count_household_members_2')
        ->and($allAlias)->toBe('orders_count_all_orders')
        ->and($adultAlias)->not->toBe($childAlias);
});

it('builds matching aliases from form arrays and ColumnData', function () {
    $paid = [
        'field' => 'id',
        'label' => 'Paid Orders',
        'type' => ColumnType::NUMBER->value,
        'relationship' => 'orders',
        'classification' => ColumnClassification::AGGREGATE->value,
        'aggregate_function' => AggregateFunction::COUNT->value,
        'settings' => [
            'aggregate_filters' => statusInFilter(['paid']),
        ],
    ];
    $pending = [
        'field' => 'id',
        'label' => 'Pending Orders',
        'type' => ColumnType::NUMBER->value,
        'relationship' => 'orders',
        'classification' => ColumnClassification::AGGREGATE->value,
        'aggregate_function' => AggregateFunction::COUNT->value,
        'settings' => [
            'aggregate_filters' => statusInFilter(['pending']),
        ],
    ];

    $fromArray = AggregateColumnNaming::aliasFromArray($paid, [$paid, $pending]);
    $fromData = AggregateColumnNaming::alias(ColumnData::from($paid), [ColumnData::from($paid), ColumnData::from($pending)]);

    expect($fromArray)->toBe($fromData)
        ->and($fromArray)->not->toBe('orders_count');
});

it('preserves a supplied historical custom-field alias for a single column', function () {
    $column = ColumnData::from([
        'field' => 'custom_fields::score',
        'label' => 'Score',
        'type' => ColumnType::NUMBER->value,
        'relationship' => 'contacts',
        'aggregate_function' => AggregateFunction::SUM->value,
    ]);

    expect(AggregateColumnNaming::disambiguate(
        'contacts_custom_field_score_sum_integer_value',
        $column,
        [$column],
    ))->toBe('contacts_custom_field_score_sum_integer_value');
});

it('uniques colliding custom-field historical aliases with a label suffix', function () {
    $paid = ColumnData::from([
        'field' => 'custom_fields::score',
        'label' => 'Paid Score',
        'type' => ColumnType::NUMBER->value,
        'relationship' => 'contacts',
        'aggregate_function' => AggregateFunction::SUM->value,
        'settings' => [
            'aggregate_filters' => statusInFilter(['paid']),
        ],
    ]);
    $pending = ColumnData::from([
        'field' => 'custom_fields::score',
        'label' => 'Pending Score',
        'type' => ColumnType::NUMBER->value,
        'relationship' => 'contacts',
        'aggregate_function' => AggregateFunction::SUM->value,
        'settings' => [
            'aggregate_filters' => statusInFilter(['pending']),
        ],
    ]);
    $siblings = [$paid, $pending];
    $historical = 'contacts_custom_field_score_sum_integer_value';

    $paidAlias = AggregateColumnNaming::disambiguate($historical, $paid, $siblings);
    $pendingAlias = AggregateColumnNaming::disambiguate($historical, $pending, $siblings);

    expect($paidAlias)->not->toBe($pendingAlias)
        ->and($paidAlias)->toStartWith($historical)
        ->and($pendingAlias)->toStartWith($historical)
        ->and($paidAlias)->not->toBe($historical)
        ->and($pendingAlias)->not->toBe($historical);
});

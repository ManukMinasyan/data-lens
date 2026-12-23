<?php

declare(strict_types=1);

use Padmission\DataLens\Columns\Form\CalculatedFieldConfigAction;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnClassification;

it('builds column key when aggregate_function is an enum instance', function () {
    $action = new CalculatedFieldConfigAction;

    $column = [
        'field' => 'amount',
        'label' => 'Total Amount',
        'relationship' => 'orders',
        'classification' => ColumnClassification::AGGREGATE->value,
        'aggregate_function' => AggregateFunction::SUM,
    ];

    $result = invade($action)->buildColumnKey($column);

    expect($result)->toBe('orders_sum_amount');
});

it('builds column key when aggregate_function is a string value', function () {
    $action = new CalculatedFieldConfigAction;

    $column = [
        'field' => 'amount',
        'label' => 'Total Amount',
        'relationship' => 'orders',
        'classification' => ColumnClassification::AGGREGATE->value,
        'aggregate_function' => 'sum',
    ];

    $result = invade($action)->buildColumnKey($column);

    expect($result)->toBe('orders_sum_amount');
});

it('builds column key for aggregate without relationship when enum instance', function () {
    $action = new CalculatedFieldConfigAction;

    $column = [
        'field' => 'id',
        'label' => 'Count',
        'classification' => ColumnClassification::AGGREGATE->value,
        'aggregate_function' => AggregateFunction::COUNT_DISTINCT,
    ];

    $result = invade($action)->buildColumnKey($column);

    // For aggregates without a relationship, the key is just the field name —
    // matching CalculatedFieldQueryModifier::buildAggregateColumnName, which
    // short-circuits to $field when relationship is null/empty.
    expect($result)->toBe('id');
});

it('builds column label when aggregate_function is an enum instance', function () {
    $action = new CalculatedFieldConfigAction;

    $column = [
        'field' => 'amount',
        'label' => 'Total Amount',
        'relationship' => 'orders',
        'classification' => ColumnClassification::AGGREGATE->value,
        'aggregate_function' => AggregateFunction::SUM,
    ];

    $result = invade($action)->buildColumnLabel($column);

    expect($result)->toContain('SUM');
    expect($result)->toContain('Total Amount');
});

it('builds column options with mixed enum and string aggregate functions', function () {
    $action = new CalculatedFieldConfigAction;

    $columns = [
        [
            'field' => 'name',
            'label' => 'Name',
            'classification' => 'simple',
        ],
        [
            'field' => 'amount',
            'label' => 'Total Amount',
            'relationship' => 'orders',
            'classification' => ColumnClassification::AGGREGATE->value,
            'aggregate_function' => AggregateFunction::SUM,
        ],
        [
            'field' => 'id',
            'label' => 'Count',
            'relationship' => 'items',
            'classification' => ColumnClassification::AGGREGATE->value,
            'aggregate_function' => 'count',
        ],
    ];

    $result = invade($action)->buildColumnOptions($columns, null);

    expect($result)->toHaveKey('name');
    expect($result)->toHaveKey('orders_sum_amount');
    expect($result)->toHaveKey('items_count');
});

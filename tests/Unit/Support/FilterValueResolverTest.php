<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Padmission\DataLens\Data\Filters\DynamicValueDefinition;
use Padmission\DataLens\Data\Filters\FieldExpressionContent;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Support\Filters\FilterValueResolver;

beforeEach(fn () => DataLens::resetFilterValues());
afterEach(fn () => DataLens::resetFilterValues());

test('literal source returns the literal value passed in', function (): void {
    $data = new FieldExpressionContent(field: 'created_at', operator: 'on_or_after', value: '2025-01-01');

    $operand = FilterValueResolver::resolve($data, '2025-01-01');

    expect($operand->mode)->toBe('literal')
        ->and($operand->value)->toBe('2025-01-01');
});

test('null/absent source is treated as literal', function (): void {
    $data = new FieldExpressionContent(field: 'created_at', operator: 'on_or_after', valueSource: null);

    expect(FilterValueResolver::resolve($data, '2025-01-01')->mode)->toBe('literal');
});

test('field source returns a column operand', function (): void {
    $data = new FieldExpressionContent(
        field: 'created_at',
        operator: 'on_or_after',
        valueSource: 'field',
        valueField: 'updated_at',
    );

    $operand = FilterValueResolver::resolve($data, null);

    expect($operand->mode)->toBe('column')
        ->and($operand->column)->toBe('updated_at');
});

test('field source with no column is unresolved', function (): void {
    $data = new FieldExpressionContent(field: 'created_at', operator: 'on_or_after', valueSource: 'field');

    expect(FilterValueResolver::resolve($data, null)->isUnresolved())->toBeTrue();
});

test('dynamic source resolves the registered definition to a literal', function (): void {
    DataLens::registerFilterValue(
        DynamicValueDefinition::make('current_accounting_period')
            ->type(FilterType::DATE)
            ->resolveUsing(fn () => CarbonImmutable::parse('2026-06-01'))
    );

    $data = new FieldExpressionContent(
        field: 'created_at',
        operator: 'on_or_after',
        valueSource: 'dynamic',
        valueDynamic: 'current_accounting_period',
    );

    $operand = FilterValueResolver::resolve($data, null);

    expect($operand->mode)->toBe('literal')
        ->and($operand->value->toDateString())->toBe('2026-06-01');
});

test('dynamic source is unresolved when the name is unknown or resolves null', function (): void {
    $data = new FieldExpressionContent(
        field: 'created_at',
        operator: 'on_or_after',
        valueSource: 'dynamic',
        valueDynamic: 'missing',
    );

    expect(FilterValueResolver::resolve($data, null)->isUnresolved())->toBeTrue();
});

test('dynamic source is unresolved when the definition type does not match the expected type', function (): void {
    DataLens::registerFilterValue(
        DynamicValueDefinition::make('num_threshold')->type(FilterType::NUMBER)->resolveUsing(fn () => 10)
    );

    $data = new FieldExpressionContent(
        field: 'created_at',
        operator: 'on_or_after',
        valueSource: 'dynamic',
        valueDynamic: 'num_threshold',
    );

    expect(FilterValueResolver::resolve($data, null, 'App\\Models\\Order', FilterType::DATE)->isUnresolved())->toBeTrue();
});

test('dynamic source is unresolved when the definition does not apply to the model', function (): void {
    DataLens::registerFilterValue(
        DynamicValueDefinition::make('order_only')
            ->type(FilterType::DATE)
            ->forModels(['App\\Models\\Order'])
            ->resolveUsing(fn () => CarbonImmutable::parse('2026-06-01'))
    );

    $data = new FieldExpressionContent(
        field: 'created_at',
        operator: 'on_or_after',
        valueSource: 'dynamic',
        valueDynamic: 'order_only',
    );

    expect(FilterValueResolver::resolve($data, null, 'App\\Models\\BlogPost', FilterType::DATE)->isUnresolved())->toBeTrue();
});

test('dynamic source resolves when expected type and model both match', function (): void {
    DataLens::registerFilterValue(
        DynamicValueDefinition::make('order_cutoff')
            ->type(FilterType::DATE)
            ->forModels(['App\\Models\\Order'])
            ->resolveUsing(fn () => CarbonImmutable::parse('2026-06-01'))
    );

    $data = new FieldExpressionContent(
        field: 'created_at',
        operator: 'on_or_after',
        valueSource: 'dynamic',
        valueDynamic: 'order_cutoff',
    );

    $operand = FilterValueResolver::resolve($data, null, 'App\\Models\\Order', FilterType::DATE);

    expect($operand->mode)->toBe('literal')
        ->and($operand->value->toDateString())->toBe('2026-06-01');
});

<?php

declare(strict_types=1);

use Padmission\DataLens\Data\Filters\DynamicValueDefinition;
use Padmission\DataLens\Data\Filters\FieldExpression;
use Padmission\DataLens\Data\Filters\FieldExpressionContent;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\Conditions\NumberCondition;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Filters\Table\Strategies\NumberFilterStrategy;
use Padmission\DataLens\Models\CustomReport;

beforeEach(function (): void {
    DataLens::resetFilterValues();
    CustomReport::query()->delete();

    CustomReport::factory()->create(['id' => 1, 'creator_id' => 5]); // id < creator_id
    CustomReport::factory()->create(['id' => 2, 'creator_id' => 2]); // id == creator_id
    CustomReport::factory()->create(['id' => 3, 'creator_id' => 1]); // id > creator_id
});

afterEach(fn () => DataLens::resetFilterValues());

function numberFieldFilter(string $operator, array $extra = []): FieldExpression
{
    return new FieldExpression(
        type: 'field_expression',
        data: new FieldExpressionContent(
            label: 'ID',
            field: 'id',
            operator: $operator,
            value: $extra['value'] ?? null,
            valueSource: $extra['valueSource'] ?? null,
            valueField: $extra['valueField'] ?? null,
            valueDynamic: $extra['valueDynamic'] ?? null,
        ),
    );
}

test('field source: id greater_than creator_id compares the two columns', function (): void {
    $filter = numberFieldFilter(NumberCondition::GREATER_THAN->value, [
        'valueSource' => 'field',
        'valueField' => 'creator_id',
    ]);

    $result = (new NumberFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

    expect($result->pluck('id')->all())->toBe([3]);
});

test('field source: id greater_than_or_equal creator_id', function (): void {
    $filter = numberFieldFilter(NumberCondition::GREATER_THAN_OR_EQUAL->value, [
        'valueSource' => 'field',
        'valueField' => 'creator_id',
    ]);

    $result = (new NumberFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

    expect($result->pluck('id')->sort()->values()->all())->toBe([2, 3]);
});

test('dynamic source: id greater_than resolves a numeric registered value', function (): void {
    DataLens::registerFilterValue(
        DynamicValueDefinition::make('threshold')->type(FilterType::NUMBER)->resolveUsing(fn () => 1)
    );

    $filter = numberFieldFilter(NumberCondition::GREATER_THAN->value, [
        'valueSource' => 'dynamic',
        'valueDynamic' => 'threshold',
    ]);

    $result = (new NumberFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

    expect($result->pluck('id')->sort()->values()->all())->toBe([2, 3]);
});

test('field source with a missing column is a no-op', function (): void {
    $filter = numberFieldFilter(NumberCondition::GREATER_THAN->value, ['valueSource' => 'field']);

    $result = (new NumberFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

    expect($result->count())->toBe(3);
});

test('regression: literal source still filters', function (): void {
    $filter = numberFieldFilter(NumberCondition::GREATER_THAN->value, ['value' => 1]);

    $result = (new NumberFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

    expect($result->pluck('id')->sort()->values()->all())->toBe([2, 3]);
});

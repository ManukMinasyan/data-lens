<?php

declare(strict_types=1);

use Carbon\Carbon;
use Padmission\DataLens\Data\Filters\DynamicValueDefinition;
use Padmission\DataLens\Data\Filters\FieldExpression;
use Padmission\DataLens\Data\Filters\FieldExpressionContent;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\Conditions\DateCondition;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Filters\Table\Strategies\DateFilterStrategy;
use Padmission\DataLens\Models\CustomReport;

beforeEach(function (): void {
    Carbon::setTestNow('2025-01-15 12:00:00');
    DataLens::resetFilterValues();
    CustomReport::query()->delete();

    // created_at == updated_at for the seeded rows, then nudge updated_at apart.
    CustomReport::factory()->create(['id' => 1, 'created_at' => '2025-01-10', 'updated_at' => '2025-01-12']); // created < updated
    CustomReport::factory()->create(['id' => 2, 'created_at' => '2025-01-12', 'updated_at' => '2025-01-12']); // created == updated
    CustomReport::factory()->create(['id' => 3, 'created_at' => '2025-01-14', 'updated_at' => '2025-01-12']); // created > updated
});

afterEach(function (): void {
    Carbon::setTestNow();
    DataLens::resetFilterValues();
});

function dateFieldFilter(string $operator, array $extra = []): FieldExpression
{
    $data = new FieldExpressionContent(
        label: 'Created At',
        field: 'created_at',
        operator: $operator,
        valueSource: $extra['valueSource'] ?? null,
        valueField: $extra['valueField'] ?? null,
        valueDynamic: $extra['valueDynamic'] ?? null,
        dateValue: $extra['dateValue'] ?? null,
    );

    return new FieldExpression(
        type: 'field_expression',
        data: $data,
    );
}

test('field source: created_at on_or_after updated_at compares the two columns', function (): void {
    $filter = dateFieldFilter(DateCondition::ON_OR_AFTER->value, [
        'valueSource' => 'field',
        'valueField' => 'updated_at',
    ]);

    $result = (new DateFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

    // rows where created_at >= updated_at: id 2 and id 3
    expect($result->pluck('id')->sort()->values()->all())->toBe([2, 3]);
});

test('field source: created_at after updated_at is strict', function (): void {
    $filter = dateFieldFilter(DateCondition::AFTER->value, [
        'valueSource' => 'field',
        'valueField' => 'updated_at',
    ]);

    $result = (new DateFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

    expect($result->pluck('id')->all())->toBe([3]);
});

test('field source with a missing column is a no-op', function (): void {
    $filter = dateFieldFilter(DateCondition::ON_OR_AFTER->value, ['valueSource' => 'field']);

    $result = (new DateFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

    expect($result->count())->toBe(3);
});

test('dynamic source: created_at on_or_after resolves the registered value', function (): void {
    DataLens::registerFilterValue(
        DynamicValueDefinition::make('cutoff')->type(FilterType::DATE)->resolveUsing(fn () => Carbon::parse('2025-01-12'))
    );

    $filter = dateFieldFilter(DateCondition::ON_OR_AFTER->value, [
        'valueSource' => 'dynamic',
        'valueDynamic' => 'cutoff',
    ]);

    $result = (new DateFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

    // created_at >= 2025-01-12: id 2 and id 3
    expect($result->pluck('id')->sort()->values()->all())->toBe([2, 3]);
});

test('dynamic source with an unknown value is a no-op', function (): void {
    $filter = dateFieldFilter(DateCondition::ON_OR_AFTER->value, [
        'valueSource' => 'dynamic',
        'valueDynamic' => 'missing',
    ]);

    $result = (new DateFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

    expect($result->count())->toBe(3);
});

test('regression: literal source still filters', function (): void {
    $filter = dateFieldFilter(DateCondition::ON_OR_AFTER->value, ['dateValue' => '2025-01-12']);

    $result = (new DateFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

    expect($result->pluck('id')->sort()->values()->all())->toBe([2, 3]);
});

test('a malformed date field compared to a column is refused before reaching SQL', function (): void {
    $filter = new FieldExpression(
        type: 'field_expression',
        data: new FieldExpressionContent(
            label: 'Created At',
            field: 'created_at`) OR 1=1 OR (`id',
            operator: DateCondition::ON_OR_AFTER->value,
            valueSource: 'field',
            valueField: 'updated_at',
        ),
    );

    expect(fn () => (new DateFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class)->get())
        ->toThrow(InvalidArgumentException::class, 'Invalid identifier');
});

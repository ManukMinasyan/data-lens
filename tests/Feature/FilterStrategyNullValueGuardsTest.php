<?php

declare(strict_types=1);

use Carbon\Carbon;
use Padmission\DataLens\Data\Filters\FieldExpression;
use Padmission\DataLens\Data\Filters\FieldExpressionContent;
use Padmission\DataLens\Enums\Conditions\DateCondition;
use Padmission\DataLens\Enums\Conditions\NumberCondition;
use Padmission\DataLens\Filters\Table\Strategies\DateFilterStrategy;
use Padmission\DataLens\Filters\Table\Strategies\NumberFilterStrategy;
use Padmission\DataLens\Models\CustomReport;

beforeEach(function (): void {
    Carbon::setTestNow('2025-01-15 12:00:00');
    CustomReport::query()->delete();

    CustomReport::factory()->create(['id' => 1, 'created_at' => now()->subDays(10)]);
    CustomReport::factory()->create(['id' => 2, 'created_at' => now()->subDays(5)]);
    CustomReport::factory()->create(['id' => 3, 'created_at' => now()->subDays(1)]);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

describe('NumberFilterStrategy null/empty value guards', function (): void {

    $singleValueOperators = [
        'equals' => NumberCondition::EQUALS,
        'not_equals' => NumberCondition::NOT_EQUALS,
        'greater_than' => NumberCondition::GREATER_THAN,
        'greater_than_or_equal' => NumberCondition::GREATER_THAN_OR_EQUAL,
        'less_than' => NumberCondition::LESS_THAN,
        'less_than_or_equal' => NumberCondition::LESS_THAN_OR_EQUAL,
    ];

    foreach ($singleValueOperators as $label => $condition) {
        test("{$label} is a no-op when value is null", function () use ($condition): void {
            $filter = new FieldExpression(
                type: 'field_expression',
                data: new FieldExpressionContent(
                    label: 'ID',
                    field: 'id',
                    operator: $condition->value,
                ),
            );

            $result = (new NumberFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

            expect($result->count())->toBe(3);
        });

        test("{$label} is a no-op when value is empty string", function () use ($condition): void {
            $filter = new FieldExpression(
                type: 'field_expression',
                data: new FieldExpressionContent(
                    label: 'ID',
                    field: 'id',
                    operator: $condition->value,
                    value: '',
                ),
            );

            $result = (new NumberFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

            expect($result->count())->toBe(3);
        });
    }

    test('between is a no-op when valueStart is null', function (): void {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'ID',
                field: 'id',
                operator: NumberCondition::BETWEEN->value,
                valueStart: null,
                valueEnd: 10,
            ),
        );

        $result = (new NumberFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

        expect($result->count())->toBe(3);
    });

    test('between is a no-op when valueEnd is null', function (): void {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'ID',
                field: 'id',
                operator: NumberCondition::BETWEEN->value,
                valueStart: 1,
                valueEnd: null,
            ),
        );

        $result = (new NumberFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

        expect($result->count())->toBe(3);
    });

    test('between is a no-op when both bounds are null', function (): void {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'ID',
                field: 'id',
                operator: NumberCondition::BETWEEN->value,
                valueStart: null,
                valueEnd: null,
            ),
        );

        $result = (new NumberFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

        expect($result->count())->toBe(3);
    });

    test('not_between is a no-op when valueStart is empty string', function (): void {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'ID',
                field: 'id',
                operator: NumberCondition::NOT_BETWEEN->value,
                valueStart: '',
                valueEnd: 10,
            ),
        );

        $result = (new NumberFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

        expect($result->count())->toBe(3);
    });

    test('is_null still applies with null value', function (): void {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'ID',
                field: 'id',
                operator: NumberCondition::IS_NULL->value,
            ),
        );

        $result = (new NumberFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

        expect($result->count())->toBe(0);
    });

    test('is_not_null still applies with null value', function (): void {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'ID',
                field: 'id',
                operator: NumberCondition::IS_NOT_NULL->value,
            ),
        );

        $result = (new NumberFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

        expect($result->count())->toBe(3);
    });

    test('regression: greater_than with a valid value still filters', function (): void {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'ID',
                field: 'id',
                operator: NumberCondition::GREATER_THAN->value,
                value: 1,
            ),
        );

        $result = (new NumberFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

        expect($result->count())->toBe(2);
    });

    test('regression: between with valid bounds still filters', function (): void {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'ID',
                field: 'id',
                operator: NumberCondition::BETWEEN->value,
                valueStart: 2,
                valueEnd: 3,
            ),
        );

        $result = (new NumberFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

        expect($result->count())->toBe(2);
    });
});

describe('DateFilterStrategy null/empty value guards', function (): void {

    $singleValueOperators = [
        'equals' => DateCondition::EQUALS,
        'not_equals' => DateCondition::NOT_EQUALS,
        'before' => DateCondition::BEFORE,
        'on_or_before' => DateCondition::ON_OR_BEFORE,
        'after' => DateCondition::AFTER,
        'on_or_after' => DateCondition::ON_OR_AFTER,
    ];

    foreach ($singleValueOperators as $label => $condition) {
        test("{$label} is a no-op when value is null", function () use ($condition): void {
            $filter = new FieldExpression(
                type: 'field_expression',
                data: new FieldExpressionContent(
                    label: 'Created At',
                    field: 'created_at',
                    operator: $condition->value,
                ),
            );

            $result = (new DateFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

            expect($result->count())->toBe(3);
        });

        test("{$label} is a no-op when dateValue is null", function () use ($condition): void {
            $filter = new FieldExpression(
                type: 'field_expression',
                data: new FieldExpressionContent(
                    label: 'Created At',
                    field: 'created_at',
                    operator: $condition->value,
                    dateValue: null,
                ),
            );

            $result = (new DateFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

            expect($result->count())->toBe(3);
        });

        test("{$label} is a no-op when value is empty string", function () use ($condition): void {
            $filter = new FieldExpression(
                type: 'field_expression',
                data: new FieldExpressionContent(
                    label: 'Created At',
                    field: 'created_at',
                    operator: $condition->value,
                    value: '',
                ),
            );

            $result = (new DateFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

            expect($result->count())->toBe(3);
        });
    }

    test('between is a no-op when dateValueStart is null', function (): void {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::BETWEEN->value,
                dateValueStart: null,
                dateValueEnd: '2025-01-20',
            ),
        );

        $result = (new DateFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

        expect($result->count())->toBe(3);
    });

    test('between is a no-op when dateValueEnd is null', function (): void {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::BETWEEN->value,
                dateValueStart: '2025-01-01',
                dateValueEnd: null,
            ),
        );

        $result = (new DateFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

        expect($result->count())->toBe(3);
    });

    test('not_between is a no-op when both bounds are null', function (): void {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::NOT_BETWEEN->value,
                dateValueStart: null,
                dateValueEnd: null,
            ),
        );

        $result = (new DateFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

        expect($result->count())->toBe(3);
    });

    test('between is a no-op when bounds are empty strings', function (): void {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::BETWEEN->value,
                dateValueStart: '',
                dateValueEnd: '',
            ),
        );

        $result = (new DateFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

        expect($result->count())->toBe(3);
    });

    test('is_null still applies with null value', function (): void {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::IS_NULL->value,
            ),
        );

        $result = (new DateFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

        expect($result->count())->toBe(0);
    });

    test('is_not_null still applies with null value', function (): void {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::IS_NOT_NULL->value,
            ),
        );

        $result = (new DateFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

        expect($result->count())->toBe(3);
    });

    test('regression: after with a valid value still filters', function (): void {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::AFTER->value,
                dateValue: now()->subDays(7)->toDateString(),
            ),
        );

        $result = (new DateFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

        expect($result->count())->toBe(2);
    });

    test('regression: between with valid bounds still filters (canonical valueStart/valueEnd)', function (): void {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::BETWEEN->value,
                valueStart: now()->subDays(7)->toDateTimeString(),
                valueEnd: now()->toDateTimeString(),
            ),
        );

        $result = (new DateFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

        expect($result->count())->toBe(2);
    });

    test('regression: between with valid bounds still filters (dateValueStart/dateValueEnd fallback)', function (): void {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::BETWEEN->value,
                dateValueStart: now()->subDays(7)->toDateTimeString(),
                dateValueEnd: now()->toDateTimeString(),
            ),
        );

        $result = (new DateFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

        expect($result->count())->toBe(2);
    });

    test('between is a no-op when canonical valueStart is null', function (): void {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::BETWEEN->value,
                valueStart: null,
                valueEnd: '2025-01-20',
            ),
        );

        $result = (new DateFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

        expect($result->count())->toBe(3);
    });

    test('between is a no-op when canonical valueEnd is empty string', function (): void {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::BETWEEN->value,
                valueStart: '2025-01-01',
                valueEnd: '',
            ),
        );

        $result = (new DateFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class);

        expect($result->count())->toBe(3);
    });
});

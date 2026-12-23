<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Padmission\DataLens\Columns\Table\Aggregate\AggregateFilterApplier;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Data\ColumnSettingsData;
use Padmission\DataLens\Data\Filters\FieldExpression;
use Padmission\DataLens\Data\Filters\FieldExpressionContent;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Enums\Conditions\DateCondition;
use Padmission\DataLens\Enums\DateTimeUnit;
use Padmission\DataLens\Filters\Table\Strategies\DateFilterStrategy;
use Padmission\DataLens\Filters\TableRepeater\Utils\FilterTextRepresentation;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\User;

beforeEach(function () {
    Carbon::setTestNow('2025-01-15 12:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

describe('DateFilterStrategy - Relative Date Filters', function () {

    beforeEach(function () {
        CustomReport::query()->delete();

        CustomReport::factory()->create(['created_at' => now()->subDays(1)]);
        CustomReport::factory()->create(['created_at' => now()->subDays(3)]);
        CustomReport::factory()->create(['created_at' => now()->subDays(7)]);
        CustomReport::factory()->create(['created_at' => now()->subDays(14)]);
        CustomReport::factory()->create(['created_at' => now()->subWeeks(3)]);
        CustomReport::factory()->create(['created_at' => now()->subMonths(1)]);
        CustomReport::factory()->create(['created_at' => now()->subMonths(2)]);
        CustomReport::factory()->create(['created_at' => now()->addDays(2)]);
        CustomReport::factory()->create(['created_at' => now()->addDays(5)]);
        CustomReport::factory()->create(['created_at' => now()->addWeeks(2)]);
        CustomReport::factory()->create(['created_at' => now()->addMonths(1)]);
    });

    test('filters records from last X days', function () {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::LAST_X_DAYS->value,
                value: 7,
            ),
        );

        $strategy = new DateFilterStrategy;
        $query = CustomReport::query();
        $result = $strategy->apply($query, $filter, CustomReport::class);

        $count = $result->count();
        expect($count)->toBe(3);
    });

    test('filters records from last X weeks', function () {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::LAST_X_WEEKS->value,
                value: 3,
            ),
        );

        $strategy = new DateFilterStrategy;
        $query = CustomReport::query();
        $result = $strategy->apply($query, $filter, CustomReport::class);

        $count = $result->count();
        expect($count)->toBe(5);
    });

    test('filters records from last X months', function () {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::LAST_X_MONTHS->value,
                value: 2,
            ),
        );

        $strategy = new DateFilterStrategy;
        $query = CustomReport::query();
        $result = $strategy->apply($query, $filter, CustomReport::class);

        $count = $result->count();
        expect($count)->toBe(7);
    });

    test('filters records for next X days', function () {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::NEXT_X_DAYS->value,
                value: 7,
            ),
        );

        $strategy = new DateFilterStrategy;
        $query = CustomReport::query();
        $result = $strategy->apply($query, $filter, CustomReport::class);

        $count = $result->count();
        expect($count)->toBe(2);
    });

    test('filters records for next X weeks', function () {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::NEXT_X_WEEKS->value,
                value: 3,
            ),
        );

        $strategy = new DateFilterStrategy;
        $query = CustomReport::query();
        $result = $strategy->apply($query, $filter, CustomReport::class);

        $count = $result->count();
        expect($count)->toBe(3);
    });

    test('filters records for next X months', function () {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::NEXT_X_MONTHS->value,
                value: 2,
            ),
        );

        $strategy = new DateFilterStrategy;
        $query = CustomReport::query();
        $result = $strategy->apply($query, $filter, CustomReport::class);

        $count = $result->count();
        expect($count)->toBe(4);
    });

    test('handles null value for relative date filters gracefully', function () {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::LAST_X_DAYS->value,
                value: null,
            ),
        );

        $strategy = new DateFilterStrategy;
        $query = CustomReport::query();
        $result = $strategy->apply($query, $filter, CustomReport::class);

        expect($result)->toBeInstanceOf(Builder::class);
        $count = $result->count();
        expect($count)->toBe(11);
    });

    test('handles non-numeric value for relative date filters gracefully', function () {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::LAST_X_WEEKS->value,
                value: 'invalid',
            ),
        );

        $strategy = new DateFilterStrategy;
        $query = CustomReport::query();
        $result = $strategy->apply($query, $filter, CustomReport::class);

        expect($result)->toBeInstanceOf(Builder::class);
        $count = $result->count();
        expect($count)->toBe(11);
    });

    test('generates correct SQL for last X days', function () {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::LAST_X_DAYS->value,
                value: 7,
            ),
        );

        $strategy = new DateFilterStrategy;
        $query = CustomReport::query();
        $result = $strategy->apply($query, $filter, CustomReport::class);

        $sql = $result->toRawSql();

        expect($sql)->toContain('between');
        expect($sql)->toContain('created_at');
    });

    test('last 1 day works correctly', function () {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::LAST_X_DAYS->value,
                value: 1,
            ),
        );

        $strategy = new DateFilterStrategy;
        $query = CustomReport::query();
        $result = $strategy->apply($query, $filter, CustomReport::class);

        $count = $result->count();
        expect($count)->toBe(1);
    });

    test('next 1 day works correctly', function () {
        CustomReport::query()->delete();
        CustomReport::factory()->create(['created_at' => now()->addHours(6)]);
        CustomReport::factory()->create(['created_at' => now()->addHours(12)]);
        CustomReport::factory()->create(['created_at' => now()->addDays(2)]);

        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::NEXT_X_DAYS->value,
                value: 1,
            ),
        );

        $strategy = new DateFilterStrategy;
        $query = CustomReport::query();
        $result = $strategy->apply($query, $filter, CustomReport::class);

        $count = $result->count();
        expect($count)->toBe(2);
    });

    test('filters records using IN_THE_LAST with days', function () {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::IN_THE_LAST->value,
                value: 7,
                dateUnit: DateTimeUnit::DAYS->value,
            ),
        );

        $strategy = new DateFilterStrategy;
        $query = CustomReport::query();
        $result = $strategy->apply($query, $filter, CustomReport::class);

        $count = $result->count();
        expect($count)->toBe(3);
    });

    test('filters records using IN_THE_LAST with weeks', function () {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::IN_THE_LAST->value,
                value: 3,
                dateUnit: DateTimeUnit::WEEKS->value,
            ),
        );

        $strategy = new DateFilterStrategy;
        $query = CustomReport::query();
        $result = $strategy->apply($query, $filter, CustomReport::class);

        $count = $result->count();
        expect($count)->toBe(5);
    });

    test('filters records using IN_THE_LAST with months', function () {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::IN_THE_LAST->value,
                value: 2,
                dateUnit: DateTimeUnit::MONTHS->value,
            ),
        );

        $strategy = new DateFilterStrategy;
        $query = CustomReport::query();
        $result = $strategy->apply($query, $filter, CustomReport::class);

        $count = $result->count();
        expect($count)->toBe(7);
    });

    test('filters records using IN_THE_LAST with quarters', function () {
        CustomReport::query()->delete();

        CustomReport::factory()->create(['created_at' => now()->subDays(15)]);
        CustomReport::factory()->create(['created_at' => now()->subDays(60)]);
        CustomReport::factory()->create(['created_at' => now()->subDays(120)]);
        CustomReport::factory()->create(['created_at' => now()->subDays(200)]);

        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::IN_THE_LAST->value,
                value: 1,
                dateUnit: DateTimeUnit::QUARTERS->value,
            ),
        );

        $strategy = new DateFilterStrategy;
        $query = CustomReport::query();
        $result = $strategy->apply($query, $filter, CustomReport::class);

        $count = $result->count();
        expect($count)->toBe(2);
    });

    test('filters records using IN_THE_LAST with years', function () {
        CustomReport::query()->delete();

        CustomReport::factory()->create(['created_at' => now()->subMonths(3)]);
        CustomReport::factory()->create(['created_at' => now()->subMonths(9)]);
        CustomReport::factory()->create(['created_at' => now()->subMonths(15)]);
        CustomReport::factory()->create(['created_at' => now()->subMonths(25)]);

        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::IN_THE_LAST->value,
                value: 1,
                dateUnit: DateTimeUnit::YEARS->value,
            ),
        );

        $strategy = new DateFilterStrategy;
        $query = CustomReport::query();
        $result = $strategy->apply($query, $filter, CustomReport::class);

        $count = $result->count();
        expect($count)->toBe(2);
    });

    test('filters records using IN_THE_NEXT with days', function () {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::IN_THE_NEXT->value,
                value: 7,
                dateUnit: DateTimeUnit::DAYS->value,
            ),
        );

        $strategy = new DateFilterStrategy;
        $query = CustomReport::query();
        $result = $strategy->apply($query, $filter, CustomReport::class);

        $count = $result->count();
        expect($count)->toBe(2);
    });

    test('filters records using IN_THE_NEXT with weeks', function () {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::IN_THE_NEXT->value,
                value: 3,
                dateUnit: DateTimeUnit::WEEKS->value,
            ),
        );

        $strategy = new DateFilterStrategy;
        $query = CustomReport::query();
        $result = $strategy->apply($query, $filter, CustomReport::class);

        $count = $result->count();
        expect($count)->toBe(3);
    });

    test('filters records using IN_THE_NEXT with months', function () {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::IN_THE_NEXT->value,
                value: 2,
                dateUnit: DateTimeUnit::MONTHS->value,
            ),
        );

        $strategy = new DateFilterStrategy;
        $query = CustomReport::query();
        $result = $strategy->apply($query, $filter, CustomReport::class);

        $count = $result->count();
        expect($count)->toBe(4);
    });

    test('IN_THE_LAST defaults to days when dateUnit is null', function () {
        $filter = new FieldExpression(
            type: 'field_expression',
            data: new FieldExpressionContent(
                label: 'Created At',
                field: 'created_at',
                operator: DateCondition::IN_THE_LAST->value,
                value: 7,
                dateUnit: null,
            ),
        );

        $strategy = new DateFilterStrategy;
        $query = CustomReport::query();
        $result = $strategy->apply($query, $filter, CustomReport::class);

        $count = $result->count();
        expect($count)->toBe(3);
    });

});

describe('FilterTextRepresentation - Relative Dates', function () {

    test('formats last X days correctly', function () {
        $expression = [
            'type' => 'field_expression',
            'data' => [
                'field' => 'created_at',
                'operator' => DateCondition::LAST_X_DAYS->value,
                'value' => 7,
            ],
        ];

        $text = FilterTextRepresentation::forExpression($expression);

        expect($text)->toBe('Created in last 7 days');
    });

    test('formats last 1 day correctly', function () {
        $expression = [
            'type' => 'field_expression',
            'data' => [
                'field' => 'created_at',
                'operator' => DateCondition::LAST_X_DAYS->value,
                'value' => 1,
            ],
        ];

        $text = FilterTextRepresentation::forExpression($expression);

        expect($text)->toBe('Created in last 1 day');
    });

    test('formats next X weeks correctly', function () {
        $expression = [
            'type' => 'field_expression',
            'data' => [
                'field' => 'due_date',
                'operator' => DateCondition::NEXT_X_WEEKS->value,
                'value' => 3,
            ],
        ];

        $text = FilterTextRepresentation::forExpression($expression);

        expect($text)->toBe('Due Date in next 3 weeks');
    });

    test('formats next 1 week correctly', function () {
        $expression = [
            'type' => 'field_expression',
            'data' => [
                'field' => 'due_date',
                'operator' => DateCondition::NEXT_X_WEEKS->value,
                'value' => 1,
            ],
        ];

        $text = FilterTextRepresentation::forExpression($expression);

        expect($text)->toBe('Due Date in next 1 week');
    });

    test('formats last X months correctly', function () {
        $expression = [
            'type' => 'field_expression',
            'data' => [
                'field' => 'completed_at',
                'operator' => DateCondition::LAST_X_MONTHS->value,
                'value' => 6,
            ],
        ];

        $text = FilterTextRepresentation::forExpression($expression);

        expect($text)->toBe('Completed in last 6 months');
    });

    test('formats next X days correctly', function () {
        $expression = [
            'type' => 'field_expression',
            'data' => [
                'field' => 'deadline',
                'operator' => DateCondition::NEXT_X_DAYS->value,
                'value' => 30,
            ],
        ];

        $text = FilterTextRepresentation::forExpression($expression);

        expect($text)->toBe('Deadline in next 30 days');
    });

    test('handles null value in text representation', function () {
        $expression = [
            'type' => 'field_expression',
            'data' => [
                'field' => 'created_at',
                'operator' => DateCondition::LAST_X_DAYS->value,
                'value' => null,
            ],
        ];

        $text = FilterTextRepresentation::forExpression($expression);

        expect($text)->toContain('Created');
    });

});

test('last month on the 31st matches the previous month', function (): void {
    Carbon::setTestNow('2026-03-31 12:00:00');
    CustomReport::query()->delete();

    foreach (['2026-01-31', '2026-02-01', '2026-02-15', '2026-02-28', '2026-03-01', '2026-03-31'] as $date) {
        CustomReport::factory()->create(['created_at' => "{$date} 08:00:00"]);
    }

    $filter = new FieldExpression(
        type: 'field_expression',
        data: new FieldExpressionContent(
            label: 'Created At',
            field: 'created_at',
            operator: DateCondition::LAST_MONTH->value,
            value: null,
        ),
    );

    $dates = (new DateFilterStrategy)->apply(CustomReport::query(), $filter, CustomReport::class)
        ->orderBy('created_at')
        ->pluck('created_at')
        ->map(fn ($date): string => $date->toDateString())
        ->all();

    expect($dates)->toBe(['2026-02-01', '2026-02-15', '2026-02-28']);
});

test('last month on the 31st counts the previous month in an aggregate column filter', function (): void {
    Carbon::setTestNow('2026-03-31 12:00:00');
    $user = User::factory()->create();

    foreach (['2026-01-31', '2026-02-01', '2026-02-15', '2026-02-28', '2026-03-01', '2026-03-31'] as $date) {
        Order::factory()->create(['user_id' => $user->id, 'created_at' => "{$date} 08:00:00"]);
    }

    $columnData = new ColumnData(
        field: 'id',
        label: 'Orders last month',
        type: ColumnType::NUMBER,
        aggregateFunction: AggregateFunction::COUNT,
        relationship: 'orders',
        settings: new ColumnSettingsData(aggregateFilters: [[
            'type' => 'filter_group',
            'data' => [
                'logic_operator' => 'and',
                'expressions' => [[
                    'type' => 'field_expression',
                    'data' => ['field' => 'created_at', 'operator' => DateCondition::LAST_MONTH->value, 'value' => null],
                ]],
            ],
        ]]),
    );

    $count = app(AggregateFilterApplier::class)->applyFilters($user->orders()->getQuery(), $columnData)->count();

    expect($count)->toBe(3);
});

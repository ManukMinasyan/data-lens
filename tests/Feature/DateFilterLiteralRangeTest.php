<?php

declare(strict_types=1);

use Carbon\Carbon;
use Padmission\DataLens\Data\Filters\FieldExpression;
use Padmission\DataLens\Data\Filters\FieldExpressionContent;
use Padmission\DataLens\Enums\Conditions\DateCondition;
use Padmission\DataLens\Filters\Table\Strategies\DateFilterStrategy;
use Padmission\DataLens\Models\CustomReport;

beforeEach(function (): void {
    Carbon::setTestNow('2025-01-15 12:00:00');
    CustomReport::query()->delete();

    CustomReport::factory()->create(['id' => 1, 'created_at' => '2025-01-14 23:59:59']);
    CustomReport::factory()->create(['id' => 2, 'created_at' => '2025-01-15 00:00:00']);
    CustomReport::factory()->create(['id' => 3, 'created_at' => '2025-01-15 23:59:59']);
    CustomReport::factory()->create(['id' => 4, 'created_at' => '2025-01-16 00:00:00']);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function createdAtFilter(string $operator, ?string $dateValue = null): FieldExpression
{
    return new FieldExpression(
        type: 'field_expression',
        data: new FieldExpressionContent(
            label: 'Created At',
            field: 'created_at',
            operator: $operator,
            dateValue: $dateValue,
        ),
    );
}

it('matches whole days for a literal date', function (string $operator, array $expectedIds): void {
    $query = (new DateFilterStrategy)->apply(CustomReport::query(), createdAtFilter($operator, '2025-01-15'), CustomReport::class);

    expect($query->orderBy('id')->pluck('id')->all())->toBe($expectedIds)
        ->and(strtolower($query->toSql()))->not->toContain('date(');
})->with([
    'equals' => [DateCondition::EQUALS->value, [2, 3]],
    'not equals' => [DateCondition::NOT_EQUALS->value, [1, 4]],
    'before' => [DateCondition::BEFORE->value, [1]],
    'on or before' => [DateCondition::ON_OR_BEFORE->value, [1, 2, 3]],
    'after' => [DateCondition::AFTER->value, [4]],
    'on or after' => [DateCondition::ON_OR_AFTER->value, [2, 3, 4]],
]);

it('matches whole days for today and yesterday', function (string $operator, array $expectedIds): void {
    $query = (new DateFilterStrategy)->apply(CustomReport::query(), createdAtFilter($operator), CustomReport::class);

    expect($query->orderBy('id')->pluck('id')->all())->toBe($expectedIds)
        ->and(strtolower($query->toSql()))->not->toContain('date(');
})->with([
    'today' => [DateCondition::TODAY->value, [2, 3]],
    'yesterday' => [DateCondition::YESTERDAY->value, [1]],
]);

it('keeps a not equals date filter grouped when another condition follows', function (): void {
    $query = (new DateFilterStrategy)->apply(CustomReport::query(), createdAtFilter(DateCondition::NOT_EQUALS->value, '2025-01-15'), CustomReport::class);

    expect($query->where('id', 4)->pluck('id')->all())->toBe([4]);
});

it('treats a saved midnight date time as that whole day', function (): void {
    $query = (new DateFilterStrategy)->apply(CustomReport::query(), createdAtFilter(DateCondition::EQUALS->value, '2025-01-15 00:00:00'), CustomReport::class);

    expect($query->orderBy('id')->pluck('id')->all())->toBe([2, 3])
        ->and(strtolower($query->toSql()))->not->toContain('date(');
});

it('keeps comparing a saved date time with a time of day by its date', function (): void {
    $query = (new DateFilterStrategy)->apply(CustomReport::query(), createdAtFilter(DateCondition::ON_OR_AFTER->value, '2025-01-15 18:30:00'), CustomReport::class);

    expect(strtolower($query->toSql()))->toContain('date(');
});

it('keeps comparing the last representable day by its date', function (): void {
    $query = (new DateFilterStrategy)->apply(CustomReport::query(), createdAtFilter(DateCondition::EQUALS->value, '9999-12-31'), CustomReport::class);

    expect(strtolower($query->toSql()))->toContain('date(');
});

it('keeps comparing by date on sqlite, which stores dates as text', function (): void {
    config()->set('database.connections.sqlite_dates', ['driver' => 'sqlite', 'database' => ':memory:']);

    $query = (new DateFilterStrategy)->apply(CustomReport::on('sqlite_dates'), createdAtFilter(DateCondition::EQUALS->value, '2025-01-15'), CustomReport::class);

    expect(strtolower($query->toSql()))->toContain('strftime(');
});

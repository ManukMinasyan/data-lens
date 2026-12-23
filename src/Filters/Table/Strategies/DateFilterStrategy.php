<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Table\Strategies;

use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Padmission\DataLens\Data\Filters\FieldExpression;
use Padmission\DataLens\Data\Filters\FieldExpressionContent;
use Padmission\DataLens\Data\Filters\FilterExpression;
use Padmission\DataLens\Enums\Conditions\DateCondition;
use Padmission\DataLens\Enums\DateTimeUnit;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Services\SafeIdentifierEscaper;
use Padmission\DataLens\Support\Filters\FilterValueResolver;

/**
 * IMPORTANT: When adding new operators here, also update:
 * - AggregateFilterStrategy::applyNestedFieldConditionsDirectly()
 * - AggregateFilterStrategy::getSqlOperator()
 *
 * Both filter strategies must support identical operators for consistency.
 */
class DateFilterStrategy implements FilterStrategyInterface
{
    private const SINGLE_VALUE_OPERATORS = [
        DateCondition::EQUALS->value,
        DateCondition::NOT_EQUALS->value,
        DateCondition::BEFORE->value,
        DateCondition::ON_OR_BEFORE->value,
        DateCondition::AFTER->value,
        DateCondition::ON_OR_AFTER->value,
    ];

    private const RANGE_OPERATORS = [
        DateCondition::BETWEEN->value,
        DateCondition::NOT_BETWEEN->value,
    ];

    private const DATE_SQL_OPERATORS = [
        DateCondition::EQUALS->value => '=',
        DateCondition::NOT_EQUALS->value => '!=',
        DateCondition::BEFORE->value => '<',
        DateCondition::ON_OR_BEFORE->value => '<=',
        DateCondition::AFTER->value => '>',
        DateCondition::ON_OR_AFTER->value => '>=',
    ];

    /**
     * Apply date filter to the query builder
     */
    public function apply(Builder $query, FilterExpression $filter, string $baseModel): Builder
    {
        if (! $filter instanceof FieldExpression) {
            return $query;
        }

        $field = $filter->data->field;
        $operator = $filter->data->operator;
        $value = $filter->data->dateValue ?? $filter->data->value ?? null;
        $valueStart = $filter->data->dateValueStart ?? $filter->data->valueStart ?? null;
        $valueEnd = $filter->data->dateValueEnd ?? $filter->data->valueEnd ?? null;
        $dateUnit = $filter->data->dateUnit ?? null;

        if (in_array($operator, self::SINGLE_VALUE_OPERATORS, true)) {
            return $this->applySingleValueOperator($query, $filter->data, $baseModel, $field, $operator, $value);
        }

        if (in_array($operator, self::RANGE_OPERATORS, true) &&
            ($valueStart === null || $valueStart === '' || $valueEnd === null || $valueEnd === '')) {
            return $query;
        }

        // Handle dynamic date conditions
        return match ($operator) {
            DateCondition::BETWEEN->value => $query->whereBetween($field, [$valueStart, $valueEnd]),
            DateCondition::NOT_BETWEEN->value => $query->whereNotBetween($field, [$valueStart, $valueEnd]),
            DateCondition::TODAY->value => $this->applyLiteralDateComparison($query, $field, '=', today()),
            DateCondition::YESTERDAY->value => $this->applyLiteralDateComparison($query, $field, '=', today()->subDay()),
            DateCondition::THIS_WEEK->value => $query->whereBetween($field, [
                now()->startOfWeek(),
                now()->endOfWeek(),
            ]),
            DateCondition::LAST_WEEK->value => $query->whereBetween($field, [
                now()->subWeek()->startOfWeek(),
                now()->subWeek()->endOfWeek(),
            ]),
            DateCondition::THIS_MONTH->value => $query->whereBetween($field, [
                now()->startOfMonth(),
                now()->endOfMonth(),
            ]),
            DateCondition::LAST_MONTH->value => $query->whereBetween($field, [
                now()->subMonthNoOverflow()->startOfMonth(),
                now()->subMonthNoOverflow()->endOfMonth(),
            ]),
            DateCondition::THIS_YEAR->value => $query->whereBetween($field, [
                now()->startOfYear(),
                now()->endOfYear(),
            ]),
            DateCondition::LAST_YEAR->value => $query->whereBetween($field, [
                now()->subYear()->startOfYear(),
                now()->subYear()->endOfYear(),
            ]),
            DateCondition::IN_THE_LAST->value => $this->applyRelativeDate($query, $field, $value, $dateUnit, 'last'),
            DateCondition::IN_THE_NEXT->value => $this->applyRelativeDate($query, $field, $value, $dateUnit, 'next'),
            DateCondition::LAST_X_DAYS->value => is_numeric($value) ? $query->whereBetween($field, [
                now()->subDays((int) $value)->startOfDay(),
                now()->endOfDay(),
            ]) : $query,
            DateCondition::LAST_X_WEEKS->value => is_numeric($value) ? $query->whereBetween($field, [
                now()->subWeeks((int) $value)->startOfDay(),
                now()->endOfDay(),
            ]) : $query,
            DateCondition::LAST_X_MONTHS->value => is_numeric($value) ? $query->whereBetween($field, [
                now()->subMonths((int) $value)->startOfDay(),
                now()->endOfDay(),
            ]) : $query,
            DateCondition::NEXT_X_DAYS->value => is_numeric($value) ? $query->whereBetween($field, [
                now()->startOfDay(),
                now()->addDays((int) $value)->endOfDay(),
            ]) : $query,
            DateCondition::NEXT_X_WEEKS->value => is_numeric($value) ? $query->whereBetween($field, [
                now()->startOfDay(),
                now()->addWeeks((int) $value)->endOfDay(),
            ]) : $query,
            DateCondition::NEXT_X_MONTHS->value => is_numeric($value) ? $query->whereBetween($field, [
                now()->startOfDay(),
                now()->addMonths((int) $value)->endOfDay(),
            ]) : $query,
            DateCondition::IS_NULL->value => $query->whereNull($field),
            DateCondition::IS_NOT_NULL->value => $query->whereNotNull($field),
            default => $query
        };
    }

    private function applySingleValueOperator(
        Builder $query,
        FieldExpressionContent $data,
        string $baseModel,
        string $field,
        string $operator,
        mixed $literalValue
    ): Builder {
        $operand = FilterValueResolver::resolve($data, $literalValue, $baseModel, FilterType::DATE);

        if ($operand->isUnresolved()) {
            return $query;
        }

        $sqlOperator = self::DATE_SQL_OPERATORS[$operator];

        if ($operand->isColumn()) {
            return $this->applyDateColumnComparison($query, $field, $sqlOperator, $operand->column);
        }

        if ($operand->value === null || $operand->value === '') {
            return $query;
        }

        return $this->applyLiteralDateComparison($query, $field, $sqlOperator, $operand->value);
    }

    private function applyLiteralDateComparison(Builder $query, string $field, string $sqlOperator, mixed $value): Builder
    {
        // whereDate() wraps the column in DATE(), which no index can serve, so compare against
        // [day, next day) instead. SQLite stores dates as text and keeps whereDate().
        $day = $this->toCalendarDay($value);
        $driver = $query->getConnection()->getDriverName();

        if (! $day instanceof Carbon || $day->year === 9999 || ! in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            return $query->whereDate($field, $sqlOperator, $value);
        }

        $start = $day->toDateString();
        $next = $day->addDay()->toDateString();

        return match ($sqlOperator) {
            '=' => $query->where($field, '>=', $start)->where($field, '<', $next),
            '!=' => $query->where(fn (Builder $query): Builder => $query->where($field, '<', $start)->orWhere($field, '>=', $next)),
            '<', '>=' => $query->where($field, $sqlOperator, $start),
            '<=' => $query->where($field, '<', $next),
            '>' => $query->where($field, '>=', $next),
            default => $query->whereDate($field, $sqlOperator, $value),
        };
    }

    private function toCalendarDay(mixed $value): ?Carbon
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->startOfDay();
        }

        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}( 00:00:00)?$/', $value) !== 1) {
            return null;
        }

        $date = substr($value, 0, 10);
        $day = Carbon::createFromFormat('!Y-m-d', $date);

        return $day->toDateString() === $date ? $day : null; // rejects rolled-over dates like 2025-02-30
    }

    /**
     * Compare two date columns date-only, quoting identifiers via the grammar
     * and using driver-appropriate date truncation (DATE() vs CAST(... AS DATE)).
     */
    private function applyDateColumnComparison(Builder $query, string $field, string $sqlOperator, string $column): Builder
    {
        $connectionName = $query->getConnection()->getName();
        $wrappedField = SafeIdentifierEscaper::escapeColumnName($field, $connectionName);
        $wrappedColumn = SafeIdentifierEscaper::escapeColumnName($column, $connectionName);

        $template = $query->getConnection()->getDriverName() === 'pgsql'
            ? 'CAST(%s AS DATE) %s CAST(%s AS DATE)'
            : 'DATE(%s) %s DATE(%s)';

        return $query->whereRaw(sprintf($template, $wrappedField, $sqlOperator, $wrappedColumn));
    }

    private function applyRelativeDate(
        Builder $query,
        string $field,
        mixed $value,
        ?string $dateUnit,
        string $direction
    ): Builder {
        if (! is_numeric($value)) {
            return $query;
        }

        $amount = (int) $value;
        $unit = DateTimeUnit::tryFrom($dateUnit ?? 'days') ?? DateTimeUnit::DAYS;

        [$start, $end] = $this->calculateDateRange($amount, $unit, $direction);

        return $query->whereBetween($field, [$start, $end]);
    }

    private function calculateDateRange(int $amount, DateTimeUnit $unit, string $direction): array
    {
        if ($direction === 'last') {
            return [
                $this->subtractUnit(now(), $amount, $unit)->startOfDay(),
                now()->endOfDay(),
            ];
        }

        return [
            now()->startOfDay(),
            $this->addUnit(now(), $amount, $unit)->endOfDay(),
        ];
    }

    private function subtractUnit(Carbon $date, int $amount, DateTimeUnit $unit): Carbon
    {
        return match ($unit) {
            DateTimeUnit::DAYS => $date->subDays($amount),
            DateTimeUnit::WEEKS => $date->subWeeks($amount),
            DateTimeUnit::MONTHS => $date->subMonths($amount),
            DateTimeUnit::QUARTERS => $date->subQuarters($amount),
            DateTimeUnit::YEARS => $date->subYears($amount),
        };
    }

    private function addUnit(Carbon $date, int $amount, DateTimeUnit $unit): Carbon
    {
        return match ($unit) {
            DateTimeUnit::DAYS => $date->addDays($amount),
            DateTimeUnit::WEEKS => $date->addWeeks($amount),
            DateTimeUnit::MONTHS => $date->addMonths($amount),
            DateTimeUnit::QUARTERS => $date->addQuarters($amount),
            DateTimeUnit::YEARS => $date->addYears($amount),
        };
    }
}

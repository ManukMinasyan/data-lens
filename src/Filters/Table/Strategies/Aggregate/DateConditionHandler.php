<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Table\Strategies\Aggregate;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Padmission\DataLens\Enums\Conditions\DateCondition;
use Padmission\DataLens\Enums\DateTimeUnit;
use Padmission\DataLens\Services\SafeIdentifierEscaper;

class DateConditionHandler
{
    public function apply(Builder | QueryBuilder $query, array $condition, string $method): void
    {
        $field = $condition['field'];
        $operator = $condition['operator'];
        $value = $condition['value'];
        $dateUnit = $condition['date_unit'] ?? null;

        switch ($operator) {
            case DateCondition::TODAY->value:
                $this->applyDateEquals($query, $field, today(), $method);

                break;

            case DateCondition::YESTERDAY->value:
                $this->applyDateEquals($query, $field, now()->yesterday(), $method);

                break;

            case DateCondition::THIS_WEEK->value:
                $this->applyDateRange(
                    $query,
                    $field,
                    now()->startOfWeek(),
                    now()->endOfWeek(),
                    $method
                );

                break;

            case DateCondition::LAST_WEEK->value:
                $lastWeek = now()->subWeek();
                $this->applyDateRange(
                    $query,
                    $field,
                    $lastWeek->copy()->startOfWeek(),
                    $lastWeek->copy()->endOfWeek(),
                    $method
                );

                break;

            case DateCondition::THIS_MONTH->value:
                $this->applyDateRange(
                    $query,
                    $field,
                    now()->startOfMonth(),
                    now()->endOfMonth(),
                    $method
                );

                break;

            case DateCondition::LAST_MONTH->value:
                $lastMonth = now()->subMonthNoOverflow();
                $this->applyDateRange(
                    $query,
                    $field,
                    $lastMonth->copy()->startOfMonth(),
                    $lastMonth->copy()->endOfMonth(),
                    $method
                );

                break;

            case DateCondition::THIS_YEAR->value:
                $this->applyDateRange(
                    $query,
                    $field,
                    now()->startOfYear(),
                    now()->endOfYear(),
                    $method
                );

                break;

            case DateCondition::LAST_YEAR->value:
                $lastYear = now()->subYear();
                $this->applyDateRange(
                    $query,
                    $field,
                    $lastYear->copy()->startOfYear(),
                    $lastYear->copy()->endOfYear(),
                    $method
                );

                break;

            case DateCondition::IN_THE_LAST->value:
                if ($value !== null && is_numeric($value)) {
                    $unit = DateTimeUnit::tryFrom($dateUnit ?? 'days') ?? DateTimeUnit::DAYS;
                    [$start, $end] = $this->calculateDateRange((int) $value, $unit, 'last');
                    $this->applyDateRange($query, $field, $start, $end, $method);
                }

                break;

            case DateCondition::IN_THE_NEXT->value:
                if ($value !== null && is_numeric($value)) {
                    $unit = DateTimeUnit::tryFrom($dateUnit ?? 'days') ?? DateTimeUnit::DAYS;
                    [$start, $end] = $this->calculateDateRange((int) $value, $unit, 'next');
                    $this->applyDateRange($query, $field, $start, $end, $method);
                }

                break;

            case DateCondition::LAST_X_DAYS->value:
                if ($value !== null && is_numeric($value)) {
                    $days = (int) $value;
                    $this->applyDateRange(
                        $query,
                        $field,
                        now()->subDays($days)->startOfDay(),
                        now()->endOfDay(),
                        $method
                    );
                }

                break;

            case DateCondition::LAST_X_WEEKS->value:
                if ($value !== null && is_numeric($value)) {
                    $weeks = (int) $value;
                    $this->applyDateRange(
                        $query,
                        $field,
                        now()->subWeeks($weeks)->startOfDay(),
                        now()->endOfDay(),
                        $method
                    );
                }

                break;

            case DateCondition::LAST_X_MONTHS->value:
                if ($value !== null && is_numeric($value)) {
                    $months = (int) $value;
                    $this->applyDateRange(
                        $query,
                        $field,
                        now()->subMonths($months)->startOfDay(),
                        now()->endOfDay(),
                        $method
                    );
                }

                break;

            case DateCondition::NEXT_X_DAYS->value:
                if ($value !== null && is_numeric($value)) {
                    $days = (int) $value;
                    $this->applyDateRange(
                        $query,
                        $field,
                        now()->startOfDay(),
                        now()->addDays($days)->endOfDay(),
                        $method
                    );
                }

                break;

            case DateCondition::NEXT_X_WEEKS->value:
                if ($value !== null && is_numeric($value)) {
                    $weeks = (int) $value;
                    $this->applyDateRange(
                        $query,
                        $field,
                        now()->startOfDay(),
                        now()->addWeeks($weeks)->endOfDay(),
                        $method
                    );
                }

                break;

            case DateCondition::NEXT_X_MONTHS->value:
                if ($value !== null && is_numeric($value)) {
                    $months = (int) $value;
                    $this->applyDateRange(
                        $query,
                        $field,
                        now()->startOfDay(),
                        now()->addMonths($months)->endOfDay(),
                        $method
                    );
                }

                break;

            case DateCondition::EQUALS->value:
                if ($value !== null) {
                    $this->applyDateEquals($query, $field, now()->parse($value), $method);
                }

                break;

            case DateCondition::NOT_EQUALS->value:
                if ($value !== null) {
                    $this->applyDateComparison($query, $field, now()->parse($value), '!=', $method);
                }

                break;

            case DateCondition::BEFORE->value:
                if ($value !== null) {
                    $this->applyDateComparison($query, $field, now()->parse($value), '<', $method);
                }

                break;

            case DateCondition::ON_OR_BEFORE->value:
                if ($value !== null) {
                    $this->applyDateComparison($query, $field, now()->parse($value), '<=', $method);
                }

                break;

            case DateCondition::AFTER->value:
                if ($value !== null) {
                    $this->applyDateComparison($query, $field, now()->parse($value), '>', $method);
                }

                break;

            case DateCondition::ON_OR_AFTER->value:
                if ($value !== null) {
                    $this->applyDateComparison($query, $field, now()->parse($value), '>=', $method);
                }

                break;
        }
    }

    private function applyDateEquals(
        Builder | QueryBuilder $query,
        string $field,
        CarbonInterface $date,
        string $method
    ): void {
        $escapedField = SafeIdentifierEscaper::escapeColumnName($field, $query->getConnection()->getName());
        $query->{$method . 'Raw'}("DATE({$escapedField}) = ?", [$date->toDateString()]);
    }

    private function applyDateComparison(
        Builder | QueryBuilder $query,
        string $field,
        CarbonInterface $date,
        string $operator,
        string $method
    ): void {
        $escapedField = SafeIdentifierEscaper::escapeColumnName($field, $query->getConnection()->getName());
        $query->{$method . 'Raw'}("DATE({$escapedField}) {$operator} ?", [$date->toDateString()]);
    }

    private function applyDateRange(
        Builder | QueryBuilder $query,
        string $field,
        CarbonInterface $start,
        CarbonInterface $end,
        string $method
    ): void {
        $escapedField = SafeIdentifierEscaper::escapeColumnName($field, $query->getConnection()->getName());
        $query->{$method . 'Raw'}("DATE({$escapedField}) BETWEEN ? AND ?", [
            $start->toDateString(),
            $end->toDateString(),
        ]);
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

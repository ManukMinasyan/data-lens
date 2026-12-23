<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Table\Strategies;

use Illuminate\Database\Eloquent\Builder;
use Padmission\DataLens\Data\Filters\FieldExpression;
use Padmission\DataLens\Data\Filters\FieldExpressionContent;
use Padmission\DataLens\Data\Filters\FilterExpression;
use Padmission\DataLens\Enums\Conditions\NumberCondition;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Support\Filters\FilterValueResolver;

class NumberFilterStrategy implements FilterStrategyInterface
{
    private const SINGLE_VALUE_OPERATORS = [
        NumberCondition::EQUALS->value,
        NumberCondition::NOT_EQUALS->value,
        NumberCondition::GREATER_THAN->value,
        NumberCondition::GREATER_THAN_OR_EQUAL->value,
        NumberCondition::LESS_THAN->value,
        NumberCondition::LESS_THAN_OR_EQUAL->value,
    ];

    private const RANGE_OPERATORS = [
        NumberCondition::BETWEEN->value,
        NumberCondition::NOT_BETWEEN->value,
    ];

    private const NUMBER_SQL_OPERATORS = [
        NumberCondition::EQUALS->value => '=',
        NumberCondition::NOT_EQUALS->value => '!=',
        NumberCondition::GREATER_THAN->value => '>',
        NumberCondition::GREATER_THAN_OR_EQUAL->value => '>=',
        NumberCondition::LESS_THAN->value => '<',
        NumberCondition::LESS_THAN_OR_EQUAL->value => '<=',
    ];

    /**
     * Apply number filter to the query builder
     */
    public function apply(Builder $query, FilterExpression $filter, string $baseModel): Builder
    {
        if (! $filter instanceof FieldExpression) {
            return $query;
        }

        $field = $filter->data->field;
        $operator = $filter->data->operator;
        $value = $filter->data->value;
        $valueStart = $filter->data->valueStart ?? null;
        $valueEnd = $filter->data->valueEnd ?? null;

        if (in_array($operator, self::SINGLE_VALUE_OPERATORS, true)) {
            return $this->applySingleValueOperator($query, $filter->data, $baseModel, $field, $operator, $value);
        }

        if (in_array($operator, self::RANGE_OPERATORS, true) &&
            ($valueStart === null || $valueStart === '' || $valueEnd === null || $valueEnd === '')) {
            return $query;
        }

        return match ($operator) {
            NumberCondition::BETWEEN->value => $query->whereBetween($field, [$valueStart, $valueEnd]),
            NumberCondition::NOT_BETWEEN->value => $query->whereNotBetween($field, [$valueStart, $valueEnd]),
            NumberCondition::IS_NULL->value => $query->whereNull($field),
            NumberCondition::IS_NOT_NULL->value => $query->whereNotNull($field),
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
        $operand = FilterValueResolver::resolve($data, $literalValue, $baseModel, FilterType::NUMBER);

        if ($operand->isUnresolved()) {
            return $query;
        }

        $sqlOperator = self::NUMBER_SQL_OPERATORS[$operator];

        if ($operand->isColumn()) {
            return $query->whereColumn($field, $sqlOperator, $operand->column);
        }

        if ($operand->value === null || $operand->value === '') {
            return $query;
        }

        return $query->where($field, $sqlOperator, $operand->value);
    }
}

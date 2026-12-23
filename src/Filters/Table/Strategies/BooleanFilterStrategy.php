<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Table\Strategies;

use Illuminate\Database\Eloquent\Builder;
use Padmission\DataLens\Data\Filters\FieldExpression;
use Padmission\DataLens\Data\Filters\FilterExpression;
use Padmission\DataLens\Enums\Conditions\BooleanCondition;

/**
 * IMPORTANT: When adding new operators here, also update:
 * - AggregateFilterStrategy::applyNestedFieldConditionsDirectly()
 * - AggregateFilterStrategy::getSqlOperator()
 *
 * Both filter strategies must support identical operators for consistency.
 */
class BooleanFilterStrategy implements FilterStrategyInterface
{
    /**
     * Apply boolean filter to the query builder
     */
    public function apply(Builder $query, FilterExpression $filter, string $baseModel): Builder
    {
        if (! $filter instanceof FieldExpression) {
            return $query;
        }

        $field = $filter->data->field;
        $operator = $filter->data->operator;

        return match ($operator) {
            BooleanCondition::IS_TRUE->value => $query->where($field, true),
            BooleanCondition::IS_FALSE->value => $query->where($field, false),
            BooleanCondition::IS_NULL->value => $query->whereNull($field),
            BooleanCondition::IS_NOT_NULL->value => $query->whereNotNull($field),
            default => $query
        };
    }
}

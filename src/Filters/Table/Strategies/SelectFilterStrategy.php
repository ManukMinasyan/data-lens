<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Table\Strategies;

use Illuminate\Database\Eloquent\Builder;
use Padmission\DataLens\Data\Filters\FieldExpression;
use Padmission\DataLens\Data\Filters\FilterExpression;
use Padmission\DataLens\Enums\Conditions\SelectCondition;

class SelectFilterStrategy implements FilterStrategyInterface
{
    /**
     * Apply select filter to the query builder
     */
    public function apply(Builder $query, FilterExpression $filter, string $baseModel): Builder
    {
        if (! $filter instanceof FieldExpression) {
            return $query;
        }

        $field = $filter->data->field;
        $operator = $filter->data->operator;
        $value = $filter->data->value ?? $filter->data->select_value ?? null;

        // Convert single value to array for consistency with IN/NOT_IN operators
        if (! is_array($value) && ! is_null($value)) {
            $value = [$value];
        }

        // Don't apply filter if value is empty for operators that require values
        if ((in_array($value, [null, [], [null]], true)) &&
            ! in_array($operator, [SelectCondition::IS_NULL->value, SelectCondition::IS_NOT_NULL->value])) {
            return $query;
        }

        return match ($operator) {
            SelectCondition::IN->value => $query->whereIn($field, $value),
            SelectCondition::NOT_IN->value => $query->whereNotIn($field, $value),
            SelectCondition::IS_NULL->value => $query->whereNull($field),
            SelectCondition::IS_NOT_NULL->value => $query->whereNotNull($field),
            default => $query
        };
    }
}

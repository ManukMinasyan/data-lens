<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Table\Strategies;

use Illuminate\Database\Eloquent\Builder;
use Padmission\DataLens\Data\Filters\FieldExpression;
use Padmission\DataLens\Data\Filters\FilterExpression;
use Padmission\DataLens\Enums\Conditions\TextCondition;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\SqlLike;

/**
 * IMPORTANT: When adding new operators here, also update:
 * - AggregateFilterStrategy::applyNestedFieldConditionsDirectly()
 * - AggregateFilterStrategy::getSqlOperator()
 *
 * Both filter strategies must support identical operators for consistency.
 */
class TextFilterStrategy implements FilterStrategyInterface
{
    /**
     * Apply text filter to the query builder
     */
    public function apply(Builder $query, FilterExpression $filter, string $baseModel): Builder
    {
        if (! $filter instanceof FieldExpression) {
            return $query;
        }

        $field = $filter->data->field;
        $operator = $filter->data->operator;
        $value = $filter->data->value;

        // A host builder resolves virtual columns in where() only, and where() cannot carry an
        // ESCAPE clause portably, so these keep base 3.x LIKE matching with the raw value.
        if (ModelService::isVirtualColumn($field)) {
            $like = fn (string $pattern, bool $negate = false): Builder => $query->where($field, $negate ? 'NOT LIKE' : 'LIKE', $pattern);
            $escapedValue = (string) $value;
        } else {
            $like = fn (string $pattern, bool $negate = false): Builder => SqlLike::apply($query, $field, $pattern, $negate);
            $escapedValue = SqlLike::escape((string) $value);
        }

        return match ($operator) {
            TextCondition::EQUALS->value => $query->where($field, '=', $value),
            TextCondition::NOT_EQUALS->value => $query->where($field, '!=', $value),
            TextCondition::CONTAINS->value => $like("%{$escapedValue}%"),
            TextCondition::NOT_CONTAINS->value => $like("%{$escapedValue}%", negate: true),
            TextCondition::STARTS_WITH->value => $like("{$escapedValue}%"),
            TextCondition::ENDS_WITH->value => $like("%{$escapedValue}"),
            TextCondition::IS_EMPTY->value => $query->where(function ($q) use ($field): void {
                $q->whereNull($field)->orWhere($field, '');
            }),
            TextCondition::IS_NOT_EMPTY->value => $query->where(function ($q) use ($field): void {
                $q->whereNotNull($field)->where($field, '!=', '');
            }),
            default => $query
        };
    }
}

<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Table\Aggregate;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Data\Filters\FieldExpression;
use Padmission\DataLens\Data\Filters\FilterGroupData;
use Padmission\DataLens\Data\Filters\RelationshipExpression;
use Padmission\DataLens\Enums\LogicOperator;
use Padmission\DataLens\Filters\TableRepeater\DataTransformer;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\SchemaColumnInspector;
use Padmission\DataLens\Support\SqlLike;
use Padmission\DataLens\Support\Utils;
use Relaticle\CustomFields\Models\Contracts\HasCustomFields;
use Spatie\LaravelData\DataCollection;

/**
 * Handles applying filters to aggregate queries
 */
class AggregateFilterApplier
{
    /** @var array<string, bool> */
    private array $tableColumns = [];

    /**
     * Apply filters from column data to a query builder
     *
     * @param  Builder|QueryBuilder  $query  The query to apply filters to
     * @param  ColumnData  $columnData  Column data containing filter information
     * @return Builder|QueryBuilder The query with filters applied
     */
    public function applyFilters(Builder | QueryBuilder $query, ColumnData $columnData): Builder | QueryBuilder
    {
        /** @var Collection<int, FilterGroupData> $filterGroups */
        $filterGroups = DataTransformer::transformForDatabase($columnData->settings?->aggregateFilters ?? []);
        $filterGroups = FilterGroupData::collect($filterGroups, Collection::class);

        // If there are no filter groups, return the query as is
        if ($filterGroups->isEmpty()) {
            return $query;
        }

        $qualifyField = $this->topLevelFieldQualifier($query);

        // Get the global logic operator for combining filter groups (default to AND)
        $globalLogicOperator = $columnData->settings?->aggregateFiltersLogicOperator ?? LogicOperator::AND;

        // Apply filter groups with the appropriate global logic operator
        if ($globalLogicOperator === LogicOperator::OR) {
            // For OR logic, we need to use orWhere to join the groups
            return $query->where(function ($globalQuery) use ($filterGroups, $qualifyField) {
                $first = true;

                foreach ($filterGroups as $filterGroup) {
                    // For the first group, use where instead of orWhere
                    if ($first) {
                        $this->applyFilterGroup($globalQuery, $filterGroup, $qualifyField);
                        $first = false;
                    } else {
                        // Clone the query to use with orWhere
                        $globalQuery->orWhere(function ($orQuery) use ($filterGroup, $qualifyField): void {
                            $this->applyFilterGroup($orQuery, $filterGroup, $qualifyField);
                        });
                    }
                }

                return $globalQuery;
            });
        }

        // For AND logic (default), apply filter groups sequentially
        foreach ($filterGroups as $filterGroup) {
            if (! isset($filterGroup->type)) {
                continue;
            }
            if ($filterGroup->type !== 'filter_group') {
                continue;
            }
            $query = $this->applyFilterGroup($query, $filterGroup, $qualifyField);
        }

        return $query;
    }

    /**
     * Apply a filter group (a group of conditions with its own logic operator)
     *
     * @param  Builder|QueryBuilder  $query  The query to apply the filter group to
     * @param  FilterGroupData  $filterGroup  Filter group data
     * @param  Closure(string): string  $qualifyField
     * @return Builder|QueryBuilder The query with the filter group applied
     */
    private function applyFilterGroup($query, FilterGroupData $filterGroup, Closure $qualifyField): Builder | QueryBuilder
    {
        $expressions = $filterGroup->data->expressions->toCollection();

        if ($expressions->isEmpty()) {
            return $query;
        }

        $groupLogicOperator = $filterGroup->data->logic_operator ?? 'and';

        // Apply the filter group with its own logic operator
        return $query->where(function ($groupQuery) use ($expressions, $groupLogicOperator, $qualifyField) {
            if (strtolower((string) $groupLogicOperator) === 'or') {
                // Apply conditions with OR logic
                $first = true;

                foreach ($expressions as $expression) {
                    if ($first) {
                        $this->applyCondition($groupQuery, $expression, $qualifyField);
                        $first = false;
                    } else {
                        $groupQuery->orWhere(function ($orQuery) use ($expression, $qualifyField): void {
                            $this->applyCondition($orQuery, $expression, $qualifyField);
                        });
                    }
                }
            } else {
                // Apply conditions with AND logic (default)
                foreach ($expressions as $expression) {
                    $this->applyCondition($groupQuery, $expression, $qualifyField);
                }
            }

            return $groupQuery;
        });
    }

    /**
     * Apply a single condition based on its type
     *
     * @param  Builder|QueryBuilder  $query  The query to apply the condition to
     * @param  FieldExpression|RelationshipExpression  $condition  Condition data
     * @param  Closure(string): string  $qualifyField
     */
    private function applyCondition($query, FieldExpression | RelationshipExpression $expression, Closure $qualifyField): void
    {
        if ($expression instanceof FieldExpression) {
            $this->applyFieldFilter($query, $expression, qualifyField: $qualifyField);
        } elseif ($expression instanceof RelationshipExpression) {
            $this->applyRelationshipFilter($query, $expression);
        }
    }

    /**
     * Apply a field filter condition
     *
     * @param  Builder|QueryBuilder  $query  The query to apply the filter to
     * @param  FieldExpression  $filter  Field filter data
     * @param  string|null  $tableAlias  Optional table alias for relationship contexts
     * @param  (Closure(string): string)|null  $qualifyField
     */
    private function applyFieldFilter($query, FieldExpression $filter, ?string $tableAlias = null, ?Closure $qualifyField = null): void
    {
        if ($filter->data->field === null || $filter->data->operator === null) {
            return;
        }

        $originalFieldName = $filter->data->field;
        $operator = $filter->data->operator;
        $value = $filter->data->value ?? null;
        $valueStart = $filter->data->value_start ?? 0;
        $valueEnd = $filter->data->value_end ?? 0;

        // Check if this is a custom field
        $isCustomField = ModelService::isCustomField($originalFieldName);

        // If it's a regular field, proceed as before
        if (! $isCustomField) {
            $fieldToUseInQuery = $originalFieldName; // Default to original field name

            // If $tableAlias is not null, it indicates we are operating within a relationship subquery
            if ($tableAlias !== null && ! str_contains($originalFieldName, '.')) {
                $relatedModelTable = $query->getModel()->getTable();
                $fieldToUseInQuery = $relatedModelTable . '.' . $originalFieldName;
            } elseif ($qualifyField instanceof Closure) {
                $fieldToUseInQuery = $qualifyField($originalFieldName);
            }

            $this->applyRegularFieldFilter($query, $fieldToUseInQuery, $operator, $value, $valueStart, $valueEnd);
        } else {
            // Handle custom field filtering
            $this->applyCustomFieldFilter($query, $originalFieldName, $operator, $value, $valueStart, $valueEnd);
        }
    }

    /**
     * @return Closure(string): string
     */
    private function topLevelFieldQualifier(Builder | QueryBuilder $query): Closure
    {
        // Read before any nesting: Eloquent builds each where group from the bare model,
        // which drops a relation's FROM alias (`test_posts as p`, a self-relation's hash).
        $baseQuery = $query instanceof Builder ? $query->getQuery() : $query;
        $connection = $baseQuery->getConnection();

        if (! is_string($baseQuery->from) || ! $connection instanceof Connection) {
            return fn (string $field): string => $field;
        }

        [$table, $alias] = array_pad(preg_split('/\s+as\s+/i', trim($baseQuery->from)) ?: [], 2, null);

        return function (string $field) use ($connection, $table, $alias): string {
            // Already qualified (`subq_related.status`, `pivot.role`) or a JSON path (`meta->x`):
            // neither can match a bare column name, so the lookup would always miss.
            if (str_contains($field, '.') || str_contains($field, '->')) {
                return $field;
            }

            $hasColumn = $this->tableColumns["{$connection->getName()}:{$table}:{$field}"] ??= SchemaColumnInspector::connectionTableHasColumn($connection, $table, $field);

            return $hasColumn ? ($alias ?? $table) . '.' . $field : $field;
        };
    }

    /**
     * Apply filter for a regular database field
     *
     * @param  Builder|QueryBuilder  $query  The query to apply the filter to
     * @param  string  $field  The field name to use in the query
     * @param  string  $operator  The comparison operator
     * @param  mixed  $value  The value to compare against
     * @param  mixed  $valueStart  Start value for between operations
     * @param  mixed  $valueEnd  End value for between operations
     */
    private function applyRegularFieldFilter($query, string $field, string $operator, mixed $value, mixed $valueStart, mixed $valueEnd): void
    {
        $this->applyOperator($query, $field, $operator, $value, $valueStart, $valueEnd);
    }

    /**
     * Apply filter for a custom field
     *
     * @param  Builder|QueryBuilder  $query  The query to apply the filter to
     * @param  string  $fieldName  The original field name (with custom_fields:: prefix)
     * @param  string  $operator  The comparison operator
     * @param  mixed  $value  The value to compare against
     * @param  mixed  $valueStart  Start value for between operations
     * @param  mixed  $valueEnd  End value for between operations
     */
    private function applyCustomFieldFilter($query, string $fieldName, string $operator, mixed $value, mixed $valueStart, mixed $valueEnd): void
    {
        // Check if custom fields integration is enabled
        if (! Utils::integrationCustomFieldsEnabled() ||
            ! interface_exists(HasCustomFields::class)) {
            return;
        }

        // Check if we have a valid query with a model that supports custom fields
        if (! ($query instanceof Builder) ||
            ! is_a($query->getModel(), 'Relaticle\CustomFields\Models\Contracts\HasCustomFields')) {
            return;
        }

        $model = $query->getModel();

        // Get the custom field using ModelService
        $customField = ModelService::getCustomField($model, $fieldName);

        // If custom field doesn't exist, return early
        if ($customField === null) {
            return;
        }

        // Every field row sharing this code: sibling rows from cloned form
        // versions store a matching record's value under a different id.
        $customFieldIds = ModelService::getCustomFieldIds($model, $fieldName);

        // Get table names from config
        $customFieldValuesTable = Config::get('custom-fields.table_names.custom_field_values', 'custom_field_values');

        // Get the appropriate value column for this field type
        $valueColumn = $customField->getValueColumn();
        $qualifiedValueColumn = $customFieldValuesTable . '.' . $valueColumn;

        // Common filtering logic for all custom field types
        $query->whereHas('customFieldValues', function ($customFieldsQuery) use (
            $customField,
            $customFieldIds,
            $qualifiedValueColumn,
            $operator,
            $value,
            $valueStart,
            $valueEnd,
            $customFieldValuesTable
        ): void {
            // Filter by every sibling custom field ID with qualified table name
            $customFieldsQuery->whereIn($customFieldValuesTable . '.custom_field_id', $customFieldIds);

            // Special handling for optionable fields (select, multi-select, etc.)
            if ($customField->type->isOptionable() && in_array($operator, ['equals', 'not_equals', 'in', 'not_in'])) {
                $customFieldOptionsTable = Config::get('custom-fields.table_names.custom_field_options', 'custom_field_options');

                // Join with options table to enable filtering by option name
                $customFieldsQuery->leftJoin(
                    $customFieldOptionsTable,
                    $qualifiedValueColumn,
                    '=',
                    $customFieldOptionsTable . '.id'
                );

                // If value is a string (option name), filter by name instead of ID
                if ((! is_array($value) && ! is_numeric($value)) ||
                    (is_array($value) && $value !== [] && ! is_numeric(array_values($value)[0]))) {
                    $columnToFilter = $customFieldOptionsTable . '.name';
                } else {
                    $columnToFilter = $qualifiedValueColumn;
                }

                // Apply the appropriate operator
                $this->applyOperator($customFieldsQuery, $columnToFilter, $operator, $value);
            } else {
                // Standard filtering for all other cases
                $this->applyOperator($customFieldsQuery, $qualifiedValueColumn, $operator, $value, $valueStart, $valueEnd);
            }
        });
    }

    /**
     * Apply a relationship filter condition
     *
     * @param  Builder|QueryBuilder  $query  The query to apply the filter to
     */
    private function applyRelationshipFilter($query, RelationshipExpression $expression): void
    {
        if (! property_exists($expression->data, 'condition_type') || $expression->data->condition_type === null || ! isset($expression->data->fields)) {
            return;
        }

        $type = $expression->data->condition_type;
        $fields = $expression->data->fields;
        $nestedRelationship = $expression->data->relationship ?? '';

        // Handle multi-level relationship path
        if ($nestedRelationship === '' || $nestedRelationship === '0') {
            $nestedRelationship = $this->buildNestedRelationshipPath($expression);
        }

        if ($nestedRelationship === '' || $nestedRelationship === '0' || $fields === []) {
            return;
        }

        // Apply relationship filter for query builder
        if ($type === 'has') {
            $this->applyHasRelationship($query, $nestedRelationship, $fields);
        } else {
            $this->applyDoesntHaveRelationship($query, $nestedRelationship, $fields);
        }
    }

    /**
     * Build a nested relationship path from parent/child relationships
     *
     * @param  RelationshipExpression  $expression  The relationship expression
     * @return string The dot-notation relationship path
     */
    private function buildNestedRelationshipPath(RelationshipExpression $expression): string
    {
        $parentRelationship = $expression->data->parent_relationship ?? null;
        $childRelationship = $expression->data->child_relationship ?? null;
        $thirdLevelRelationship = $expression->data->third_level_relationship ?? null;

        if (in_array($parentRelationship, [null, '', '0'], true)) {
            return '';
        }

        $path = $parentRelationship;

        if (! in_array($childRelationship, [null, '', '0'], true)) {
            $path .= '.' . $childRelationship;

            if (! in_array($thirdLevelRelationship, [null, '', '0'], true)) {
                $path .= '.' . $thirdLevelRelationship;
            }
        }

        return $path;
    }

    /**
     * Apply a "has" relationship filter to a query builder
     *
     * @param  Builder|QueryBuilder  $query  The query to apply the filter to
     * @param  string  $relationship  Relationship path
     * @param  array<FieldExpression>  $fields  Field conditions
     */
    private function applyHasRelationship($query, string $relationship, DataCollection $fields): void
    {
        $fields = $fields->toArray();
        // Handle relationship filtering
        $relationshipParts = explode('.', $relationship);
        $relationshipTable = end($relationshipParts);

        $query->whereHas($relationship, function ($relationQuery) use ($fields, $relationshipTable): void {
            foreach ($fields as $field) {
                if ($field instanceof FieldExpression) {
                    $this->applyFieldFilter($relationQuery, $field, $relationshipTable);
                }
            }
        });
    }

    /**
     * Apply a "doesn't have" relationship filter to a query builder
     *
     * @param  Builder|QueryBuilder  $query  The query to apply the filter to
     * @param  string  $relationship  Relationship path
     * @param  array<FieldExpression>  $fields  Field conditions
     */
    private function applyDoesntHaveRelationship($query, string $relationship, array $fields): void
    {
        // Handle relationship filtering
        $relationshipParts = explode('.', $relationship);
        $relationshipTable = end($relationshipParts);

        $query->whereDoesntHave($relationship, function ($relationQuery) use ($fields, $relationshipTable): void {
            foreach ($fields as $field) {
                if ($field instanceof FieldExpression) {
                    $this->applyFieldFilter($relationQuery, $field, $relationshipTable);
                }
            }
        });
    }

    /**
     * Apply an operator to a field with the given values
     *
     * @param  Builder|QueryBuilder  $query  The query to apply the filter to
     * @param  string  $field  The field to filter on
     * @param  string  $operator  The comparison operator
     * @param  mixed  $value  The value to compare against
     * @param  mixed  $valueStart  Start value for between operations
     * @param  mixed  $valueEnd  End value for between operations
     */
    private function applyOperator($query, string $field, string $operator, mixed $value, mixed $valueStart = 0, mixed $valueEnd = 0): void
    {
        match ($operator) {
            'equals' => $query->where($field, '=', $value),
            'not_equals' => $query->where($field, '!=', $value),
            'contains' => SqlLike::apply($query, $field, '%' . SqlLike::escape((string) $value) . '%'),
            'begins_with' => SqlLike::apply($query, $field, SqlLike::escape((string) $value) . '%'),
            'ends_with' => SqlLike::apply($query, $field, '%' . SqlLike::escape((string) $value)),
            'greater_than' => $query->where($field, '>', $value ?? 0),
            'less_than' => $query->where($field, '<', $value ?? 0),
            'greater_than_or_equal' => $query->where($field, '>=', $value ?? 0),
            'less_than_or_equal' => $query->where($field, '<=', $value ?? 0),
            'between' => $query->whereBetween($field, [$valueStart, $valueEnd]),
            'not_between' => $query->whereNotBetween($field, [$valueStart, $valueEnd]),
            'is_null' => $query->whereNull($field),
            'is_not_null' => $query->whereNotNull($field),
            'in' => is_array($value) ? $query->whereIn($field, $value) : null,
            'not_in' => is_array($value) ? $query->whereNotIn($field, $value) : null,

            // Date operators
            'before' => $value ? $query->whereDate($field, '<', now()->parse($value)) : null,
            'after' => $value ? $query->whereDate($field, '>', now()->parse($value)) : null,
            'today' => $query->whereDate($field, today()),
            'yesterday' => $query->whereDate($field, now()->yesterday()),
            'this_week' => $query->whereBetween($field, [
                now()->startOfWeek(),
                now()->endOfWeek(),
            ]),
            'last_week' => $query->whereBetween($field, [
                now()->subWeek()->startOfWeek(),
                now()->subWeek()->endOfWeek(),
            ]),
            'this_month' => $query->whereBetween($field, [
                now()->startOfMonth(),
                now()->endOfMonth(),
            ]),
            'last_month' => $query->whereBetween($field, [
                now()->subMonthNoOverflow()->startOfMonth(),
                now()->subMonthNoOverflow()->endOfMonth(),
            ]),
            'this_year' => $query->whereBetween($field, [
                now()->startOfYear(),
                now()->endOfYear(),
            ]),
            'last_year' => $query->whereBetween($field, [
                now()->subYear()->startOfYear(),
                now()->subYear()->endOfYear(),
            ]),

            default => null,
        };
    }
}

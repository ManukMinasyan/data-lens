<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Table\Strategies;

use ArrayObject;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Str;
use Padmission\DataLens\Data\Filters\FieldExpression;
use Padmission\DataLens\Data\Filters\FilterExpression;
use Padmission\DataLens\Enums\Conditions\BooleanCondition;
use Padmission\DataLens\Enums\Conditions\DateCondition;
use Padmission\DataLens\Enums\Conditions\NumberCondition;
use Padmission\DataLens\Enums\Conditions\SelectCondition;
use Padmission\DataLens\Enums\Conditions\TextCondition;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Services\CustomFieldOptionsService;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\Filters\CustomFieldFilterTypes;
use Padmission\DataLens\Support\SqlLike;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Support\Utils;
use Relaticle\CustomFields\Models\CustomField;

class CustomFieldFilterStrategy implements FilterStrategyInterface
{
    /**
     * Container key for the per-request cache of custom field rows.
     */
    public const string FIELD_ROWS_CACHE = 'data-lens.custom-field-filter-rows';

    /**
     * Apply filtering for custom fields
     *
     * @param  Builder  $query  Database query builder
     * @param  FilterExpression  $filter  The filter expression to apply
     * @param  string  $baseModel  The base model class name
     * @return Builder Modified query builder
     */
    public function apply(Builder $query, FilterExpression $filter, string $baseModel): Builder
    {
        // Check if custom fields integration is enabled
        if (! Utils::integrationCustomFieldsEnabled()) {
            return $query;
        }

        // Only handle field expressions that are custom fields
        if (! $filter instanceof FieldExpression || ! ModelService::isCustomField($filter->data->field)) {
            return $query;
        }

        return $this->processCustomFieldFilter($query, $filter, $baseModel);
    }

    /**
     * Process custom field filtering with relationship handling
     */
    protected function processCustomFieldFilter(Builder $query, FieldExpression $filter, string $baseModel): Builder
    {
        $field = $filter->data->field;

        // Parse the field to extract the relationship path if it exists
        [$relationPath, $fieldName] = $this->parseCustomFieldPath($field);

        // If we have a relationship path, apply the filter via the relationship
        if ($relationPath) {
            return $this->applyRelationshipFilter($query, $relationPath, $fieldName, $filter, $baseModel);
        }

        // Direct filtering on the model
        return $this->applyCustomFieldFilter($query, $filter, $baseModel);
    }

    /**
     * Parse a custom field path to extract relationship and field parts
     *
     * @param  string  $field  The full field path
     * @return array [relationPath, fieldName]
     */
    protected function parseCustomFieldPath(string $field): array
    {
        // Normalize field name to handle both '::' and '__' formats for backward compatibility
        $normalizedField = ModelService::normalizeCustomFieldName($field);

        $relationPath = null;
        $fieldName = $normalizedField;

        // Check for table-qualified fields (e.g., members.custom_fields::external_id)
        if (str_contains($normalizedField, '.')) {
            // Extract relationship path and field name
            $parts = explode('.', $normalizedField);
            $fieldName = array_pop($parts);
            $relationPath = implode('.', $parts);

            // If the table name contains custom_fields:: pattern, we need to fix that
            if (str_contains($relationPath, 'custom_fields::')) {
                // This means the entire field is a custom field with table prefix
                $fieldName = $normalizedField;
                $relationPath = null;
            } elseif (! ModelService::isCustomField($fieldName)) {
                // Keep relationship path as null to indicate this path should be skipped
                $relationPath = null;
                $fieldName = null;
            }
        }

        return [$relationPath, $fieldName];
    }

    /**
     * Apply filter through a relationship
     */
    protected function applyRelationshipFilter(
        Builder $query,
        string $relationPath,
        string $fieldName,
        FieldExpression $filter,
        string $baseModel
    ): Builder {
        // Extract the relationship name (first segment before any subsequent dots)
        $relationSegments = explode('.', $relationPath);
        $relationship = $relationSegments[0];

        // Get the related model class
        $relatedModelClass = ModelService::getClassFromRelationship($baseModel, $relationship);
        if (in_array($relatedModelClass, [null, '', '0'], true)) {
            return $query; // Relationship not found
        }

        $relatedModel = App::make($relatedModelClass);

        // Apply filtering through a whereHas on the relationship
        return $query->whereHas($relationship, function (Builder $relatedQuery) use ($fieldName, $relatedModel, $filter): Builder {
            // Create a new filter with just the field name part
            $newFilter = clone $filter;
            $newFilter->data->field = $fieldName;

            // Recursively apply the filter on the related model
            return $this->applyCustomFieldFilter($relatedQuery, $newFilter, $relatedModel::class);
        });
    }

    /**
     * Apply the actual custom field filtering on a model
     */
    protected function applyCustomFieldFilter(Builder $query, FieldExpression $filter, string $modelClass): Builder
    {
        if (! Utils::integrationCustomFieldsEnabled() || ! class_exists(CustomField::class)) {
            return $query;
        }

        // Extract the custom field code from the field name
        $fieldCode = $this->extractCustomFieldCode($filter->data->field);

        ['field' => $customField, 'ids' => $customFieldIds] = self::customFieldRows($modelClass, $fieldCode, (string) TenantResolver::getTenantId());

        if (! $customField instanceof CustomField) {
            return $query;
        }

        // Get operator and values
        $operator = $filter->data->operator;
        $value = $filter->data->value ?? null;

        // Determine the value column based on custom field type
        $valueColumn = $customField->getValueColumn();

        // Optionable fields store the selected custom_field_options row's id,
        // not the option's name — and sibling field rows each carry their own
        // options table rows, even for the same real-world choice. The value
        // column widening above isn't enough on its own: without also
        // expanding the selected id(s) to every sibling option id sharing
        // that name, whereIn($valueColumn, $value) still only ever matches
        // the one sibling row the selected id happened to come from.
        if ($customField->isChoiceField() && in_array($operator, [SelectCondition::IN->value, SelectCondition::NOT_IN->value], true)) {
            $selectedIds = is_array($value) ? $value : [$value];
            $value = CustomFieldOptionsService::expandOptionIdsAcrossSiblings($customFieldIds, $selectedIds);
        }

        $type = CustomFieldFilterTypes::filterType(CustomFieldFilterTypes::typeOf($customField));
        $typedFilter = $this->typedStrategyHandles($type, $operator)
            ? $this->valueColumnFilter($filter, $valueColumn, $value)
            : null;

        return $query->whereHas('customFieldValues', function (Builder $query) use ($customFieldIds, $operator, $value, $valueColumn, $type, $typedFilter, $modelClass): void {
            $query->whereIn('custom_field_id', $customFieldIds);

            if ($typedFilter instanceof FieldExpression) {
                $this->typedStrategy($type)->apply($query, $typedFilter, $modelClass);

                return;
            }

            $this->applyOperatorCondition($query, $operator, $valueColumn, $value);
        });
    }

    /**
     * The field's definition and every field row sharing its code: sibling rows
     * from cloned form versions store a matching record's value under a
     * different custom_field_id. Loaded once per request (or queued job) for
     * each tenant, because a table request applies its filters more than once
     * (count and page) and Livewire re-runs them on every sort, page and poll.
     * The cache is a scoped binding, so Laravel drops it between queued jobs
     * and Octane requests, unlike once().
     *
     * @param  class-string  $modelClass
     * @return array{field: ?CustomField, ids: list<int|string>}
     */
    protected static function customFieldRows(string $modelClass, string $fieldCode, string $tenantId): array
    {
        /** @var ArrayObject<string, array{field: ?CustomField, ids: list<int|string>}> $cache */
        $cache = App::make(self::FIELD_ROWS_CACHE);

        return $cache[$tenantId . '|' . $modelClass . '|' . $fieldCode] ??= self::loadCustomFieldRows($modelClass, $fieldCode);
    }

    /**
     * @param  class-string  $modelClass
     * @return array{field: ?CustomField, ids: list<int|string>}
     */
    private static function loadCustomFieldRows(string $modelClass, string $fieldCode): array
    {
        $rows = App::make($modelClass)->customFields()->where('code', $fieldCode)->get();
        $field = $rows->first();

        return [
            'field' => $field instanceof CustomField ? $field : null,
            'ids' => array_values(array_filter($rows->modelKeys(), fn (mixed $id): bool => is_int($id) || is_string($id))),
        ];
    }

    /**
     * Whether the column strategy for the field's type applies this operator.
     * Operators are matched by name alone otherwise, and several names are
     * shared between types ("equals", "between"), so a date-time "equals" ran
     * as a text comparison, and "on or before", "in the last", ranges and
     * "doesn't contain" fell through to an exact match. Anything the type's
     * strategy doesn't know keeps the old behaviour, so saved reports with
     * unusual combinations don't change.
     */
    protected function typedStrategyHandles(FilterType $type, string $operator): bool
    {
        return array_key_exists($operator, $type->getConditions())
            || ($type === FilterType::DATE && DateCondition::tryFrom($operator) instanceof DateCondition);
    }

    protected function typedStrategy(FilterType $type): FilterStrategyInterface
    {
        return match ($type) {
            FilterType::DATE => new DateFilterStrategy,
            FilterType::NUMBER => new NumberFilterStrategy,
            FilterType::BOOLEAN => new BooleanFilterStrategy,
            FilterType::SELECT => new SelectFilterStrategy,
            default => new TextFilterStrategy,
        };
    }

    /**
     * The condition rewritten against the value column. Comparing to another
     * field isn't possible from inside the value subquery, so that source is
     * dropped, as it always was.
     */
    protected function valueColumnFilter(FieldExpression $filter, string $valueColumn, mixed $value): FieldExpression
    {
        $data = clone $filter->data;
        $data->field = $valueColumn;
        $data->value = $value;

        if ($data->valueSource === 'field') {
            $data->valueSource = null;
            $data->valueField = null;
        }

        return new FieldExpression($filter->type, $data, $filter->id);
    }

    /**
     * Extract the custom field code from a field name, handling table prefixes
     */
    protected function extractCustomFieldCode(string $fieldName): string
    {
        // Normalize field name to handle both '::' and '__' formats for backward compatibility
        $normalizedName = ModelService::normalizeCustomFieldName($fieldName);

        // Handle cases where the field might have a table prefix
        $customFieldPart = $normalizedName;

        // If there's a dot, we need to take only what's after the last dot
        if (str_contains($normalizedName, '.')) {
            // Get the last part after the dot
            $parts = explode('.', $normalizedName);
            $lastPart = end($parts);

            // If the last part is a custom field, use that
            if (str_starts_with($lastPart, 'custom_fields::')) {
                $customFieldPart = $lastPart;
            }
        }

        // Extract the code part after the custom_fields:: prefix
        return Str::of($customFieldPart)
            ->after('custom_fields::')
            ->toString();
    }

    /**
     * Apply the appropriate condition based on the operator
     */
    protected function applyOperatorCondition(Builder $query, string $operator, string $valueColumn, mixed $value): void
    {
        // Apply text conditions
        if ($this->isTextCondition($operator)) {
            $this->applyTextCondition($query, $operator, $valueColumn, $value);

            return;
        }

        // Apply numeric conditions
        if ($this->isNumberCondition($operator)) {
            $this->applyNumberCondition($query, $operator, $valueColumn, $value);

            return;
        }

        // Apply boolean conditions
        if ($this->isBooleanCondition($operator)) {
            $this->applyBooleanCondition($query, $operator, $valueColumn);

            return;
        }

        // Apply select/multi-select conditions
        if ($this->isSelectCondition($operator)) {
            $this->applySelectCondition($query, $operator, $valueColumn, $value);

            return;
        }

        // Apply date conditions
        if ($this->isDateCondition($operator)) {
            $this->applyDateCondition($query, $operator, $valueColumn, $value);

            return;
        }

        // Fallback for any other condition - simple equals
        $query->where($valueColumn, $value);
    }

    /**
     * Check if operator is a text condition
     */
    protected function isTextCondition(string $operator): bool
    {
        return in_array($operator, [
            TextCondition::EQUALS->value,
            TextCondition::NOT_EQUALS->value,
            TextCondition::CONTAINS->value,
            TextCondition::STARTS_WITH->value,
            TextCondition::ENDS_WITH->value,
            TextCondition::IS_EMPTY->value,
            TextCondition::IS_NOT_EMPTY->value,
        ]);
    }

    /**
     * Apply text condition to query
     */
    protected function applyTextCondition(Builder $query, string $operator, string $valueColumn, mixed $value): void
    {
        switch ($operator) {
            case TextCondition::EQUALS->value:
                $query->where($valueColumn, $value);

                break;
            case TextCondition::NOT_EQUALS->value:
                $query->where($valueColumn, '!=', $value);

                break;
            case TextCondition::CONTAINS->value:
                SqlLike::apply($query, $valueColumn, '%' . SqlLike::escape((string) $value) . '%');

                break;
            case TextCondition::STARTS_WITH->value:
                SqlLike::apply($query, $valueColumn, SqlLike::escape((string) $value) . '%');

                break;
            case TextCondition::ENDS_WITH->value:
                SqlLike::apply($query, $valueColumn, '%' . SqlLike::escape((string) $value));

                break;
            case TextCondition::IS_EMPTY->value:
                $query->where(function ($q) use ($valueColumn): void {
                    $q->whereNull($valueColumn)->orWhere($valueColumn, '');
                });

                break;
            case TextCondition::IS_NOT_EMPTY->value:
                $query->where(function ($q) use ($valueColumn): void {
                    $q->whereNotNull($valueColumn)->where($valueColumn, '!=', '');
                });

                break;
        }
    }

    /**
     * Check if operator is a number condition
     */
    protected function isNumberCondition(string $operator): bool
    {
        return in_array($operator, [
            NumberCondition::EQUALS->value,
            NumberCondition::NOT_EQUALS->value,
            NumberCondition::GREATER_THAN->value,
            NumberCondition::LESS_THAN->value,
            NumberCondition::GREATER_THAN_OR_EQUAL->value,
            NumberCondition::LESS_THAN_OR_EQUAL->value,
            NumberCondition::IS_NULL->value,
            NumberCondition::IS_NOT_NULL->value,
        ]);
    }

    /**
     * Apply number condition to query
     */
    protected function applyNumberCondition(Builder $query, string $operator, string $valueColumn, mixed $value): void
    {
        switch ($operator) {
            case NumberCondition::EQUALS->value:
                $query->where($valueColumn, $value);

                break;
            case NumberCondition::NOT_EQUALS->value:
                $query->where($valueColumn, '!=', $value);

                break;
            case NumberCondition::GREATER_THAN->value:
                $query->where($valueColumn, '>', $value);

                break;
            case NumberCondition::LESS_THAN->value:
                $query->where($valueColumn, '<', $value);

                break;
            case NumberCondition::GREATER_THAN_OR_EQUAL->value:
                $query->where($valueColumn, '>=', $value);

                break;
            case NumberCondition::LESS_THAN_OR_EQUAL->value:
                $query->where($valueColumn, '<=', $value);

                break;
            case NumberCondition::IS_NULL->value:
                $query->whereNull($valueColumn);

                break;
            case NumberCondition::IS_NOT_NULL->value:
                $query->whereNotNull($valueColumn);

                break;
        }
    }

    /**
     * Check if operator is a boolean condition
     */
    protected function isBooleanCondition(string $operator): bool
    {
        return in_array($operator, [
            BooleanCondition::IS_TRUE->value,
            BooleanCondition::IS_FALSE->value,
            BooleanCondition::IS_NULL->value,
            BooleanCondition::IS_NOT_NULL->value,
        ]);
    }

    /**
     * Apply boolean condition to query
     */
    protected function applyBooleanCondition(Builder $query, string $operator, string $valueColumn): void
    {
        switch ($operator) {
            case BooleanCondition::IS_TRUE->value:
                $query->where($valueColumn, true);

                break;
            case BooleanCondition::IS_FALSE->value:
                $query->where($valueColumn, false);

                break;
            case BooleanCondition::IS_NULL->value:
                $query->whereNull($valueColumn);

                break;
            case BooleanCondition::IS_NOT_NULL->value:
                $query->whereNotNull($valueColumn);

                break;
        }
    }

    /**
     * Check if operator is a select condition
     */
    protected function isSelectCondition(string $operator): bool
    {
        return in_array($operator, [
            SelectCondition::IN->value,
            SelectCondition::NOT_IN->value,
            SelectCondition::IS_NULL->value,
            SelectCondition::IS_NOT_NULL->value,
        ]);
    }

    /**
     * Apply select condition to query
     */
    protected function applySelectCondition(Builder $query, string $operator, string $valueColumn, mixed $value): void
    {
        switch ($operator) {
            case SelectCondition::IN->value:
                $query->whereIn($valueColumn, is_array($value) ? $value : [$value]);

                break;
            case SelectCondition::NOT_IN->value:
                $query->whereNotIn($valueColumn, is_array($value) ? $value : [$value]);

                break;
            case SelectCondition::IS_NULL->value:
                $query->whereNull($valueColumn);

                break;
            case SelectCondition::IS_NOT_NULL->value:
                $query->whereNotNull($valueColumn);

                break;
        }
    }

    /**
     * Check if operator is a date condition
     */
    protected function isDateCondition(string $operator): bool
    {
        return in_array($operator, [
            DateCondition::EQUALS->value,
            DateCondition::NOT_EQUALS->value,
            DateCondition::BEFORE->value,
            DateCondition::AFTER->value,
            DateCondition::BETWEEN->value,
            DateCondition::NOT_BETWEEN->value,
            DateCondition::IS_NULL->value,
            DateCondition::IS_NOT_NULL->value,
            DateCondition::TODAY->value,
            DateCondition::YESTERDAY->value,
            DateCondition::THIS_WEEK->value,
            DateCondition::LAST_WEEK->value,
            DateCondition::THIS_MONTH->value,
            DateCondition::LAST_MONTH->value,
            DateCondition::THIS_YEAR->value,
            DateCondition::LAST_YEAR->value,
        ]);
    }

    /**
     * Apply date condition to query
     */
    protected function applyDateCondition(Builder $query, string $operator, string $valueColumn, mixed $value): void
    {
        // For dynamic date conditions, we'll handle them separately
        if (in_array($operator, [
            DateCondition::TODAY->value,
            DateCondition::YESTERDAY->value,
            DateCondition::THIS_WEEK->value,
            DateCondition::LAST_WEEK->value,
            DateCondition::THIS_MONTH->value,
            DateCondition::LAST_MONTH->value,
            DateCondition::THIS_YEAR->value,
            DateCondition::LAST_YEAR->value,
        ])) {
            $this->applyDynamicDateCondition($query, $operator, $valueColumn);

            return;
        }

        // For standard comparisons
        switch ($operator) {
            case DateCondition::EQUALS->value:
                $query->whereDate($valueColumn, $value);

                break;
            case DateCondition::NOT_EQUALS->value:
                $query->whereDate($valueColumn, '!=', $value);

                break;
            case DateCondition::AFTER->value:
                $query->whereDate($valueColumn, '>', $value);

                break;
            case DateCondition::BEFORE->value:
                $query->whereDate($valueColumn, '<', $value);

                break;
            case DateCondition::BETWEEN->value:
                if (is_array($value) && count($value) >= 2) {
                    $query->whereBetween($valueColumn, [$value[0], $value[1]]);
                }

                break;
            case DateCondition::NOT_BETWEEN->value:
                if (is_array($value) && count($value) >= 2) {
                    $query->whereNotBetween($valueColumn, [$value[0], $value[1]]);
                }

                break;
            case DateCondition::IS_NULL->value:
                $query->whereNull($valueColumn);

                break;
            case DateCondition::IS_NOT_NULL->value:
                $query->whereNotNull($valueColumn);

                break;
        }
    }

    /**
     * Apply dynamic date conditions like today, this week, etc.
     */
    protected function applyDynamicDateCondition(Builder $query, string $operator, string $valueColumn): void
    {
        switch ($operator) {
            case DateCondition::TODAY->value:
                $query->whereDate($valueColumn, today());

                break;
            case DateCondition::YESTERDAY->value:
                $query->whereDate($valueColumn, now()->yesterday());

                break;
            case DateCondition::THIS_WEEK->value:
                $query->whereBetween($valueColumn, [
                    now()->startOfWeek(),
                    now()->endOfWeek(),
                ]);

                break;
            case DateCondition::LAST_WEEK->value:
                $query->whereBetween($valueColumn, [
                    now()->subWeek()->startOfWeek(),
                    now()->subWeek()->endOfWeek(),
                ]);

                break;
            case DateCondition::THIS_MONTH->value:
                $query->whereBetween($valueColumn, [
                    now()->startOfMonth(),
                    now()->endOfMonth(),
                ]);

                break;
            case DateCondition::LAST_MONTH->value:
                $query->whereBetween($valueColumn, [
                    now()->subMonthNoOverflow()->startOfMonth(),
                    now()->subMonthNoOverflow()->endOfMonth(),
                ]);

                break;
            case DateCondition::THIS_YEAR->value:
                $query->whereBetween($valueColumn, [
                    now()->startOfYear(),
                    now()->endOfYear(),
                ]);

                break;
            case DateCondition::LAST_YEAR->value:
                $query->whereBetween($valueColumn, [
                    now()->subYear()->startOfYear(),
                    now()->subYear()->endOfYear(),
                ]);

                break;
        }
    }
}

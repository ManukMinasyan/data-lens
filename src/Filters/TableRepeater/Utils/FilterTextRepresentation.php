<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\TableRepeater\Utils;

use DateTime;
use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\Conditions\BooleanCondition;
use Padmission\DataLens\Enums\Conditions\DateCondition;
use Padmission\DataLens\Enums\Conditions\NumberCondition;
use Padmission\DataLens\Enums\Conditions\SelectCondition;
use Padmission\DataLens\Enums\Conditions\TextCondition;
use Padmission\DataLens\Enums\DateTimeUnit;
use Padmission\DataLens\Services\EnumService;
use Padmission\DataLens\Services\ModelService;
use ReflectionEnum;
use ReflectionNamedType;

class FilterTextRepresentation
{
    private const VALUELESS_OPERATORS = [
        BooleanCondition::IS_TRUE->value,
        BooleanCondition::IS_FALSE->value,
        BooleanCondition::IS_NULL->value,
        BooleanCondition::IS_NOT_NULL->value,
        TextCondition::IS_EMPTY->value,
        TextCondition::IS_NOT_EMPTY->value,
        DateCondition::TODAY->value,
        DateCondition::YESTERDAY->value,
        DateCondition::THIS_WEEK->value,
        DateCondition::LAST_WEEK->value,
        DateCondition::THIS_MONTH->value,
        DateCondition::LAST_MONTH->value,
        DateCondition::THIS_YEAR->value,
        DateCondition::LAST_YEAR->value,
        DateCondition::IS_NULL->value,
        DateCondition::IS_NOT_NULL->value,
        NumberCondition::IS_NULL->value,
        NumberCondition::IS_NOT_NULL->value,
        SelectCondition::IS_NULL->value,
        SelectCondition::IS_NOT_NULL->value,
    ];

    public static function forFilterGroup(array $filterGroup, ?string $model = null): string
    {
        $expressions = $filterGroup['data']['expressions'] ?? [];

        if (empty($expressions)) {
            return __('data-lens::data-lens.filters.no_conditions');
        }

        $expressions = self::normalizeExpressions($expressions);

        if (count($expressions) === 1) {
            return self::forExpression($expressions[0], $model);
        }

        return self::buildGroupText($expressions, $filterGroup, $model);
    }

    public static function forExpression(array $expression, ?string $model = null): string
    {
        $type = $expression['type'] ?? '';
        $data = $expression['data'] ?? [];

        if (is_object($data) && method_exists($data, 'toArray')) {
            $data = $data->toArray();
        }

        return match ($type) {
            'field_expression' => self::forFieldExpression($data, $model),
            'relationship_expression' => self::forRelationshipExpression($data, $model),
            'aggregate_expression' => self::forAggregateExpression($data),
            default => '?',
        };
    }

    private static function forFieldExpression(array $data, ?string $model = null): string
    {
        $field = $data['field'] ?? '';
        $operator = $data['operator'] ?? '';
        $value = $data['value'] ?? $data['value_start'] ?? null;
        $valueEnd = $data['value_end'] ?? null;
        $dateUnit = $data['date_unit'] ?? null;

        if (empty($field)) {
            return 'Incomplete condition';
        }

        $fieldLabel = self::humanize($field);

        if (self::isValuelessOperator($operator)) {
            $displayOp = self::formatValuelessOperator($operator);

            return "{$fieldLabel} {$displayOp}";
        }

        if (self::isRelativeDateOperator($operator)) {
            $displayOp = self::formatRelativeDateOperator($operator, $value, $dateUnit);

            return "{$fieldLabel} {$displayOp}";
        }

        $op = self::formatOperator($operator);
        $val = self::sourceValueText($data) ?? self::formatValue($value, $valueEnd, $operator, $model, $field);

        return "{$fieldLabel} {$op} {$val}";
    }

    /**
     * Render the comparison target for a non-literal value source (field-to-field
     * or a registered dynamic value). Returns null for the literal source so the
     * caller falls back to its usual value formatter.
     */
    private static function sourceValueText(array $data): ?string
    {
        $source = $data['value_source'] ?? null;

        if ($source === 'field') {
            $column = $data['value_field'] ?? '';

            return $column === '' ? 'empty' : self::humanize($column);
        }

        if ($source === 'dynamic') {
            $name = $data['value_dynamic'] ?? '';
            if ($name === '') {
                return 'empty';
            }

            return DataLens::getFilterValue($name)?->getLabel() ?? self::humanize($name);
        }

        return null;
    }

    private static function forRelationshipExpression(array $data, ?string $model = null): string
    {
        $relationships = self::extractRelationshipChain($data);
        if ($relationships === []) {
            return 'Incomplete relationship';
        }

        return self::buildRelationshipExpressionText($data, $relationships, $model);
    }

    private static function extractRelationshipChain(array $data): array
    {
        return array_filter([
            $data['parent_relationship'] ?? null,
            $data['child_relationship'] ?? null,
            $data['third_level_relationship'] ?? null,
        ]);
    }

    private static function buildRelationshipExpressionText(array $data, array $relationships, ?string $model): string
    {
        $chain = implode(' → ', array_map(self::humanize(...), $relationships));
        $type = ($data['type'] ?? 'has') === 'has' ? 'Has' : "Doesn't have";
        $relatedModel = self::getRelatedModel($model, $relationships);
        $conditions = $data['conditions'] ?? $data['fields'] ?? [];

        if (! empty($conditions)) {
            $conditionText = self::formatRelationshipConditions($conditions, $relatedModel);
            if ($conditionText !== '' && $conditionText !== '0') {
                return "{$type} {$chain} where {$conditionText}";
            }
        }

        return "{$type} {$chain}";
    }

    private static function forAggregateExpression(array $data): string
    {
        $relationships = array_filter([
            $data['relationship'] ?? null,
            $data['parent_relationship'] ?? null,
            $data['child_relationship'] ?? null,
        ]);

        $targetDesc = $relationships !== [] ?
            implode(' → ', array_map(self::humanize(...), $relationships)) :
            'records';

        $func = $data['aggregate_function'] ?? $data['function'] ?? 'count';
        $field = $data['aggregate_field'] ?? $data['field'] ?? '';
        $operator = $data['operator'] ?? '';
        $value = $data['value'] ?? $data['value_start'] ?? $data['from_value'] ?? '';
        $valueEnd = $data['value_end'] ?? $data['to_value'] ?? null;

        $text = self::buildAggregateDescription($func, $field, $targetDesc);
        $op = self::formatAggregateOperator($operator);
        $val = self::formatAggregateValue($value, $valueEnd, $operator);

        return "{$text} {$op} {$val}";
    }

    private static function isValuelessOperator(string $operator): bool
    {
        return in_array($operator, self::VALUELESS_OPERATORS);
    }

    private static function formatValuelessOperator(string $operator): string
    {
        return match ($operator) {
            'is_empty' => 'is empty',
            'is_not_empty' => 'is not empty',
            'is_null' => 'is null',
            'is_not_null' => 'is not null',
            'is_true' => 'is true',
            'is_false' => 'is false',
            'today' => 'is today',
            'yesterday' => 'is yesterday',
            'this_week' => 'is this week',
            'last_week' => 'is last week',
            'this_month' => 'is this month',
            'last_month' => 'is last month',
            'this_year' => 'is this year',
            'last_year' => 'is last year',
            default => str_replace('_', ' ', $operator),
        };
    }

    private static function isRelativeDateOperator(string $operator): bool
    {
        return in_array($operator, [
            DateCondition::IN_THE_LAST->value,
            DateCondition::IN_THE_NEXT->value,
            DateCondition::LAST_X_DAYS->value,
            DateCondition::LAST_X_WEEKS->value,
            DateCondition::LAST_X_MONTHS->value,
            DateCondition::NEXT_X_DAYS->value,
            DateCondition::NEXT_X_WEEKS->value,
            DateCondition::NEXT_X_MONTHS->value,
        ]);
    }

    private static function formatRelativeDateOperator(string $operator, $value, ?string $dateUnit = null): string
    {
        if ($value === null || ! is_numeric($value)) {
            return str_replace('_', ' ', $operator);
        }

        $amount = (int) $value;

        if ($operator === DateCondition::IN_THE_LAST->value || $operator === DateCondition::IN_THE_NEXT->value) {
            $unit = DateTimeUnit::tryFrom($dateUnit ?? 'days') ?? DateTimeUnit::DAYS;
            $unitLabel = $amount === 1 ? $unit->singularLabel() : $unit->label();
            $direction = $operator === DateCondition::IN_THE_LAST->value ? 'last' : 'next';

            return "in {$direction} {$amount} {$unitLabel}";
        }

        $unit = match ($operator) {
            DateCondition::LAST_X_DAYS->value, DateCondition::NEXT_X_DAYS->value => $amount === 1 ? 'day' : 'days',
            DateCondition::LAST_X_WEEKS->value, DateCondition::NEXT_X_WEEKS->value => $amount === 1 ? 'week' : 'weeks',
            DateCondition::LAST_X_MONTHS->value, DateCondition::NEXT_X_MONTHS->value => $amount === 1 ? 'month' : 'months',
            default => '',
        };

        $direction = str_starts_with($operator, 'last_') ? 'last' : 'next';

        return "in {$direction} {$amount} {$unit}";
    }

    private static function formatOperator(string $operator): string
    {
        return match ($operator) {
            '=', 'equals' => 'is',
            '!=', 'not_equals' => 'is not',
            '>', 'greater_than' => '>',
            '>=', 'greater_than_or_equal' => '≥',
            '<', 'less_than' => '<',
            '<=', 'less_than_or_equal' => '≤',
            'like', 'contains' => 'contains',
            'not_like', 'not_contains' => "doesn't contain",
            'starts_with' => 'starts with',
            'ends_with' => 'ends with',
            'in' => 'in',
            'not_in' => 'not in',
            'between' => 'between',
            'not_between' => 'not between',
            'before' => 'is before',
            'after' => 'is after',
            default => str_replace('_', ' ', $operator),
        };
    }

    private static function formatAggregateOperator(string $operator): string
    {
        return match ($operator) {
            '=', 'equals' => '=',
            '!=', 'not_equals' => '≠',
            '>', 'greater_than' => '>',
            '>=', 'greater_than_or_equal' => '≥',
            '<', 'less_than' => '<',
            '<=', 'less_than_or_equal' => '≤',
            'between' => 'between',
            'not_between' => 'not between',
            default => str_replace('_', ' ', $operator),
        };
    }

    private static function getRelatedModel(?string $model, array $relationships): ?string
    {
        if ($model && $relationships !== []) {
            try {
                $relationshipPath = implode('.', $relationships);

                return ModelService::getClassFromRelationship($model, $relationshipPath);
            } catch (Exception) {
                // Graceful fallback when model relationship cannot be resolved
            }
        }

        return null;
    }

    private static function formatRelationshipConditions(array $conditions, ?string $relatedModel): string
    {
        $conditions = self::normalizeConditions($conditions);
        $conditionTexts = [];

        foreach (array_slice($conditions, 0, 2) as $condition) {
            $text = self::formatSingleCondition($condition, $relatedModel);
            if (! in_array($text, [null, '', '0'], true)) {
                $conditionTexts[] = $text;
            }
        }

        if (count($conditions) > 2) {
            $conditionTexts[] = '+' . (count($conditions) - 2) . ' more';
        }

        return implode(' AND ', $conditionTexts);
    }

    private static function formatSingleCondition(array $condition, ?string $model): ?string
    {
        $conditionData = isset($condition['data']) && is_array($condition['data']) ? $condition['data'] : $condition;
        $field = $conditionData['field'] ?? $conditionData['column'] ?? '';
        $operator = $conditionData['operator'] ?? '';
        $value = $conditionData['value'] ?? $conditionData['value_start'] ?? '';
        $valueEnd = $conditionData['value_end'] ?? null;
        $dateUnit = $conditionData['date_unit'] ?? null;

        if (empty($field) || empty($operator)) {
            return null;
        }

        $fieldLabel = self::humanize($field);

        if (self::isValuelessOperator($operator)) {
            $displayOp = self::formatValuelessOperator($operator);

            return "{$fieldLabel} {$displayOp}";
        }

        if (self::isRelativeDateOperator($operator)) {
            $displayOp = self::formatRelativeDateOperator($operator, $value, $dateUnit);

            return "{$fieldLabel} {$displayOp}";
        }

        $op = self::formatOperator($operator);
        $val = self::sourceValueText($conditionData) ?? self::formatConditionValue($value, $valueEnd, $operator, $model, $field);

        return "{$fieldLabel} {$op} {$val}";
    }

    private static function humanize(string $field): string
    {
        $field = str_replace(['_id', '_at'], ['', ''], $field);
        $field = preg_replace('/(?<!^)(?=[A-Z])/', ' ', $field);

        return Str::title(str_replace(['_', '-'], ' ', $field));
    }

    private static function formatValue($value, $valueEnd = null, string $operator = '', ?string $model = null, ?string $field = null): string
    {
        if ($value === null) {
            return 'empty';
        }

        if (in_array($operator, ['between', 'not_between']) && $valueEnd !== null) {
            $start = self::formatSingleValue($value, $model, $field);
            $end = self::formatSingleValue($valueEnd, $model, $field);

            return "{$start} and {$end}";
        }

        if (is_array($value)) {
            return self::formatArrayValue($value, $model, $field);
        }

        return self::formatSingleValue($value, $model, $field);
    }

    private static function formatSingleValue($value, ?string $model = null, ?string $field = null): string
    {
        if ($value === null) {
            return 'empty';
        }
        if (is_bool($value)) {
            return self::formatBooleanValue($value);
        }

        $formatted = self::tryFormatEnumValue($value, $model, $field)
                  ?? self::tryFormatDateValue($value, $model, $field);

        if ($formatted !== null) {
            return $formatted;
        }

        return self::formatPrimitiveValue($value);
    }

    private static function formatBooleanValue(bool $value): string
    {
        return $value ? 'Yes' : 'No';
    }

    private static function tryFormatEnumValue($value, ?string $model, ?string $field): ?string
    {
        if (in_array($model, [null, '', '0'], true) || (in_array($field, [null, '', '0'], true))) {
            return null;
        }

        return self::formatEnumValue($value, $model, $field);
    }

    private static function tryFormatDateValue($value, ?string $model = null, ?string $field = null): ?string
    {
        return self::formatDateValue($value, $model, $field);
    }

    private static function formatPrimitiveValue($value): string
    {
        if (is_numeric($value) && ! is_string($value)) {
            return (string) $value;
        }

        return self::formatStringValue((string) $value);
    }

    private static function formatEnumValue($value, string $model, string $field): ?string
    {
        $enumClass = EnumService::getEnumClass($model, $field);
        if (! self::isValidEnumClass($enumClass)) {
            return null;
        }

        return self::tryCreateEnumInstance($enumClass, $value);
    }

    private static function isValidEnumClass(?string $enumClass): bool
    {
        return ! in_array($enumClass, [null, '', '0'], true);
    }

    private static function tryCreateEnumInstance(string $enumClass, $value): ?string
    {
        try {
            if (! method_exists($enumClass, 'tryFrom')) {
                return null;
            }

            $reflection = new ReflectionEnum($enumClass);
            $backingType = $reflection->getBackingType();
            $convertedValue = self::convertValueForEnum($value, $backingType);

            $enumInstance = $enumClass::tryFrom($convertedValue);
            if ($enumInstance) {
                $label = EnumService::getEnumLabel($enumInstance);

                return '"' . $label . '"';
            }
        } catch (Exception) {
        }

        return null;
    }

    private static function convertValueForEnum($value, ?ReflectionNamedType $backingType)
    {
        if ($backingType instanceof ReflectionNamedType &&
            $backingType->getName() === 'int' &&
            is_numeric($value)) {
            return (int) $value;
        }

        return $value;
    }

    private static function formatDateValue($value, ?string $model = null, ?string $field = null): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        if (in_array(preg_match('/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}:\d{2})?/', $value), [0, false], true)) {
            return null;
        }

        try {
            $date = new DateTime($value);
            $format = self::getDateFormatForField($model, $field, $value);

            return '"' . $date->format($format) . '"';
        } catch (Exception) {
            return null;
        }
    }

    private static function getDateFormatForField(?string $model, ?string $field, string $value): string
    {
        if ($model === null || $model === '' || $field === null || $field === '') {
            return self::hasTimeComponent($value) ? 'Y-m-d H:i' : 'Y-m-d';
        }

        try {
            if (! class_exists($model) || ! is_subclass_of($model, Model::class)) {
                return self::hasTimeComponent($value) ? 'Y-m-d H:i' : 'Y-m-d';
            }

            $modelInstance = new $model;
            $casts = $modelInstance->getCasts();

            if (! isset($casts[$field])) {
                return self::hasTimeComponent($value) ? 'Y-m-d H:i' : 'Y-m-d';
            }

            $castType = strtolower((string) $casts[$field]);

            if (str_contains($castType, 'datetime') ||
                str_contains($castType, 'timestamp') ||
                $castType === 'datetime:Y-m-d H:i:s') {
                return 'Y-m-d H:i';
            }

            if (str_contains($castType, 'date')) {
                return 'Y-m-d';
            }

            if (str_contains($castType, 'time')) {
                return 'H:i:s';
            }

            return self::hasTimeComponent($value) ? 'Y-m-d H:i' : 'Y-m-d';

        } catch (Exception) {
            return self::hasTimeComponent($value) ? 'Y-m-d H:i' : 'Y-m-d';
        }
    }

    private static function hasTimeComponent(string $value): bool
    {
        return str_contains($value, 'T') ||
               (preg_match('/\s\d{2}:\d{2}/', $value) === 1);
    }

    private static function normalizeExpressions(array $expressions): array
    {
        return array_map(fn ($expr) => is_object($expr) && method_exists($expr, 'toArray') ? $expr->toArray() : $expr, $expressions);
    }

    private static function buildGroupText(array $expressions, array $filterGroup, ?string $model): string
    {
        $showAll = count($expressions) <= 4;
        $limit = $showAll ? count($expressions) : 3;

        $parts = [];
        foreach (array_slice($expressions, 0, $limit) as $expression) {
            $parts[] = self::forExpression($expression, $model);
        }

        if (! $showAll && count($expressions) > 3) {
            $remaining = count($expressions) - 3;
            $parts[] = "+{$remaining} more";
        }

        $operator = ($filterGroup['data']['logic_operator'] ?? 'and') === 'and' ? ' AND ' : ' OR ';

        return implode($operator, $parts);
    }

    private static function buildAggregateDescription(string | AggregateFunction $func, string $field, string $targetDesc): string
    {
        $funcValue = $func instanceof AggregateFunction ? $func->value : $func;

        if ($funcValue === 'count') {
            return "Count of {$targetDesc}";
        }

        $fieldLabel = $field === '' || $field === '0' ? 'field' : self::humanize($field);
        $funcLabel = ucfirst($funcValue);

        return "{$funcLabel} of {$fieldLabel} in {$targetDesc}";
    }

    private static function formatAggregateValue($value, $valueEnd, string $operator): string
    {
        if (in_array($operator, ['between', 'not_between']) && $valueEnd !== null) {
            return self::formatValue($value) . ' and ' . self::formatValue($valueEnd);
        }

        return self::formatValue($value);
    }

    private static function normalizeConditions(array $conditions): array
    {
        return array_map(fn ($condition) => is_object($condition) && method_exists($condition, 'toArray') ? $condition->toArray() : $condition, $conditions);
    }

    private static function formatConditionValue($value, $valueEnd, string $operator, ?string $model, ?string $field): string
    {
        if (in_array($operator, ['between', 'not_between']) && $valueEnd !== null) {
            return self::formatValue($value, null, $operator, $model, $field) . ' and ' . self::formatValue($valueEnd, null, $operator, $model, $field);
        }

        return self::formatValue($value, null, $operator, $model, $field);
    }

    private static function formatArrayValue(array $value, ?string $model, ?string $field): string
    {
        $formatted = array_map(fn ($v): string => self::formatSingleValue($v, $model, $field), $value);
        if (count($formatted) > 3) {
            return implode(', ', array_slice($formatted, 0, 3)) . '...';
        }

        return implode(', ', $formatted);
    }

    private static function formatStringValue(string $str): string
    {
        if (strlen($str) > 30) {
            return '"' . substr($str, 0, 27) . '..."';
        }

        return '"' . $str . '"';
    }
}

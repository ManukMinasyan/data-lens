<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Table\Strategies\Aggregate;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use InvalidArgumentException;
use Padmission\DataLens\Enums\Conditions\DateCondition;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\SafeIdentifierEscaper;

class ConditionApplicator
{
    private readonly DateConditionHandler $dateHandler;

    private readonly TextConditionHandler $textHandler;

    private readonly BooleanConditionHandler $booleanHandler;

    public function __construct()
    {
        $this->dateHandler = new DateConditionHandler;
        $this->textHandler = new TextConditionHandler;
        $this->booleanHandler = new BooleanConditionHandler;
    }

    public function applyNestedConditions(
        Builder $query,
        array $nestedFilterGroups,
        string $logicOperatorBetweenGroups,
        string $relatedModel
    ): void {
        if ($nestedFilterGroups === []) {
            return;
        }

        $relationshipTable = (new $relatedModel)->getTable();
        $preprocessedFilters = $this->preprocessFilters($nestedFilterGroups, $relationshipTable, $relatedModel);

        $logicOperator = $this->normalizeLogicOperator($logicOperatorBetweenGroups);
        $isFirstGroup = true;

        foreach ($preprocessedFilters as $group) {
            if (! $this->isValidGroup($group)) {
                continue;
            }

            // Handle both 'conditions' and 'expressions' keys for backward compatibility
            $conditions = $group['data']['conditions'] ?? $group['data']['expressions'] ?? [];
            $this->applyConditionGroup(
                $query,
                $conditions,
                $group['data']['logic_operator'] ?? 'and',
                $isFirstGroup,
                $logicOperator
            );

            $isFirstGroup = false;
        }
    }

    public function applyHavingCondition(
        QueryBuilder | Builder $query,
        string $operator,
        string $aggregateExpression,
        mixed $value,
        mixed $valueStart,
        mixed $valueEnd
    ): void {
        $lcOperator = strtolower($operator);

        match ($lcOperator) {
            'between' => $this->applyBetweenHaving($query, $aggregateExpression, $valueStart, $valueEnd),
            'not_between' => $this->applyNotBetweenHaving($query, $aggregateExpression, $valueStart, $valueEnd),
            'is_null' => $query->havingRaw("{$aggregateExpression} IS NULL"),
            'is_not_null' => $query->havingRaw("{$aggregateExpression} IS NOT NULL"),
            'in', 'not_in' => $this->applyInHaving($query, $aggregateExpression, $value, $lcOperator),
            default => $this->applyStandardHaving($query, $aggregateExpression, $operator, $value),
        };
    }

    public function getSqlOperator(string $operator): string
    {
        return match (strtolower($operator)) {
            'equals' => '=',
            'not_equals' => '!=',
            'greater_than' => '>',
            'greater_than_or_equal' => '>=',
            'less_than' => '<',
            'less_than_or_equal' => '<=',
            'between' => 'BETWEEN',
            'not_between' => 'NOT BETWEEN',
            'in' => 'IN',
            'not_in' => 'NOT IN',
            'is_null' => 'IS NULL',
            'is_not_null' => 'IS NOT NULL',
            'contains' => 'LIKE',
            'not_contains' => 'NOT LIKE',
            'starts_with' => 'LIKE',
            'ends_with' => 'LIKE',
            'is_empty' => 'IS NULL',
            'is_not_empty' => 'IS NOT NULL',
            'is_true' => '=',
            'is_false' => '=',
            'before' => '<',
            'on_or_before' => '<=',
            'after' => '>',
            'on_or_after' => '>=',
            default => '='
        };
    }

    private function normalizeLogicOperator(string $operator): string
    {
        return strtolower($operator) === 'or' ? 'or' : 'and';
    }

    private function isValidGroup(array $group): bool
    {
        // Check for either 'conditions' or 'expressions'
        $conditions = $group['data']['conditions'] ?? $group['data']['expressions'] ?? null;

        return $conditions !== null &&
               is_array($conditions) &&
               $conditions !== [];
    }

    private function applyConditionGroup(
        Builder $query,
        array $conditions,
        string $groupLogic,
        bool $isFirstGroup,
        string $logicBetweenGroups
    ): void {
        $method = $this->getWhereMethod($isFirstGroup, $logicBetweenGroups);

        $query->{$method}(function (Builder | QueryBuilder $groupQuery) use ($conditions, $groupLogic): void {
            $this->applyConditionsToGroup($groupQuery, $conditions, $groupLogic);
        });
    }

    private function getWhereMethod(bool $isFirstGroup, string $logicOperator): string
    {
        if ($isFirstGroup) {
            return 'where';
        }

        return $logicOperator === 'or' ? 'orWhere' : 'where';
    }

    private function applyConditionsToGroup(
        Builder | QueryBuilder $groupQuery,
        array $conditions,
        string $groupLogic
    ): void {
        $isFirstCondition = true;

        foreach ($conditions as $condition) {
            $validatedCondition = $this->validateCondition($condition);

            if ($validatedCondition === null) {
                continue;
            }

            $this->applyCondition(
                $groupQuery,
                $validatedCondition,
                $isFirstCondition,
                $groupLogic
            );

            $isFirstCondition = false;
        }
    }

    private function validateCondition(array $condition): ?array
    {
        if (! isset($condition['type']) ||
            $condition['type'] !== 'field_expression' ||
            ! isset($condition['data']) ||
            ! is_array($condition['data'])) {
            return null;
        }

        $data = $condition['data'];

        if (empty($data['field']) || empty($data['operator'])) {
            return null;
        }

        return [
            'field' => $data['field'],
            'operator' => $data['operator'],
            'value' => $data['value'] ?? null,
            'value_start' => $data['value_start'] ?? null,
            'value_end' => $data['value_end'] ?? null,
        ];
    }

    private function applyCondition(
        Builder | QueryBuilder $groupQuery,
        array $condition,
        bool $isFirstCondition,
        string $groupLogic
    ): void {
        $method = $isFirstCondition ? 'where' : ($groupLogic === 'or' ? 'orWhere' : 'where');
        $operator = strtolower((string) $condition['operator']);

        if ($this->isDateCondition($operator)) {
            $this->dateHandler->apply($groupQuery, $condition, $method);
        } elseif ($this->isTextCondition($operator)) {
            $this->textHandler->apply($groupQuery, $condition, $method);
        } elseif ($this->isBooleanCondition($operator)) {
            $this->booleanHandler->apply($groupQuery, $condition, $method);
        } else {
            $this->applyStandardCondition($groupQuery, $condition, $method);
        }
    }

    private function isDateCondition(string $operator): bool
    {
        return in_array($operator, [
            DateCondition::TODAY->value,
            DateCondition::YESTERDAY->value,
            DateCondition::THIS_WEEK->value,
            DateCondition::LAST_WEEK->value,
            DateCondition::THIS_MONTH->value,
            DateCondition::LAST_MONTH->value,
            DateCondition::THIS_YEAR->value,
            DateCondition::LAST_YEAR->value,
            DateCondition::EQUALS->value,
            DateCondition::NOT_EQUALS->value,
            DateCondition::BEFORE->value,
            DateCondition::ON_OR_BEFORE->value,
            DateCondition::AFTER->value,
            DateCondition::ON_OR_AFTER->value,
        ]);
    }

    private function isTextCondition(string $operator): bool
    {
        return in_array($operator, [
            'contains', 'not_contains', 'starts_with',
            'ends_with', 'is_empty', 'is_not_empty',
        ]);
    }

    private function isBooleanCondition(string $operator): bool
    {
        return in_array($operator, ['is_true', 'is_false']);
    }

    private function applyStandardCondition(
        Builder | QueryBuilder $groupQuery,
        array $condition,
        string $method
    ): void {
        $operator = strtolower((string) $condition['operator']);

        match ($operator) {
            'in', 'not_in' => $this->applyInCondition($groupQuery, $condition, $method),
            'is_null' => $groupQuery->{$method . 'Null'}($condition['field']),
            'is_not_null' => $groupQuery->{$method . 'NotNull'}($condition['field']),
            'between', 'not_between' => $this->applyBetweenCondition($groupQuery, $condition, $method),
            default => $this->applyComparisonCondition($groupQuery, $condition, $method),
        };
    }

    private function applyInCondition(
        Builder | QueryBuilder $groupQuery,
        array $condition,
        string $method
    ): void {
        $value = $condition['value'];
        $operator = strtolower((string) $condition['operator']);

        if (is_array($value) && $value !== []) {
            $inMethod = $method . ($operator === 'not_in' ? 'NotIn' : 'In');
            $groupQuery->{$inMethod}($condition['field'], $value);
        } elseif (! is_array($value) && $value !== null) {
            $inMethod = $method . ($operator === 'not_in' ? 'NotIn' : 'In');
            $groupQuery->{$inMethod}($condition['field'], [$value]);
        }
    }

    private function applyBetweenCondition(
        Builder | QueryBuilder $groupQuery,
        array $condition,
        string $method
    ): void {
        $start = $condition['value_start'] ?? ($condition['value'][0] ?? null);
        $end = $condition['value_end'] ?? ($condition['value'][1] ?? null);

        if ($start !== null && $end !== null) {
            $operator = strtolower((string) $condition['operator']);
            $betweenMethod = $method . ($operator === 'not_between' ? 'NotBetween' : 'Between');
            $groupQuery->{$betweenMethod}($condition['field'], [$start, $end]);
        }
    }

    private function applyComparisonCondition(
        Builder | QueryBuilder $groupQuery,
        array $condition,
        string $method
    ): void {
        if ($condition['value'] !== null) {
            $sqlOperator = $this->getSqlOperator($condition['operator']);
            $groupQuery->{$method}($condition['field'], $sqlOperator, $condition['value']);
        }
    }

    private function applyBetweenHaving(
        QueryBuilder | Builder $query,
        string $expression,
        mixed $start,
        mixed $end
    ): void {
        if ($start !== null && $end !== null) {
            $query->havingRaw("{$expression} BETWEEN ? AND ?", [$start, $end]);
        }
    }

    private function applyNotBetweenHaving(
        QueryBuilder | Builder $query,
        string $expression,
        mixed $start,
        mixed $end
    ): void {
        if ($start !== null && $end !== null) {
            $query->havingRaw("{$expression} NOT BETWEEN ? AND ?", [$start, $end]);
        }
    }

    private function applyInHaving(
        QueryBuilder | Builder $query,
        string $expression,
        mixed $value,
        string $operator
    ): void {
        if (is_array($value) && $value !== []) {
            $placeholders = implode(',', array_fill(0, count($value), '?'));
            $inOperator = $operator === 'in' ? 'IN' : 'NOT IN';
            $query->havingRaw("{$expression} {$inOperator} ({$placeholders})", $value);
        } elseif (! is_array($value) && $value !== null) {
            $inOperator = $operator === 'in' ? 'IN' : 'NOT IN';
            $query->havingRaw("{$expression} {$inOperator} (?)", [$value]);
        }
    }

    private function applyStandardHaving(
        QueryBuilder | Builder $query,
        string $expression,
        string $operator,
        mixed $value
    ): void {
        if ($value !== null) {
            $sqlOperator = $this->getSqlOperator($operator);
            $query->havingRaw("{$expression} {$sqlOperator} ?", [$value]);
        }
    }

    private function preprocessFilters(array $filters, string $relationshipTable, string $relatedModel): array
    {
        $processedFilters = [];

        foreach ($filters as $group) {
            if (! is_array($group)) {
                continue;
            }
            if (! isset($group['data']['conditions'])) {
                continue;
            }
            $processedConditions = [];
            foreach ($group['data']['conditions'] as $condition) {
                if (! is_array($condition)) {
                    continue;
                }
                if (! isset($condition['data']['field']) || ! is_string($condition['data']['field'])) {
                    continue;
                }
                $field = trim($condition['data']['field']);

                if ($field === '') {
                    continue;
                }

                // Reject cross-table prefixes other than $relationshipTable and validate column identifier & exclusions.
                $bareField = str_starts_with($field, $relationshipTable . '.')
                    ? substr($field, strlen($relationshipTable) + 1)
                    : $field;

                if (str_contains($bareField, '.')) {
                    continue;
                }

                try {
                    SafeIdentifierEscaper::escapeColumnName($bareField);
                } catch (InvalidArgumentException) {
                    continue;
                }

                if (! ModelService::isFieldAllowed($relatedModel, $bareField)) {
                    continue;
                }

                $processedCondition = $condition;
                $processedCondition['data']['field'] = $relationshipTable . '.' . $bareField;

                $processedConditions[] = $processedCondition;
            }

            $processedGroup = $group;
            $processedGroup['data']['conditions'] = $processedConditions;
            $processedFilters[] = $processedGroup;
        }

        return $processedFilters;
    }
}

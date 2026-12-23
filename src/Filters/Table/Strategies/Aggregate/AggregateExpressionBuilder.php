<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Table\Strategies\Aggregate;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Str;
use Padmission\DataLens\Builder\InvalidReportDefinition;
use Padmission\DataLens\Data\Filters\AggregateFilterExpression;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\SafeIdentifierEscaper;
use Padmission\DataLens\Support\CustomFieldTenantConstraint;
use Padmission\DataLens\Support\Utils;

class AggregateExpressionBuilder
{
    private const array ALLOWED_AGGREGATE_FUNCTIONS = [
        'COUNT',
        'SUM',
        'AVG',
        'MIN',
        'MAX',
        'COUNT_DISTINCT',
    ];

    public function build(
        AggregateFilterExpression $filter,
        object $relationshipModel,
        string $relatedModelClass
    ): string {
        $field = $filter->data->field;
        $aggregateFunction = $this->normalizeAggregateFunction($filter->data->aggregateFunction);

        if ($this->isCountAll($field, $aggregateFunction)) {
            return 'COUNT(*)';
        }

        if (ModelService::isCustomField($field) && Utils::integrationCustomFieldsEnabled()) {
            return $this->buildCustomFieldExpression(
                $field,
                $aggregateFunction,
                $relationshipModel
            );
        }

        return $this->buildStandardExpression(
            $field,
            $aggregateFunction,
            $relationshipModel->getTable()
        );
    }

    public static function isAllowedAggregateFunction(string $aggregateFunction): bool
    {
        return in_array(strtoupper(trim($aggregateFunction)), self::ALLOWED_AGGREGATE_FUNCTIONS, true);
    }

    private function normalizeAggregateFunction(string $aggregateFunction): string
    {
        $normalized = strtoupper(trim($aggregateFunction));

        if (! in_array($normalized, self::ALLOWED_AGGREGATE_FUNCTIONS, true)) {
            throw InvalidReportDefinition::because(__('data-lens::data-lens.builder.errors.filter_function_not_allowed', [
                'function' => preg_match('/^[A-Z_]{1,32}\z/', $normalized) === 1
                    ? $normalized
                    : __('data-lens::data-lens.builder.errors.unsupported_function'),
            ]));
        }

        return $normalized;
    }

    private function formatAggregateCall(string $aggregateFunction, string $operand): string
    {
        if ($aggregateFunction === 'COUNT_DISTINCT') {
            return "COUNT(DISTINCT {$operand})";
        }

        return "{$aggregateFunction}({$operand})";
    }

    private function isCountAll(string $field, string $aggregateFunction): bool
    {
        return $field === '*' && $aggregateFunction === 'COUNT';
    }

    private function buildStandardExpression(
        string $field,
        string $aggregateFunction,
        string $table
    ): string {
        $escapedTable = SafeIdentifierEscaper::escapeTableName($table);
        $escapedField = SafeIdentifierEscaper::escapeColumnName($field);

        return $this->formatAggregateCall($aggregateFunction, "{$escapedTable}.{$escapedField}");
    }

    private function buildCustomFieldExpression(
        string $field,
        string $aggregateFunction,
        object $relationshipModel
    ): string {
        $fieldCode = $this->extractCustomFieldCode($field);
        $customField = $this->findCustomField($relationshipModel, $fieldCode);

        if (! $customField) {
            return $this->formatAggregateCall($aggregateFunction, 'NULL');
        }

        $valueColumn = $customField->getValueColumn();
        $escapedValueColumn = SafeIdentifierEscaper::escapeColumnName($valueColumn);

        return $this->formatAggregateCall($aggregateFunction, "cfv.{$escapedValueColumn}");
    }

    private function extractCustomFieldCode(string $fieldName): string
    {
        if (str_contains($fieldName, '.')) {
            $parts = explode('.', $fieldName);
            $lastPart = end($parts);

            if (str_starts_with($lastPart, 'custom_fields::')) {
                $fieldName = $lastPart;
            }
        }

        return Str::of($fieldName)
            ->after('custom_fields::')
            ->toString();
    }

    private function findCustomField(object $relationshipModel, string $fieldCode)
    {
        return $relationshipModel->customFields()
            ->where('code', $fieldCode)
            ->first();
    }

    /**
     * @return array<int, int>
     */
    private function findCustomFieldIds(object $relationshipModel, string $fieldCode): array
    {
        $query = $relationshipModel->customFields()->where('code', $fieldCode);

        return $query->pluck($query->getModel()->getKeyName())->all();
    }

    public function joinCustomFieldValues(
        Builder $query,
        object $relationshipModel,
        string $field,
        string $relatedModelClass
    ): void {
        $fieldCode = $this->extractCustomFieldCode($field);
        $customFieldIds = $this->findCustomFieldIds($relationshipModel, $fieldCode);

        if ($customFieldIds === []) {
            return;
        }

        $modelType = $this->resolveModelType($relatedModelClass);
        $relatedModelPk = $relationshipModel->getKeyName();
        $relationshipTable = $relationshipModel->getTable();

        $query->join('custom_field_values as cfv', function (JoinClause $join) use (
            $relationshipTable,
            $relatedModelPk,
            $customFieldIds,
            $modelType
        ): void {
            $join->on('cfv.entity_id', '=', "{$relationshipTable}.{$relatedModelPk}")
                ->whereIn('cfv.custom_field_id', $customFieldIds)
                ->where('cfv.entity_type', '=', $modelType);

            CustomFieldTenantConstraint::apply($join, 'cfv');
        });
    }

    public function buildForThroughRelationship(
        AggregateFilterExpression $filter,
        object $relationshipModel,
        string $relatedModelClass,
        string $farTable
    ): string {
        $field = $filter->data->field;
        $aggregateFunction = $this->normalizeAggregateFunction($filter->data->aggregateFunction);

        if ($this->isCountAll($field, $aggregateFunction)) {
            return 'COUNT(*)';
        }

        if (ModelService::isCustomField($field) && Utils::integrationCustomFieldsEnabled()) {
            return $this->buildCustomFieldExpression(
                $field,
                $aggregateFunction,
                $relationshipModel
            );
        }

        return $this->buildStandardExpression(
            $field,
            $aggregateFunction,
            $farTable
        );
    }

    private function resolveModelType(string $modelClass): string
    {
        $morphMap = Relation::morphMap();
        $modelType = array_search($modelClass, $morphMap);

        if ($modelType === false) {
            return Str::contains($modelClass, '\\')
                ? Str::afterLast($modelClass, '\\')
                : $modelClass;
        }

        return $modelType;
    }
}

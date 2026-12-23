<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Table\Strategies\Aggregate;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\App;
use Padmission\DataLens\Data\Filters\AggregateFilterExpression;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\Utils;

class AggregateQueryBuilder
{
    private readonly QueryJoinManager $joinManager;

    private readonly AggregateExpressionBuilder $expressionBuilder;

    private readonly ConditionApplicator $conditionApplicator;

    public function __construct()
    {
        $this->joinManager = new QueryJoinManager;
        $this->expressionBuilder = new AggregateExpressionBuilder;
        $this->conditionApplicator = new ConditionApplicator;
    }

    public function buildDirectRelationshipSubquery(
        Builder $query,
        AggregateFilterExpression $filter,
        string $baseModel,
        string $foreignKey
    ): QueryBuilder {
        $baseModelInstance = App::make($baseModel);
        $relatedModel = ModelService::getClassFromRelationship($baseModel, $filter->data->relationship);
        $relationshipModelInstance = App::make($relatedModel);

        $subQuery = $this->createBaseSubquery($query);

        $this->joinManager->joinDirectRelationship(
            $subQuery,
            $baseModelInstance,
            $relationshipModelInstance,
            $foreignKey,
            $filter->data->relationship
        );

        return $this->finalizeSubquery(
            $subQuery,
            $filter,
            $relatedModel,
            $relationshipModelInstance,
            $baseModelInstance
        );
    }

    public function buildThroughRelationshipSubquery(
        Builder $query,
        AggregateFilterExpression $filter,
        string $baseModel,
        $relationInstance
    ): QueryBuilder {
        $baseModelInstance = App::make($baseModel);
        $relatedModel = ModelService::getClassFromRelationship($baseModel, $filter->data->relationship);
        $relationshipModelInstance = App::make($relatedModel);

        $subQuery = $this->createBaseSubquery($query);

        $this->joinManager->joinThroughRelationship(
            $subQuery,
            $relationInstance
        );

        $farTable = $relationInstance->getRelated()->getTable();

        return $this->finalizeThroughSubquery(
            $subQuery,
            $filter,
            $relatedModel,
            $relationshipModelInstance,
            $baseModelInstance,
            $farTable
        );
    }

    private function createBaseSubquery(Builder $query): Builder
    {
        $baseModel = $query->getModel();
        $baseTable = $baseModel->getTable();
        $basePrimaryKey = $baseModel->getKeyName();

        $subQuery = $baseModel->newQuery()
            ->select("{$baseTable}.{$basePrimaryKey}");

        $this->copyParentQueryConstraints($subQuery, $query);

        return $subQuery;
    }

    private function copyParentQueryConstraints(Builder $subQuery, Builder $parentQuery): void
    {
        $parentQueryBuilder = $parentQuery->getQuery();

        foreach ($parentQueryBuilder->wheres as $where) {
            $this->copyWhereClause($subQuery, $where);
        }
    }

    private function copyWhereClause(Builder $subQuery, array $where): void
    {
        if ($where['type'] === 'Basic' && isset($where['column'], $where['value'])) {
            // Ensure column is properly qualified with table name
            $column = $this->qualifyColumn($subQuery, $where['column']);
            $subQuery->where($column, $where['operator'], $where['value']);
        } elseif ($where['type'] === 'Null' && isset($where['column'])) {
            $this->copyNullWhereClause($subQuery, $where);
        }
    }

    private function copyNullWhereClause(Builder $subQuery, array $where): void
    {
        $column = $this->qualifyColumn($subQuery, $where['column']);

        if ($where['not'] ?? false) {
            $subQuery->whereNotNull($column);
        } else {
            $subQuery->whereNull($column);
        }
    }

    private function qualifyColumn(Builder $query, string $column): string
    {
        // If column is already qualified (contains a dot), return as is
        if (str_contains($column, '.')) {
            return $column;
        }

        // Get the base table name from the query's model
        $baseTable = $query->getModel()->getTable();

        // Qualify the column with the base table name
        return "{$baseTable}.{$column}";
    }

    private function finalizeSubquery(
        Builder $subQuery,
        AggregateFilterExpression $filter,
        string $relatedModel,
        object $relationshipModelInstance,
        object $baseModelInstance
    ): QueryBuilder {
        $isCustomField = ModelService::isCustomField($filter->data->field);

        if ($isCustomField && Utils::integrationCustomFieldsEnabled()) {
            $this->expressionBuilder->joinCustomFieldValues(
                $subQuery,
                $relationshipModelInstance,
                $filter->data->field,
                $relatedModel
            );
        }

        $this->applyNestedFilters($subQuery, $filter, $relatedModel);

        $aggregateExpression = $this->expressionBuilder->build(
            $filter,
            $relationshipModelInstance,
            $relatedModel
        );

        $this->groupByPrimaryKey($subQuery, $baseModelInstance);

        $this->applyHavingClause($subQuery, $filter, $aggregateExpression);

        return $subQuery->getQuery();
    }

    private function applyNestedFilters(
        Builder $subQuery,
        AggregateFilterExpression $filter,
        string $relatedModel
    ): void {
        if (empty($filter->data->settings['aggregate_filters'])) {
            return;
        }

        $this->conditionApplicator->applyNestedConditions(
            $subQuery,
            $filter->data->settings['aggregate_filters'],
            $filter->data->settings['aggregate_filters_logic_operator'] ?? 'and',
            $relatedModel
        );
    }

    private function groupByPrimaryKey(Builder $subQuery, object $baseModelInstance): void
    {
        $baseTable = $baseModelInstance->getTable();
        $basePrimaryKey = $baseModelInstance->getKeyName();

        $subQuery->groupBy("{$baseTable}.{$basePrimaryKey}");
    }

    private function applyHavingClause(
        Builder $subQuery,
        AggregateFilterExpression $filter,
        string $aggregateExpression
    ): void {
        $this->conditionApplicator->applyHavingCondition(
            $subQuery,
            $filter->data->operator,
            $aggregateExpression,
            $filter->data->value,
            $filter->data->valueStart,
            $filter->data->valueEnd
        );
    }

    private function finalizeThroughSubquery(
        Builder $subQuery,
        AggregateFilterExpression $filter,
        string $relatedModel,
        object $relationshipModelInstance,
        object $baseModelInstance,
        string $farTable
    ): QueryBuilder {
        $isCustomField = ModelService::isCustomField($filter->data->field);

        if ($isCustomField && Utils::integrationCustomFieldsEnabled()) {
            $this->expressionBuilder->joinCustomFieldValues(
                $subQuery,
                $relationshipModelInstance,
                $filter->data->field,
                $relatedModel
            );
        }

        $this->applyNestedFilters($subQuery, $filter, $relatedModel);

        $aggregateExpression = $this->expressionBuilder->buildForThroughRelationship(
            $filter,
            $relationshipModelInstance,
            $relatedModel,
            $farTable
        );

        $this->groupByPrimaryKey($subQuery, $baseModelInstance);

        $this->applyHavingClause($subQuery, $filter, $aggregateExpression);

        return $subQuery->getQuery();
    }
}

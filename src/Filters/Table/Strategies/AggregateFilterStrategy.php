<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Table\Strategies;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\App;
use Padmission\DataLens\Data\Filters\AggregateFilterExpression;
use Padmission\DataLens\Data\Filters\FilterExpression;
use Padmission\DataLens\Filters\Table\FilterContext;
use Padmission\DataLens\Filters\Table\Strategies\Aggregate\AggregateQueryBuilder;
use Padmission\DataLens\Filters\Table\Strategies\Aggregate\RelationshipResolver;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\Utils;

/**
 * IMPORTANT: When adding new operators, update both:
 * - ConditionApplicator::applyCondition()
 * - ConditionApplicator::getSqlOperator()
 *
 * Both filter systems must maintain operator parity for consistency.
 */
class AggregateFilterStrategy implements FilterStrategyInterface
{
    private readonly AggregateQueryBuilder $queryBuilder;

    private readonly RelationshipResolver $relationshipResolver;

    public function __construct()
    {
        $this->queryBuilder = new AggregateQueryBuilder;
        $this->relationshipResolver = new RelationshipResolver;
    }

    public function apply(Builder $query, FilterExpression $filter, string $baseModel): Builder
    {
        if (! $filter instanceof AggregateFilterExpression) {
            return $query;
        }

        if (filled($filter->data->relationship) && ModelService::reachesDataLensModel($baseModel, $filter->data->relationship)) {
            return $query->whereRaw('1 = 0');
        }

        if (! $this->isFilterAllowed($filter, $baseModel)) {
            return $query->whereRaw('1 = 0');
        }

        if (! $this->canApplyFilter($filter, $baseModel)) {
            return $query;
        }

        $relationInstance = $this->getRelationInstance($baseModel, $filter->data->relationship);

        if ($this->isThroughRelationship($relationInstance)) {
            return $this->applyThroughRelationshipFilter($query, $filter, $baseModel, $relationInstance);
        }

        return $this->applyDirectRelationshipFilter($query, $filter, $baseModel);
    }

    private function isFilterAllowed(AggregateFilterExpression $filter, string $baseModel): bool
    {
        $relationship = $filter->data->relationship ?? '';
        if ($relationship === '' || ! ModelService::isRelationshipAllowed($baseModel, $relationship)) {
            return false;
        }

        $relatedModel = ModelService::getClassFromRelationship($baseModel, $relationship);
        if (in_array($relatedModel, [null, '', '0'], true) || ModelService::isModelExcluded($relatedModel)) {
            return false;
        }

        $field = trim($filter->data->field ?? '');
        if ($field !== '' && $field !== '*' && ! ModelService::isFieldAllowed($relatedModel, $field)) {
            throw FilterContext::fieldNotAllowed($field);
        }

        foreach ($filter->data->fields ?? [] as $group) {
            if (! is_array($group)) {
                continue;
            }
            foreach ($group['data']['conditions'] ?? $group['data']['expressions'] ?? [] as $condition) {
                $condField = is_array($condition) ? ($condition['data']['field'] ?? null) : null;
                if (is_string($condField) && trim($condField) !== '' && ! ModelService::isFieldAllowed($relatedModel, $condField)) {
                    throw FilterContext::fieldNotAllowed($condField);
                }
            }
        }

        return true;
    }

    private function canApplyFilter(AggregateFilterExpression $filter, string $baseModel): bool
    {
        $relatedModel = ModelService::getClassFromRelationship($baseModel, $filter->data->relationship);

        if (in_array($relatedModel, [null, '', '0'], true)) {
            return false;
        }

        $isCustomField = ModelService::isCustomField($filter->data->field);

        return ! $isCustomField || Utils::integrationCustomFieldsEnabled();
    }

    private function getRelationInstance(string $baseModel, string $relationship): ?Relation
    {
        return ModelService::resolveRelation($baseModel, $relationship);
    }

    private function isThroughRelationship(?Relation $relationInstance): bool
    {
        return $relationInstance instanceof HasManyThrough ||
               $relationInstance instanceof HasOneThrough;
    }

    private function applyDirectRelationshipFilter(
        Builder $query,
        AggregateFilterExpression $filter,
        string $baseModel
    ): Builder {
        $baseModelInstance = App::make($baseModel);
        $foreignKey = $this->relationshipResolver->getForeignKeyFromRelationship(
            $baseModelInstance,
            $filter->data->relationship
        );

        if (in_array($foreignKey, [null, '', '0'], true)) {
            return $query;
        }

        $subQuery = $this->queryBuilder->buildDirectRelationshipSubquery(
            $query,
            $filter,
            $baseModel,
            $foreignKey
        );

        return $this->applySubqueryFilter($query, $subQuery);
    }

    private function applyThroughRelationshipFilter(
        Builder $query,
        AggregateFilterExpression $filter,
        string $baseModel,
        ?Relation $relationInstance
    ): Builder {
        $subQuery = $this->queryBuilder->buildThroughRelationshipSubquery(
            $query,
            $filter,
            $baseModel,
            $relationInstance
        );

        return $this->applySubqueryFilter($query, $subQuery);
    }

    private function applySubqueryFilter(Builder $query, \Illuminate\Database\Query\Builder $subQuery): Builder
    {
        $baseTable = $query->getModel()->getTable();
        $basePrimaryKey = $query->getModel()->getKeyName();

        return $query->whereIn("{$baseTable}.{$basePrimaryKey}", $subQuery);
    }
}

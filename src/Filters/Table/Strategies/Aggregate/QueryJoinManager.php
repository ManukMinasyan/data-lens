<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Table\Strategies\Aggregate;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\JoinClause;
use Padmission\DataLens\Support\TenantColumnInspector;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Support\Utils;
use ReflectionObject;

class QueryJoinManager
{
    public function joinDirectRelationship(
        Builder $subQuery,
        object $baseModel,
        object $relationshipModel,
        string $foreignKey,
        string $relationship
    ): void {
        $baseTable = $baseModel->getTable();
        $basePrimaryKey = $baseModel->getKeyName();
        $relationshipTable = $relationshipModel->getTable();

        $subQuery->join($relationshipTable, function (JoinClause $join) use (
            $relationshipTable,
            $foreignKey,
            $baseTable,
            $basePrimaryKey,
            $relationshipModel
        ): void {
            $join->on("{$relationshipTable}.{$foreignKey}", '=', "{$baseTable}.{$basePrimaryKey}");
            $this->applyStandardConstraints($join, $relationshipTable, $relationshipModel);
        });
    }

    public function joinThroughRelationship(
        Builder $subQuery,
        $relationInstance
    ): void {
        $baseTable = $subQuery->getModel()->getTable();

        $reflection = new ReflectionObject($relationInstance);
        $throughParentProperty = $reflection->getProperty('throughParent');
        $throughTable = $throughParentProperty->getValue($relationInstance)->getTable();

        $farTable = $relationInstance->getRelated()->getTable();

        $firstKey = $relationInstance->getFirstKeyName();
        $secondKey = $relationInstance->getSecondLocalKeyName();
        $localKey = $relationInstance->getLocalKeyName();
        $farKey = $relationInstance->getForeignKeyName();

        $throughModel = $throughParentProperty->getValue($relationInstance);
        $farModel = $relationInstance->getRelated();

        $this->joinThroughTable($subQuery, $throughTable, $firstKey, $baseTable, $localKey, $throughModel);
        $this->joinFarTable($subQuery, $farTable, $farKey, $throughTable, $secondKey, $farModel);
    }

    private function joinThroughTable(
        Builder $subQuery,
        string $throughTable,
        string $firstKey,
        string $baseTable,
        string $localKey,
        ?object $throughModel = null
    ): void {
        $subQuery->join($throughTable, function (JoinClause $join) use (
            $throughTable,
            $firstKey,
            $baseTable,
            $localKey,
            $throughModel
        ): void {
            $join->on("{$throughTable}.{$firstKey}", '=', "{$baseTable}.{$localKey}");
            $this->applyStandardConstraints($join, $throughTable, $throughModel);
        });
    }

    private function joinFarTable(
        Builder $subQuery,
        string $farTable,
        string $farKey,
        string $throughTable,
        string $secondKey,
        ?object $farModel = null
    ): void {
        $subQuery->join($farTable, function (JoinClause $join) use (
            $farTable,
            $farKey,
            $throughTable,
            $secondKey,
            $farModel
        ): void {
            $join->on("{$farTable}.{$farKey}", '=', "{$throughTable}.{$secondKey}");
            $this->applyStandardConstraints($join, $farTable, $farModel);
        });
    }

    private function applyStandardConstraints(JoinClause $join, string $tableAlias, ?object $model = null): void
    {
        $this->applySoftDeleteConstraint($join, $tableAlias, $model);
        $this->applyTenantConstraint($join, $tableAlias, $model);
    }

    private function applySoftDeleteConstraint(JoinClause $join, string $tableAlias, ?object $model = null): void
    {
        // Only apply soft delete constraint if we have a model and it uses soft deletes
        if ($model && $this->usesSoftDeletes($model)) {
            $join->whereNull("{$tableAlias}.deleted_at");
        }
    }

    private function usesSoftDeletes(object $model): bool
    {
        return method_exists($model, 'getDeletedAtColumn') &&
               in_array(SoftDeletes::class, class_uses_recursive($model), true);
    }

    private function applyTenantConstraint(JoinClause $join, string $tableAlias, ?object $model = null): void
    {
        if (! Utils::isTenantEnabled() || ! $model instanceof Model) {
            return;
        }

        $tenantColumnName = config('data-lens.column_names.tenant_foreign_key', 'tenant_id');

        // Inspect the connection the join actually runs on: a JoinClause keeps its parent
        // query's connection, whatever the joined model would resolve on its own.
        $reportingModel = clone $model;
        $reportingModel->setConnection($join->getConnection()->getName());

        if (! TenantColumnInspector::shouldApplyTenantScope(new ($model::class), $reportingModel, $tenantColumnName)) {
            return;
        }

        $tenantId = TenantResolver::tenantIdForQuery();

        if ($tenantId !== null) {
            $join->where("{$tableAlias}.{$tenantColumnName}", '=', $tenantId);
        }
    }
}

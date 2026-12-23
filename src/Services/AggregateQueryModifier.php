<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Padmission\DataLens\Columns\Table\Aggregate\AggregateFilterApplier;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Support\AggregateColumnNaming;
use Padmission\DataLens\Support\AggregateFieldResolver;

class AggregateQueryModifier
{
    public function __construct(private readonly AggregateFilterApplier $filterApplier = new AggregateFilterApplier) {}

    /**
     * Apply aggregate loading to a query based on report columns
     */
    public function apply(Builder $query, CustomReport $report): Builder
    {
        $columns = collect($report->columns ?? [])
            ->map(function ($column) use ($query): ?ColumnData {
                $columnData = $column instanceof ColumnData ? $column : ColumnData::from($column);

                if ($columnData->classification !== ColumnClassification::AGGREGATE) {
                    return null;
                }
                if (! $columnData->aggregateFunction instanceof AggregateFunction) {
                    return null;
                }
                if (in_array($columnData->relationship, [null, '', '0'], true)) {
                    return null;
                }
                if (ModelService::isCustomField($columnData->field)) {
                    return null;
                }
                if (ModelService::reachesDataLensModel($query->getModel(), $columnData->relationship)) {
                    return null;
                }
                if (! ModelService::isRelationshipAllowed($query->getModel(), $columnData->relationship)) {
                    return null;
                }

                $relatedModel = ModelService::getClassFromRelationship($query->getModel(), $columnData->relationship);
                if ($relatedModel === null || ModelService::isModelExcluded($relatedModel)) {
                    return null;
                }

                $field = trim($columnData->field);
                if ($field !== '' && $field !== '*' && ! ModelService::isFieldAllowed($relatedModel, $field)) {
                    return null;
                }

                return $columnData;
            })
            ->filter()
            ->values();

        foreach ($columns as $columnData) {
            $this->applyAggregateColumn($query, $columnData, $columns);
        }

        return $query;
    }

    /**
     * @param  Collection<int, ColumnData>  $siblings
     */
    private function applyAggregateColumn(Builder $query, ColumnData $columnData, Collection $siblings): void
    {
        $relationship = $columnData->relationship;
        $function = $columnData->aggregateFunction;
        $alias = AggregateColumnNaming::alias($columnData, $siblings);
        $callback = $this->buildFilterCallback($columnData);
        $aggregateField = $this->resolveAggregateField($query->getModel(), $relationship, $columnData->field);
        $relation = $callback
            ? ["{$relationship} as {$alias}" => $callback]
            : ["{$relationship} as {$alias}"];

        match ($function) {
            AggregateFunction::COUNT => $query->withCount($relation),
            AggregateFunction::SUM => $query->withSum($relation, $aggregateField),
            AggregateFunction::AVG => $query->withAvg($relation, $aggregateField),
            AggregateFunction::MIN => $query->withMin($relation, $aggregateField),
            AggregateFunction::MAX => $query->withMax($relation, $aggregateField),
            AggregateFunction::COUNT_DISTINCT, AggregateFunction::CONCATENATE => null,
        };
    }

    private function buildFilterCallback(ColumnData $columnData): ?callable
    {
        if ($columnData->settings?->aggregateFilters === null || $columnData->settings?->aggregateFilters === []) {
            return null;
        }

        return function (Builder $query) use ($columnData): void {
            $this->filterApplier->applyFilters($query, $columnData);
        };
    }

    /**
     * Resolve the actual field to use for aggregation, handling pivot fields
     */
    private function resolveAggregateField(Model | string $model, string $relationship, ?string $field): ?string
    {
        if (in_array($field, [null, '', '0'], true)) {
            return $field;
        }

        $relation = ModelService::resolveRelation($model, $relationship);

        if (! $relation instanceof Relation) {
            return $field;
        }

        return AggregateFieldResolver::pivotColumn($relation, $field, AggregateFieldResolver::relatedHasColumn($relation, $field)) ?? $field;
    }
}

<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Table;

use Illuminate\Database\Eloquent\Builder;
use Padmission\DataLens\Data\Filters\FilterGroupData;
use Padmission\DataLens\Enums\LogicOperator;
use Padmission\DataLens\Models\CustomReport;
use Spatie\LaravelData\DataCollection;

class TableFilterBuilder
{
    /**
     * Applies filters to the query builder with a fluent interface.
     */
    public static function apply(
        Builder $query,
        ?DataCollection $filters,
        string $baseModel,
        ?LogicOperator $globalLogicOperator = null,
        ?CustomReport $report = null
    ): Builder {
        if (self::shouldSkipFiltering($filters)) {
            return $query;
        }

        return $query->where(function (Builder $query) use ($filters, $baseModel, $globalLogicOperator): void {
            $globalOperator = $globalLogicOperator ?? LogicOperator::OR;
            $context = new FilterContext;

            self::applyFilterGroups($query, $filters, $baseModel, $context, $globalOperator);
        });
    }

    /**
     * Checks if filtering should be skipped
     */
    private static function shouldSkipFiltering(?DataCollection $filters): bool
    {
        return ! $filters instanceof DataCollection || $filters->count() === 0;
    }

    /**
     * Applies all filter groups to the query
     */
    private static function applyFilterGroups(
        Builder $query,
        DataCollection $filters,
        string $baseModel,
        FilterContext $context,
        LogicOperator $globalOperator
    ): void {
        $isFirst = true;

        foreach ($filters as $filterGroup) {
            if ($isFirst) {
                self::applyFirstFilterGroup($query, $filterGroup, $baseModel, $context);
                $isFirst = false;

                continue;
            }

            self::applySubsequentFilterGroup(
                $query,
                $filterGroup,
                $baseModel,
                $context,
                $globalOperator
            );
        }
    }

    /**
     * Applies the first filter group to start the chain
     */
    private static function applyFirstFilterGroup(
        Builder $query,
        FilterGroupData $filterGroup,
        string $baseModel,
        FilterContext $context
    ): void {
        $query->where(function (Builder $groupQuery) use ($filterGroup, $baseModel, $context): void {
            self::applyExpressionsToGroup($groupQuery, $filterGroup, $baseModel, $context);
        });
    }

    /**
     * Applies subsequent filter groups with appropriate logic operator
     */
    private static function applySubsequentFilterGroup(
        Builder $query,
        FilterGroupData $filterGroup,
        string $baseModel,
        FilterContext $context,
        LogicOperator $globalOperator
    ): void {
        $method = $globalOperator === LogicOperator::AND ? 'where' : 'orWhere';

        $query->{$method}(function (Builder $groupQuery) use ($filterGroup, $baseModel, $context): void {
            self::applyExpressionsToGroup($groupQuery, $filterGroup, $baseModel, $context);
        });
    }

    /**
     * Applies all expressions within a filter group
     */
    private static function applyExpressionsToGroup(
        Builder $query,
        FilterGroupData $filterGroup,
        string $baseModel,
        FilterContext $context
    ): void {
        // Get group's logic operator (default to AND if not specified)
        $groupLogicOperator = $filterGroup->data->logicOperator ?? LogicOperator::AND;
        $isFirst = true;

        foreach ($filterGroup->data->expressions as $expression) {
            if ($isFirst) {
                $context->applyFilter($query, $expression, $baseModel);
                $isFirst = false;

                continue;
            }

            if ($groupLogicOperator === LogicOperator::AND) {
                // For AND logic, continue the chain directly
                $context->applyFilter($query, $expression, $baseModel);
            } else {
                // For OR logic, use orWhere to create a new condition
                $query->orWhere(function (Builder $orQuery) use ($expression, $baseModel, $context): void {
                    $context->applyFilter($orQuery, $expression, $baseModel);
                });
            }
        }
    }
}

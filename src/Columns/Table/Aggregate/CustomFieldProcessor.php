<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Table\Aggregate;

use Exception;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\SafeIdentifierEscaper;
use Padmission\DataLens\Support\AggregateColumnNaming;
use Padmission\DataLens\Support\CustomFieldTenantConstraint;

class CustomFieldProcessor
{
    /**
     * Cache for custom field data to prevent redundant lookups
     *
     * @var array<string, mixed>
     */
    private static array $customFieldCache = [];

    /**
     * Cache for the ids of every custom field row sharing a code, keyed the
     * same way as $customFieldCache.
     *
     * @var array<string, array<int, int|string>>
     */
    private static array $customFieldIdsCache = [];

    /**
     * Drop the process-level custom field cache.
     *
     * The cache is static and therefore survives for the lifetime of the
     * process, which matters for long-running workers (Horizon, Octane) where
     * tenant context changes between jobs, and for test suites that share one
     * process across many scenarios.
     */
    public static function clearCache(): void
    {
        self::$customFieldCache = [];
        self::$customFieldIdsCache = [];
    }

    public function __construct(
        private readonly AggregateColumnFormatter $formatter,
        private readonly AggregateFilterApplier $filterApplier
    ) {}

    /**
     * Set up a column for custom field aggregation
     */
    public function configureCustomFieldColumn(
        TextColumn $column,
        Model $dataModel,
        ColumnData $columnData,
        ?Collection $reportColumns = null
    ): void {
        // Validate and fetch custom field
        $customField = $this->getCustomFieldData($dataModel, $columnData);

        if (! $customField) {
            // If custom field doesn't exist, return zero/empty
            $column->state(0)->sortable(false);

            return;
        }

        // Determine the value column based on custom field type
        $valueColumn = $customField->getValueColumn();

        // Setup batch loading of data and sorting
        $customFieldIds = $this->getCustomFieldIdsData($dataModel, $columnData);
        $this->configureBatchLoading($column, $valueColumn, $customFieldIds, $customField->code, $columnData, $reportColumns ?? collect([$columnData]));

        // Apply appropriate formatting based on custom field type
        $this->formatter->format($column, $columnData, $customField);
    }

    /**
     * Configure batch loading of custom field values
     *
     * @param  array<int, int|string>  $customFieldIds
     */
    private function configureBatchLoading(
        TextColumn $column,
        string $valueColumn,
        array $customFieldIds,
        string $customFieldCode,
        ColumnData $columnData,
        Collection $reportColumns
    ): void {
        if (! $columnData->aggregateFunction instanceof AggregateFunction) {
            $column->state($this->getDefaultValueForFunction($columnData))->sortable(false);

            return;
        }

        $aggregateAlias = $columnData->relationship . '_custom_field_' . $customFieldCode . '_' . strtolower($columnData->aggregateFunction->value) . '_' . $valueColumn;

        if ($columnData->aggregateFunction === AggregateFunction::COUNT_DISTINCT) {
            $aggregateAlias = $columnData->relationship . '_custom_field_' . $customFieldCode . '_distinct_count_' . $valueColumn;
        } elseif ($columnData->aggregateFunction === AggregateFunction::CONCATENATE) {
            $aggregateAlias = $columnData->relationship . '_custom_field_' . $customFieldCode . '_concat_values_' . $valueColumn;
        }

        $aggregateAlias = AggregateColumnNaming::disambiguate($aggregateAlias, $columnData, $reportColumns);

        $column->name($aggregateAlias);

        // Assign $this to a local variable to be used in the closure
        $processorInstance = $this;

        $column->getStateUsing(function (Model $record) use (
            $aggregateAlias,
            $columnData,
            $customFieldIds,
            $valueColumn,
            $processorInstance // Use the local variable here
        ) {
            // Check if the value is already loaded (e.g., by sorting or an explicit global selectSub)
            if (isset($record->{$aggregateAlias})) {
                // Value is already present on the model, use it.
                return $record->{$aggregateAlias} ?? $processorInstance->getDefaultValueForFunction($columnData);
            }

            // Fallback: Value not pre-loaded. Fetch it for this specific record and column.
            $parentModelInstance = $record;

            try {
                $relationName = $columnData->relationship;
                $relation = ModelService::resolveRelation($parentModelInstance, (string) $relationName);

                if (! $relation instanceof Relation) {
                    Log::warning("DataLens Aggregate: Relation '{$relationName}' not found on model " . $parentModelInstance::class . " for custom field '{$aggregateAlias}'.");

                    return $processorInstance->getDefaultValueForFunction($columnData);
                }

                $relatedModel = $relation->getRelated();
                $relatedTable = $relatedModel->getTable();
                $relatedModelKeyName = $relatedModel->getKeyName();

                $singleRecordQuery = DB::connection(DataLens::resolveConnectionFor($parentModelInstance))
                    ->table('custom_field_values as cfv')
                    ->join($relatedTable . ' as subq_related', 'subq_related.' . $relatedModelKeyName, '=', 'cfv.entity_id')
                    ->whereIn('cfv.custom_field_id', $customFieldIds);

                CustomFieldTenantConstraint::apply($singleRecordQuery, 'cfv');

                if ($relation instanceof BelongsTo) {
                    $singleRecordQuery->where('subq_related.' . $relation->getOwnerKeyName(), '=', $parentModelInstance->{$relation->getForeignKeyName()});
                } elseif ($relation instanceof MorphTo) {
                    Log::warning("DataLens Aggregate: MorphTo relations ('{$relationName}') are complex and not fully supported for on-demand fetching in custom field '{$aggregateAlias}'.");

                    return $processorInstance->getDefaultValueForFunction($columnData);
                } elseif ($relation instanceof MorphMany || $relation instanceof MorphOne) {
                    $singleRecordQuery->where(
                        'subq_related.' . $relation->getForeignKeyName(),
                        '=',
                        $parentModelInstance->{$relation->getLocalKeyName()}
                    );
                    $singleRecordQuery->where(
                        'subq_related.' . $relation->getMorphType(),
                        $relation->getMorphClass()
                    );
                } else {
                    $singleRecordQuery->where('subq_related.' . $relation->getForeignKeyName(), '=', $parentModelInstance->{$relation->getLocalKeyName()});
                }

                if ($columnData->settings?->aggregateFilters !== null && $columnData->settings?->aggregateFilters !== []) {
                    // Use a standardized approach to applying filters that matches other parts of the codebase
                    $subQueryColumnData = clone $columnData;
                    $subQueryColumnData->settings = clone $columnData->settings;

                    // Transform field references consistently using the same alias as the query join
                    $originalAggregateFilters = $columnData->settings->aggregateFilters ?? [];
                    $massagedAggregateFilters = json_decode(json_encode($originalAggregateFilters), true);

                    array_walk_recursive($massagedAggregateFilters, function (&$val, $key): void {
                        if ($key === 'field' && is_string($val) && ! str_contains($val, '.')) {
                            // Use 'subq_related' because that's the alias used in this query
                            $val = 'subq_related.' . $val;
                        }
                    });
                    $subQueryColumnData->settings->aggregateFilters = $massagedAggregateFilters;

                    // Apply the filters with the modified data
                    $processorInstance->filterApplier->applyFilters($singleRecordQuery, $subQueryColumnData);
                }

                // Handle CONCATENATE specially - use PHP-level concatenation for database compatibility
                if ($columnData->aggregateFunction === AggregateFunction::CONCATENATE) {
                    $values = $singleRecordQuery
                        ->distinct()
                        ->pluck("cfv.{$valueColumn}")
                        ->filter(fn ($value): bool => $value !== null && $value !== '')
                        ->unique()
                        ->implode(', ');

                    $aggregateValue = $values !== '' ? $values : null;
                } else {
                    // Handle COUNT_DISTINCT specially as it requires different SQL syntax
                    $escapedValueColumn = SafeIdentifierEscaper::escapeColumnName($valueColumn);
                    if ($columnData->aggregateFunction === AggregateFunction::COUNT_DISTINCT) {
                        $rawAggregateExpression = "COUNT(DISTINCT cfv.{$escapedValueColumn})";
                    } else {
                        $rawAggregateExpression = strtoupper($columnData->aggregateFunction->value) . "(cfv.{$escapedValueColumn})";
                    }

                    $aggregateValue = $singleRecordQuery->value(DB::raw($rawAggregateExpression));
                }

                $record->{$aggregateAlias} = $aggregateValue;

                return $aggregateValue ?? $processorInstance->getDefaultValueForFunction($columnData);

            } catch (Exception $e) {
                Log::error("DataLens Aggregate: Error in getStateUsing for custom field '{$aggregateAlias}' (record ID {$parentModelInstance->getKey()}): " . $e->getMessage(), [
                    'exception' => $e,
                    'columnData' => $columnData,
                ]);

                return $processorInstance->getDefaultValueForFunction($columnData);
            }
        });

        // Sorting configuration remains the same
        $this->configureSorting($column, $valueColumn, $customFieldIds, $columnData, $aggregateAlias);
    }

    /**
     * Configure custom field column sorting
     *
     * @param  array<int, int|string>  $customFieldIds
     */
    private function configureSorting(
        TextColumn $column,
        string $valueColumn,
        array $customFieldIds,
        ColumnData $columnData,
        string $aggregateAlias
    ): void {
        if (! $columnData->aggregateFunction instanceof AggregateFunction || (in_array($columnData->relationship, [null, '', '0'], true))) {
            $column->sortable(false);

            return;
        }

        // CONCATENATE cannot be sorted as it has no SQL equivalent
        if ($columnData->aggregateFunction === AggregateFunction::CONCATENATE) {
            $column->sortable(false);

            return;
        }

        $column->sortable(query: function (Builder $query, string $direction) use (
            $valueColumn,
            $customFieldIds,
            $columnData,
            $aggregateAlias
        ) {
            $parentModelInstance = $query->getModel();
            $parentTable = $parentModelInstance->getTable();

            try {
                $relation = ModelService::resolveRelation($parentModelInstance, (string) $columnData->relationship);

                if (! $relation instanceof Relation) {
                    return $query;
                }

                $relatedModel = $relation->getRelated();
                $relatedTable = $relatedModel->getTable();
                $relatedModelKeyName = $relatedModel->getKeyName();

                // Handle COUNT_DISTINCT specially as it requires different SQL syntax
                $escapedValueColumn = SafeIdentifierEscaper::escapeColumnName($valueColumn);
                if ($columnData->aggregateFunction === AggregateFunction::COUNT_DISTINCT) {
                    $rawAggregateExpression = "COUNT(DISTINCT cfv.{$escapedValueColumn})";
                } else {
                    $rawAggregateExpression = strtoupper($columnData->aggregateFunction->value) . "(cfv.{$escapedValueColumn})";
                }

                $subQuery = DB::connection(DataLens::resolveConnectionFor($parentModelInstance))
                    ->table('custom_field_values as cfv')
                    ->selectRaw($rawAggregateExpression)
                    ->join($relatedTable . ' as subq_related', 'subq_related.' . $relatedModelKeyName, '=', 'cfv.entity_id')
                    ->whereIn('cfv.custom_field_id', $customFieldIds);

                CustomFieldTenantConstraint::apply($subQuery, 'cfv');

                if ($relation instanceof BelongsTo) {
                    $subQuery->whereColumn('subq_related.' . $relation->getOwnerKeyName(), '=', $parentTable . '.' . $relation->getForeignKeyName());
                } elseif ($relation instanceof MorphMany || $relation instanceof MorphOne) {
                    $subQuery->whereColumn(
                        'subq_related.' . $relation->getForeignKeyName(),
                        '=',
                        $parentTable . '.' . $relation->getLocalKeyName()
                    );
                    $subQuery->where(
                        'subq_related.' . $relation->getMorphType(),
                        $relation->getMorphClass()
                    );
                } else {
                    $subQuery->whereColumn('subq_related.' . $relation->getForeignKeyName(), '=', $parentTable . '.' . $relation->getLocalKeyName());
                }

                if ($columnData->settings?->aggregateFilters !== null && $columnData->settings?->aggregateFilters !== []) {
                    // Create a deep copy of ColumnData to modify filters for the subquery context
                    $subQueryColumnData = clone $columnData;
                    $subQueryColumnData->settings = clone $columnData->settings;
                    $originalAggregateFilters = $columnData->settings->aggregateFilters;
                    $massagedAggregateFilters = [];

                    if (is_array($originalAggregateFilters)) {
                        // This deep clone is crucial for nested arrays/objects within filters
                        $massagedAggregateFilters = json_decode(json_encode($originalAggregateFilters), true);

                        array_walk_recursive($massagedAggregateFilters, function (&$value, $key): void {
                            // If a filter condition targets a field, prefix it with 'subq_related.'
                            // This assumes filters are primarily 'field_expression' directly on the related model.
                            // More complex filter structures might need more sophisticated path rewriting.
                            if ($key === 'field' && is_string($value) && ! str_contains($value, '.')) {
                                $value = 'subq_related.' . $value;
                            }
                        });
                    }
                    $subQueryColumnData->settings->aggregateFilters = $massagedAggregateFilters;

                    // Apply filters using the modified ColumnData
                    $this->filterApplier->applyFilters($subQuery, $subQueryColumnData);
                }

                return $query->selectSub($subQuery->limit(1), $aggregateAlias)
                    ->orderBy($aggregateAlias, $direction);

            } catch (Exception $e) {
                Log::error("Error configuring sort for custom field aggregate column '{$aggregateAlias}': " . $e->getMessage(), [
                    'columnData' => $columnData,
                    'exception' => $e,
                ]);

                // Fallback: make column not sortable if an error occurs
                // To prevent UI error, but still allow table to load. $query is returned unmodified.
                return $query;
            }
        });
    }

    /**
     * Get default value based on the aggregate function
     */
    private function getDefaultValueForFunction(ColumnData $columnData): ?int
    {
        if (! $columnData->aggregateFunction instanceof AggregateFunction) {
            return null;
        }

        return match ($columnData->aggregateFunction->value) {
            'count', 'count_distinct' => 0,
            default => null,
        };
    }

    /**
     * Get and cache custom field data to prevent redundant lookups
     *
     * @return object|null The custom field object or null if not found
     */
    public function getCustomFieldData(Model $dataModel, ColumnData $columnData): ?object
    {
        // The tenant belongs in the key: custom fields are tenant-scoped, so two
        // tenants can define the same code on the same model. Without it this
        // process-level static hands one tenant's CustomField to another.
        $cacheKey = md5(implode(':', [
            $dataModel::class,
            (string) $columnData->relationship,
            $columnData->field,
            (string) CustomFieldTenantConstraint::currentTenantKey(),
        ]));

        // Return from cache if available
        if (isset(self::$customFieldCache[$cacheKey])) {
            return self::$customFieldCache[$cacheKey];
        }

        try {
            // Get the related model class from the relationship
            $relationshipModelClass = ModelService::getClassFromRelationship(
                $dataModel,
                $columnData->relationship
            );

            if (in_array($relationshipModelClass, [null, '', '0'], true)) {
                return null;
            }

            $relationshipModel = app($relationshipModelClass);

            // Get the custom field
            $customField = ModelService::getCustomField($relationshipModel, $columnData->field);

            // Cache the result
            self::$customFieldCache[$cacheKey] = $customField;

            return $customField;
        } catch (Exception) {
            return null;
        }
    }

    /**
     * Ids of every custom field row sharing the requested code, for the
     * relationship's related model. Sibling rows from cloned form versions
     * store values under different ids, so aggregation must widen past the
     * single definition row getCustomFieldData() resolves.
     *
     * @return array<int, int|string>
     */
    private function getCustomFieldIdsData(Model $dataModel, ColumnData $columnData): array
    {
        $cacheKey = md5(implode(':', [
            $dataModel::class,
            (string) $columnData->relationship,
            $columnData->field,
            (string) CustomFieldTenantConstraint::currentTenantKey(),
            'ids',
        ]));

        if (isset(self::$customFieldIdsCache[$cacheKey])) {
            return self::$customFieldIdsCache[$cacheKey];
        }

        try {
            $relationshipModelClass = ModelService::getClassFromRelationship(
                $dataModel,
                $columnData->relationship
            );

            if (in_array($relationshipModelClass, [null, '', '0'], true)) {
                return self::$customFieldIdsCache[$cacheKey] = [];
            }

            $relationshipModel = app($relationshipModelClass);

            return self::$customFieldIdsCache[$cacheKey] = ModelService::getCustomFieldIds($relationshipModel, $columnData->field);
        } catch (Exception) {
            return self::$customFieldIdsCache[$cacheKey] = [];
        }
    }
}

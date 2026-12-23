<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Table\Aggregate;

use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\VirtualColumnQueryModifier;
use Padmission\DataLens\Support\AggregateColumnNaming;
use Padmission\DataLens\Support\AggregateFieldResolver;
use Padmission\DataLens\Support\SchemaColumnInspector;

class StandardFieldProcessor
{
    /** @var array<string, bool> */
    private array $tableColumns = [];

    public function __construct(
        private readonly AggregateColumnFormatter $formatter,
        private readonly AggregateFilterApplier $filterApplier
    ) {}

    /**
     * Configure a column for standard field aggregation
     */
    public function configureStandardColumn(
        TextColumn $column,
        Model $dataModel,
        ColumnData $columnData,
        ?Collection $reportColumns = null
    ): void {
        if (! $columnData->aggregateFunction instanceof AggregateFunction) {
            return;
        }

        $relationship = $columnData->relationship ?? '';
        if ($relationship === '' || ! ModelService::isRelationshipAllowed($dataModel, $relationship)) {
            return;
        }

        $relatedModel = ModelService::getClassFromRelationship($dataModel, $relationship);
        if ($relatedModel === null || ModelService::isModelExcluded($relatedModel)) {
            return;
        }

        $field = trim($columnData->field);
        if ($field !== '' && $field !== '*' && ! ModelService::isFieldAllowed($relatedModel, $field)) {
            return;
        }

        $reportColumns ??= collect([$columnData]);

        if ($columnData->aggregateFunction === AggregateFunction::COUNT_DISTINCT) {
            $this->configureCountDistinctColumn($column, $columnData);

            return;
        }

        if ($columnData->aggregateFunction === AggregateFunction::CONCATENATE) {
            $this->configureConcatenateColumn($column, $columnData);

            return;
        }

        $this->configureRegularAggregateColumn($column, $columnData, $reportColumns);

        $this->formatter->format($column, $columnData);
    }

    /**
     * Configure a regular aggregate column with optimized batch loading
     */
    private function configureRegularAggregateColumn(
        TextColumn $column,
        ColumnData $columnData,
        Collection $reportColumns
    ): void {
        $aggregateAlias = AggregateColumnNaming::alias($columnData, $reportColumns);

        $column->name($aggregateAlias);

        // Set up the column to get its state directly from the model's attribute
        // This assumes the aggregate (e.g., 'comments_count') is already loaded on the model.
        $column->getStateUsing(function (Model $record) use ($aggregateAlias, $columnData) {
            // Access the eager-loaded aggregate
            $value = $record->{$aggregateAlias};

            // Return the value, or default if not found or null
            return $value ?? $this->getDefaultValueForFunction($columnData);
        });

        // Make column sortable using standard relation methods if applicable
        // The sorting should ideally target the alias too, if Filament supports it directly.
        // If not, custom sorting logic might be needed for some cases.
        $this->configureStandardSorting($column, $columnData);
    }

    /**
     * Configure standard column sorting
     */
    private function configureStandardSorting(TextColumn $column, ColumnData $columnData): void
    {
        if (! $columnData->aggregateFunction instanceof AggregateFunction || (in_array($columnData->relationship, [null, '', '0'], true))) {
            $column->sortable(false);

            return;
        }

        // Create a filtering callback for the relationship
        // This is crucial for ensuring filters apply to the aggregate calculation for sorting.
        $filterCallback = function (Builder $query) use ($columnData): Builder | \Illuminate\Database\Query\Builder {
            if ($columnData->settings?->aggregateFilters !== null && $columnData->settings?->aggregateFilters !== []) {
                return $this->filterApplier->applyFilters($query, $columnData);
            }

            return $query;
        };

        // Define the relationship with filter
        $relationshipWithFilter = [$columnData->relationship => $filterCallback];

        // Filament's built-in sort methods for aggregates operate on the relationship and field.
        // We need to ensure this still works or adapt if Filament can sort by the pre-calculated alias.
        // For now, let's assume the existing logic for sorting based on relationship and field is preferred
        // as Filament handles the underlying query.
        // If direct sorting on $aggregateAlias is needed and supported by Filament, this can be changed.

        // Sort by the select alias, not the column name: duplicate copies of
        // one aggregate share the alias but are renamed to `{alias}__{n}`.
        $sortColumns = [$column->getName()];

        match ($columnData->aggregateFunction) {
            AggregateFunction::SUM => $column->sortable($sortColumns)->sum($relationshipWithFilter, $columnData->field),
            AggregateFunction::AVG => $column->sortable($sortColumns)->avg($relationshipWithFilter, $columnData->field),
            AggregateFunction::MIN => $column->sortable($sortColumns)->min($relationshipWithFilter, $columnData->field),
            AggregateFunction::MAX => $column->sortable($sortColumns)->max($relationshipWithFilter, $columnData->field),
            AggregateFunction::COUNT => $column->sortable($sortColumns)->counts($relationshipWithFilter),
            default => $column->sortable(false),
        };
    }

    /**
     * Configure a COUNT DISTINCT column
     */
    private function configureCountDistinctColumn(TextColumn $column, ColumnData $columnData): void
    {
        if (in_array($columnData->relationship, [null, '', '0'], true)) {
            return;
        }

        // For COUNT DISTINCT, we need a more custom approach since there's no built-in method
        $column->state(function ($record) use ($columnData) {
            if (ModelService::reachesDataLensModel($record, $columnData->relationship)) {
                return 0;
            }

            $relationship = ModelService::resolveRelation($record, $columnData->relationship, useProvidedInstance: true);

            if (! $relationship instanceof Relation) {
                return 0;
            }

            // Get the query builder from the relationship
            $query = $relationship->getQuery();

            if ($columnData->settings?->aggregateFilters !== null && $columnData->settings?->aggregateFilters !== []) {
                $query = $this->filterApplier->applyFilters($query, $columnData);
            }

            if (ModelService::isVirtualColumn($columnData->field)) {
                $sql = $this->resolveVirtualColumnSql($relationship, $columnData->field);

                if ($sql === null) {
                    return 0;
                }

                return $query->reorder()->distinct()->count(DB::raw("({$sql})"));
            }

            return $query->distinct()->count($this->qualifyAggregateField($relationship, $columnData->field));
        });

        // Apply count formatting
        $column->formatStateUsing(fn ($state) => $state ?? '0');

        // COUNT DISTINCT needs a custom sorting approach
        $column->sortable(false);
    }

    private function configureConcatenateColumn(TextColumn $column, ColumnData $columnData): void
    {
        if (in_array($columnData->relationship, [null, '', '0'], true)) {
            return;
        }

        $column->state(function ($record) use ($columnData) {
            if (ModelService::reachesDataLensModel($record, $columnData->relationship)) {
                return null;
            }

            $relationship = ModelService::resolveRelation($record, $columnData->relationship, useProvidedInstance: true);

            if (! $relationship instanceof Relation) {
                return null;
            }

            $query = $relationship->getQuery();

            if ($columnData->settings?->aggregateFilters !== null && $columnData->settings?->aggregateFilters !== []) {
                $query = $this->filterApplier->applyFilters($query, $columnData);
            }

            if (ModelService::isVirtualColumn($columnData->field)) {
                $sql = $this->resolveVirtualColumnSql($relationship, $columnData->field);

                if ($sql === null) {
                    return null;
                }

                $alias = VirtualColumnQueryModifier::getAlias(
                    ModelService::getVirtualColumnKey($columnData->field)
                );

                $rawValues = $query->reorder()
                    ->select(DB::raw("({$sql}) as {$alias}"))
                    ->distinct()
                    ->pluck($alias);
            } else {
                $rawValues = $query->reorder()->distinct()->pluck($this->qualifyAggregateField($relationship, $columnData->field));
            }

            $values = $rawValues
                ->filter(fn ($value): bool => $value !== null && $value !== '')
                ->unique()
                ->implode(', ');

            return $values !== '' ? $values : null;
        });

        $column->sortable(false);
    }

    private function qualifyAggregateField(Relation $relationship, string $field): string
    {
        $related = $relationship->getRelated();
        $pivotColumn = AggregateFieldResolver::pivotColumn($relationship, $field, fn (): bool => $this->tableHasColumn($related, $field));

        if ($pivotColumn !== null) {
            return $pivotColumn;
        }

        $relatedTable = $this->relatedTableReference($relationship->getQuery()->getQuery()->from, $related->getTable());

        if ($relatedTable === null || ! $this->tableHasColumn($related, $field)) {
            return $field;
        }

        return "{$relatedTable}.{$field}";
    }

    private function relatedTableReference(mixed $from, string $relatedTable): ?string
    {
        if (! is_string($from)) {
            return null;
        }

        [$table, $alias] = array_pad(preg_split('/\s+as\s+/i', trim($from)) ?: [], 2, null);

        return $table === $relatedTable ? ($alias ?? $table) : null;
    }

    private function tableHasColumn(Model $model, string $column): bool
    {
        return $this->tableColumns[DataLens::resolvedConnectionName($model) . ":{$model->getTable()}:{$column}"] ??= SchemaColumnInspector::tableHasColumn($model, $column);
    }

    /**
     * Resolve a virtual column field to the SQL expression defined on the
     * related model, so aggregate queries can select/count the real
     * expression instead of the literal `virtual::key` placeholder.
     */
    private function resolveVirtualColumnSql(Relation $relationship, string $field): ?string
    {
        $related = $relationship->getRelated();
        $definitions = ModelService::getVirtualColumnDefinitions($related::class);
        $definition = $definitions[ModelService::getVirtualColumnKey($field)] ?? null;

        if ($definition === null) {
            return null;
        }

        $sql = $definition->toSql($related->getTable());

        return ($sql === null || trim($sql) === '') ? null : $sql;
    }

    /**
     * Get default value based on aggregate function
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
}

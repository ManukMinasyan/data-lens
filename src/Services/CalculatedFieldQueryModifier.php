<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use DB;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Log;
use Padmission\DataLens\Columns\Table\Aggregate\AggregateFilterApplier;
use Padmission\DataLens\Data\CalculatedFieldExpression;
use Padmission\DataLens\Data\ColumnAliasData;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Support\AggregateColumnNaming;
use Padmission\DataLens\Support\AggregateFieldResolver;
use Padmission\DataLens\Support\CompiledExpression;
use Padmission\DataLens\Support\CustomFieldExpressionCompiler;
use Padmission\DataLens\Support\FallbackColumnNaming;
use Padmission\DataLens\Support\RelationColumnExpressionCompiler;
use Padmission\DataLens\Support\RelationshipPathSegment;

class CalculatedFieldQueryModifier
{
    private ?CustomReport $currentReport = null;

    private ?string $mainTableName = null;

    private ?string $driverName = null;

    /** @var array<string, array<int, mixed>> */
    private array $mappingBindings = [];

    /** @var array<int, mixed> */
    private array $pendingBindings = [];

    public function apply(Builder $query, CustomReport $report): Builder
    {
        $this->currentReport = $report;

        // Get the main table name from the query
        $this->mainTableName = $query->getModel()->getTable();

        $this->driverName = $query->getConnection()->getDriverName();
        $this->mappingBindings = [];
        $this->pendingBindings = [];

        try {
            $columns = collect($report->columns ?? []);
        } catch (InvalidArgumentException $e) {
            // If we can't get the columns normally, try to access raw data to add NULL for invalid fields
            Log::warning('Cannot access report columns normally, attempting raw access', [
                'error' => $e->getMessage(),
            ]);

            try {
                // Try to get raw column data
                $rawColumns = $report->getRawOriginal('columns');
                if (is_string($rawColumns)) {
                    $rawColumns = json_decode($rawColumns, true);
                }

                if (is_array($rawColumns)) {
                    // Select base columns
                    $query->select($this->mainTableName . '.*');

                    // Add NULL for each calculated field
                    foreach ($rawColumns as $column) {
                        if (is_array($column) &&
                            isset($column['classification']) &&
                            $column['classification'] === 'calculated' &&
                            isset($column['field'])) {
                            $userLabel = 'calculated_' . Str::snake($column['field']);
                            $safeAlias = $this->sanitizeAlias($userLabel);
                            $query->addSelect(DB::raw("NULL as {$safeAlias}"));
                        }
                    }
                }
            } catch (Exception $ex) {
                Log::error('Cannot access raw columns either', [
                    'error' => $ex->getMessage(),
                ]);
            }

            return $query;
        }
        $calculatedColumns = $this->getCalculatedColumns($columns);
        $aggregateColumns = $this->getAggregateColumns($columns);

        // AggregateQueryModifier already attached filtered withCount/withSum.
        // Resetting SELECT here would replace those with unfiltered subqueries.
        if ($calculatedColumns->isEmpty()) {
            return $query;
        }

        $availableColumns = $this->getAvailableColumnMappings($columns);

        // Ensure we select all base columns first (to avoid selectRaw replacing SELECT *)
        $query->select($this->mainTableName . '.*');

        if ($this->currentReport instanceof CustomReport) {
            (new AggregateQueryModifier)->apply($query, $this->currentReport);
        }

        if ($aggregateColumns->isNotEmpty()) {
            $this->addAggregateColumns($query, $aggregateColumns);
        }

        // Add calculated columns
        foreach ($calculatedColumns as $calculatedColumn) {
            $this->addCalculatedFieldToQuery($query, $calculatedColumn, $availableColumns);
        }

        // Also check for invalid calculated columns that were filtered out
        foreach ($columns as $column) {
            try {
                $columnData = ColumnData::from($column);
                // Skip if it's not calculated or was already processed
                if ($columnData->classification !== ColumnClassification::CALCULATED) {
                    continue;
                }
                if ($calculatedColumns->contains($column)) {
                    continue;
                }
            } catch (InvalidArgumentException $e) {
                // This is an invalid calculated column - add NULL for it
                // Try to extract the field name from the raw column data
                if (is_array($column) && isset($column['field'])) {
                    $userLabel = 'calculated_' . Str::snake($column['field']);
                    $safeAlias = $this->sanitizeAlias($userLabel);
                    $query->addSelect(DB::raw("NULL as {$safeAlias}"));
                    Log::warning('Added NULL for invalid calculated field', [
                        'field' => $column['field'] ?? 'unknown',
                        'safe_alias' => $safeAlias,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return $query;
    }

    private function reportModel(): ?Model
    {
        $modelClass = $this->currentReport?->data_model;

        if (! is_string($modelClass) || ! is_a($modelClass, Model::class, true)) {
            return null;
        }

        return new $modelClass;
    }

    private function getCalculatedColumns(Collection $columns): Collection
    {
        return $columns->filter(function ($column): bool {
            try {
                $columnData = ColumnData::from($column);

                return $columnData->classification === ColumnClassification::CALCULATED &&
                       $columnData->calculatedExpression instanceof CalculatedFieldExpression;
            } catch (InvalidArgumentException $e) {
                // Invalid expression - skip it during filtering, will be handled elsewhere
                Log::warning('Skipping invalid calculated field during filtering', [
                    'error' => $e->getMessage(),
                ]);

                return false;
            }
        });
    }

    private function getAggregateColumns(Collection $columns): Collection
    {
        return $columns->filter(function ($column): bool {
            try {
                $columnData = ColumnData::from($column);

                return $columnData->aggregateFunction instanceof AggregateFunction;
            } catch (InvalidArgumentException) {
                // Invalid column data - skip it
                return false;
            }
        });
    }

    private function getAvailableColumnMappings(Collection $columns): array
    {
        $mappings = [];
        $calculatedColumns = [];

        // First pass: map all non-calculated columns
        foreach ($columns as $column) {
            try {
                $columnData = ColumnData::from($column);

                if ($columnData->classification === ColumnClassification::CALCULATED) {
                    // Store calculated columns for second pass
                    $calculatedColumns[] = $columnData;

                    continue;
                }
            } catch (InvalidArgumentException $e) {
                // Invalid column data - skip it in mappings
                Log::warning('Skipping invalid column in mappings', [
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            // Get the proper column key that matches what was used in the UI
            $key = $this->getColumnKey($columnData);
            $this->pendingBindings = [];

            try {
                $sqlReference = $this->buildSqlReference($columnData);
            } catch (InvalidArgumentException $e) {
                // The field is not a usable SQL identifier. Leaving it out of
                // the mappings makes any expression referencing it fall through
                // to the escaper, which rejects it and yields a NULL column
                // instead of raw SQL.
                Log::warning('Skipping column with an unusable SQL reference in mappings', [
                    'field' => $columnData->field,
                    'error' => $e->getMessage(),
                ]);

                continue;
            }

            $mappings[$key] = $sqlReference;
            $this->syncMappingBindingsForKey($key);

            // Also map by field name for backward compatibility. Whenever this
            // legacy key is written, mappingBindings must match — including
            // clearing stale relationship/custom-field bindings when the new
            // fragment has none.
            if ($key !== $columnData->field) {
                $mappings[$columnData->field] = $sqlReference;
                $this->syncMappingBindingsForKey($columnData->field);
            }

            // Map aggregate columns by their generated name. Also map the
            // legacy `{relationship}_{function}_{field}` shape that was
            // produced by older releases of CalculatedFieldConfigAction —
            // existing reports persisted those operand strings into the
            // database before the alignment fix landed, so resolving them
            // here keeps those reports working without manual re-editing.
            if ($columnData->aggregateFunction instanceof AggregateFunction) {
                $aggregateName = $this->buildAggregateColumnName($columnData);
                $mappings[$aggregateName] = $sqlReference;
                $this->syncMappingBindingsForKey($aggregateName);

                $legacyName = $this->buildLegacyAggregateColumnName($columnData);
                if ($legacyName !== '' && ! isset($mappings[$legacyName])) {
                    $mappings[$legacyName] = $sqlReference;
                    $this->syncMappingBindingsForKey($legacyName);
                }
            }
        }

        // Second pass: map calculated columns (they can reference other calculated columns)
        // We need to expand calculated expressions recursively
        foreach ($calculatedColumns as $columnData) {
            if ($columnData->calculatedExpression instanceof CalculatedFieldExpression) {
                try {
                    $this->assertExpressionOperandsAllowed($columnData->calculatedExpression, $mappings);

                    // Generate the SQL expression for this calculated column
                    $compiledMapping = $columnData->calculatedExpression->toCompiledExpression(
                        $mappings,
                        $this->mappingBindings,
                        $this->driverName,
                    );
                    // Map both the field name and the calculated column name to the full expression
                    $mappings[$columnData->field] = $compiledMapping->sql;
                    $calculatedName = $this->getCalculatedColumnName($columnData);
                    $mappings[$calculatedName] = $compiledMapping->sql;

                    if ($compiledMapping->bindings !== []) {
                        $this->mappingBindings[$columnData->field] = $compiledMapping->bindings;
                        $this->mappingBindings[$calculatedName] = $compiledMapping->bindings;
                    }
                } catch (InvalidArgumentException $e) {
                    // Invalid expression - will be handled in addCalculatedFieldToQuery
                    Log::warning('Invalid calculated field expression during mapping', [
                        'field' => $columnData->field ?? 'unknown',
                        'error' => $e->getMessage(),
                    ]);
                } catch (Exception $e) {
                    // Catch any other exceptions to prevent them from bubbling up
                    Log::error('Unexpected error in calculated field mapping', [
                        'field' => $columnData->field ?? 'unknown',
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return $mappings;
    }

    /**
     * Get the column key that matches what was used in the UI selection
     */
    private function getColumnKey(ColumnData $columnData): string
    {
        // For aggregate columns, use the same naming as buildAggregateColumnName
        if ($columnData->aggregateFunction instanceof AggregateFunction) {
            return $this->buildAggregateColumnName($columnData);
        }

        // For simple columns with relationships
        if (! in_array($columnData->relationship, [null, '', '0'], true)) {
            return "{$columnData->relationship}.{$columnData->field}";
        }

        // Default: just use the field name
        return $columnData->field;
    }

    private function buildSqlReference(ColumnData $columnData): string
    {
        // Handle aggregate columns
        if ($columnData->aggregateFunction instanceof AggregateFunction) {
            // Skip CONCATENATE - it has no SQL equivalent and cannot be used in calculated expressions
            if ($columnData->aggregateFunction === AggregateFunction::CONCATENATE) {
                return 'NULL';
            }

            if (! $this->aggregateSourceAllowed($columnData)) {
                return 'NULL';
            }

            $compiled = $this->buildAggregateSubquery($columnData);
            $this->pendingBindings = $compiled->bindings;

            return "({$compiled->sql})";
        }

        // Custom fields live in the EAV value table, so `custom_fields::code` is
        // not a real column — emitting it verbatim produced invalid SQL.
        if (ModelService::isCustomField($columnData->field)) {
            $model = $this->reportModel();

            if (! $model instanceof Model) {
                return 'NULL';
            }

            $compiled = CustomFieldExpressionCompiler::compile(
                $model,
                $columnData->field,
                $columnData->relationship,
            );

            if (! $compiled instanceof CompiledExpression) {
                return 'NULL';
            }

            $this->pendingBindings = $compiled->bindings;

            return $compiled->sql;
        }

        // Handle relationship columns
        if (! in_array($columnData->relationship, [null, '', '0'], true)) {
            return $this->buildRelationshipReference($columnData);
        }

        // Handle simple columns. The value comes straight off the persisted
        // report JSON and callers interpolate the result into selectRaw(), so it
        // must be grammar-wrapped rather than emitted verbatim.
        // escapeColumnName() throws on anything that is not a plain identifier;
        // getAvailableColumnMappings() turns that into a skipped mapping.
        $model = $this->reportModel();
        if ($model instanceof Model && ! ModelService::isFieldAllowed($model, $columnData->field)) {
            throw new InvalidArgumentException("Column '{$columnData->field}' is not allowed.");
        }

        return SafeIdentifierEscaper::escapeColumnName($columnData->field);
    }

    private function buildAggregateColumnName(ColumnData $columnData): string
    {
        return AggregateColumnNaming::alias($columnData, $this->currentReport?->columns ?? []);
    }

    /**
     * Reproduces the operand key shape that CalculatedFieldConfigAction
     * generated before the COLUMN_NAME_FORMATS alignment fix. Used only to
     * keep already-persisted reports resolvable.
     */
    private function buildLegacyAggregateColumnName(ColumnData $columnData): string
    {
        if (! $columnData->aggregateFunction instanceof AggregateFunction) {
            return '';
        }

        $functionLower = strtolower($columnData->aggregateFunction->value);

        if (in_array($columnData->relationship, [null, '', '0'], true)) {
            return "{$functionLower}_{$columnData->field}";
        }

        return Str::snake(RelationshipPathSegment::relationOnlyPath($columnData->relationship)) . '_' . $functionLower . '_' . $columnData->field;
    }

    private function buildAggregateSubquery(ColumnData $columnData): CompiledExpression
    {
        $eloquent = $this->compileEloquentAggregateSubquery($columnData);

        if ($eloquent instanceof CompiledExpression) {
            return $eloquent;
        }

        $function = strtoupper($columnData->aggregateFunction->value);
        $field = SafeIdentifierEscaper::escapeColumnName($columnData->field);

        // MySQL uses COUNT(DISTINCT col) syntax, not COUNT_DISTINCT(col)
        $distinctModifier = '';
        if ($function === 'COUNT_DISTINCT') {
            $function = 'COUNT';
            $distinctModifier = 'DISTINCT ';
        }

        // Get the actual table name from the relationship
        $relationshipTable = $this->getTableNameForRelationship(RelationshipPathSegment::relationOnlyPath($columnData->relationship));
        $escapedRelationshipTable = SafeIdentifierEscaper::escapeTableName($relationshipTable);

        // Use the actual main table name instead of 'main_table'
        $mainTable = in_array($this->mainTableName, [null, '', '0'], true) ? 'main_table' : $this->mainTableName;
        $escapedMainTable = SafeIdentifierEscaper::escapeTableName($mainTable);

        // Check if this is a BelongsToMany relationship that requires a pivot table join
        $pivotInfo = $this->getPivotTableInfo(RelationshipPathSegment::relationOnlyPath($columnData->relationship));

        if ($pivotInfo !== null) {
            $escapedPivotTable = SafeIdentifierEscaper::escapeTableName($pivotInfo['table']);
            $escapedRelatedKey = SafeIdentifierEscaper::escapeColumnName($pivotInfo['relatedPivotKey']);
            $escapedForeignPivotKey = SafeIdentifierEscaper::escapeColumnName($pivotInfo['foreignPivotKey']);
            $escapedRelatedPrimaryKey = SafeIdentifierEscaper::escapeColumnName($pivotInfo['relatedKey']);
            $escapedParentKey = SafeIdentifierEscaper::escapeColumnName($pivotInfo['parentKey']);

            $sql = "SELECT {$function}({$distinctModifier}{$escapedRelationshipTable}.{$field}) FROM {$escapedRelationshipTable} INNER JOIN {$escapedPivotTable} ON {$escapedRelationshipTable}.{$escapedRelatedPrimaryKey} = {$escapedPivotTable}.{$escapedRelatedKey} WHERE {$escapedPivotTable}.{$escapedForeignPivotKey} = {$escapedMainTable}.{$escapedParentKey}";

            return $this->withAggregateFilters($sql, $columnData);
        }

        // Get the foreign key column name for HasMany-style relationships
        $foreignKey = $this->getForeignKeyForRelationship(RelationshipPathSegment::relationOnlyPath($columnData->relationship));
        $escapedForeignKey = SafeIdentifierEscaper::escapeColumnName($foreignKey);

        $escapedParentKey = SafeIdentifierEscaper::escapeColumnName($this->getParentKeyName());

        $sql = "SELECT {$function}({$distinctModifier}{$field}) FROM {$escapedRelationshipTable} WHERE {$escapedRelationshipTable}.{$escapedForeignKey} = {$escapedMainTable}.{$escapedParentKey}";

        return $this->withAggregateFilters($sql, $columnData);
    }

    private function compileEloquentAggregateSubquery(ColumnData $columnData): ?CompiledExpression
    {
        $model = $this->reportModel();
        $relationship = RelationshipPathSegment::relationOnlyPath((string) $columnData->relationship);

        if (! $model instanceof Model || $relationship === '') {
            return null;
        }

        $relation = ModelService::resolveRelation($model, $relationship);

        if (! $relation instanceof Relation) {
            return null;
        }

        $related = $relation->getRelated();
        $grammar = $related->newQuery()->getQuery()->getGrammar();
        $aggregateColumn = $this->eloquentAggregateColumn($relation, $columnData, $grammar);

        $expression = match ($columnData->aggregateFunction) {
            AggregateFunction::COUNT => 'count(*)',
            AggregateFunction::COUNT_DISTINCT => "count(distinct {$aggregateColumn})",
            default => sprintf('%s(%s)', strtolower((string) $columnData->aggregateFunction?->value), $aggregateColumn),
        };

        $query = $relation->getRelationExistenceQuery(
            $related->newQuery(),
            $model->newQuery(),
            new Expression($expression),
        )->setBindings([], 'select');

        $query->mergeConstraintsFrom($relation->getQuery());
        (new AggregateFilterApplier)->applyFilters($query, $columnData);

        $base = $query->toBase();
        $base->orders = null;
        $base->setBindings([], 'order');

        if (is_array($base->columns) && count($base->columns) > 1) {
            $base->columns = [$base->columns[0]];
            $base->bindings['select'] = [];
        }

        return new CompiledExpression($base->toSql(), $base->getBindings());
    }

    private function eloquentAggregateColumn(Relation $relation, ColumnData $columnData, mixed $grammar): string
    {
        $field = $columnData->field;

        return $grammar->wrap(
            AggregateFieldResolver::pivotColumn($relation, $field, AggregateFieldResolver::relatedHasColumn($relation, $field))
                ?? $relation->getRelated()->qualifyColumn($field)
        );
    }

    private function withAggregateFilters(string $sql, ColumnData $columnData): CompiledExpression
    {
        if (($columnData->settings?->aggregateFilters ?? []) === []) {
            return new CompiledExpression($sql);
        }

        $model = $this->reportModel();
        $relationship = RelationshipPathSegment::relationOnlyPath((string) $columnData->relationship);

        if (! $model instanceof Model) {
            return new CompiledExpression($sql);
        }

        $relation = ModelService::resolveRelation($model, $relationship);

        if (! $relation instanceof Relation) {
            return new CompiledExpression($sql);
        }

        $relatedQuery = $relation->getRelated()->newQuery();
        (new AggregateFilterApplier)->applyFilters($relatedQuery, $columnData);

        $baseQuery = $relatedQuery->getQuery();
        $compiledWheres = $baseQuery->getGrammar()->compileWheres($baseQuery);

        if (! is_string($compiledWheres) || trim($compiledWheres) === '') {
            return new CompiledExpression($sql);
        }

        $filterSql = preg_replace('/^\s*(where|on)\s+/i', '', $compiledWheres) ?? $compiledWheres;

        return new CompiledExpression(
            $sql . ' AND ' . $filterSql,
            $baseQuery->bindings['where'] ?? [],
        );
    }

    /**
     * @return array{table: string, foreignPivotKey: string, relatedPivotKey: string, parentKey: string, relatedKey: string}|null
     */
    private function getPivotTableInfo(string $relationshipName): ?array
    {
        if (! ($this->currentReport instanceof CustomReport) || ! $this->currentReport->data_model) {
            return null;
        }

        try {
            $modelClass = $this->currentReport->data_model;
            if (! class_exists($modelClass)) {
                return null;
            }

            $relationship = ModelService::resolveRelation($modelClass, $relationshipName);
            if (! $relationship instanceof BelongsToMany) {
                return null;
            }

            return [
                'table' => $relationship->getTable(),
                'foreignPivotKey' => $relationship->getForeignPivotKeyName(),
                'relatedPivotKey' => $relationship->getRelatedPivotKeyName(),
                'parentKey' => $relationship->getParentKeyName(),
                'relatedKey' => $relationship->getRelatedKeyName(),
            ];
        } catch (Exception $e) {
            if (config('app.debug')) {
                Log::debug('Could not get pivot table info from relationship', [
                    'relationship' => $relationshipName,
                    'error' => $e->getMessage(),
                ]);
            }

            return null;
        }
    }

    private function getForeignKeyForRelationship(string $relationshipName): string
    {
        // Try to get the actual foreign key from the model's relationship
        if ($this->currentReport instanceof CustomReport && $this->currentReport->data_model) {
            try {
                $modelClass = $this->currentReport->data_model;
                if (class_exists($modelClass)) {
                    $relationship = ModelService::resolveRelation($modelClass, $relationshipName);

                    if ($relationship instanceof Relation) {
                        // Get the foreign key from the relationship
                        if (method_exists($relationship, 'getForeignKeyName')) {
                            return $relationship->getForeignKeyName();
                        }

                        // Get the foreign key from the relationship
                        if (method_exists($relationship, 'getForeignKey')) {
                            // For HasMany relationships
                            $key = $relationship->getForeignKey();
                            // Remove table prefix if present
                            if (str_contains((string) $key, '.')) {
                                $parts = explode('.', (string) $key);

                                return end($parts);
                            }

                            return $key;
                        }
                    }
                }
            } catch (Exception $e) {
                if (config('app.debug')) {
                    Log::debug('Could not get foreign key from relationship', [
                        'relationship' => $relationshipName,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        // Fallback: Try to guess the foreign key based on the parent model
        if ($this->currentReport instanceof CustomReport && $this->currentReport->data_model) {
            try {
                $modelClass = $this->currentReport->data_model;
                if (class_exists($modelClass)) {
                    $model = new $modelClass;
                    $tableName = Str::singular($model->getTable());

                    return $tableName . '_id';
                }
            } catch (Exception) {
                // Ignore
            }
        }

        // Default fallback
        return 'parent_id';
    }

    private function getParentKeyName(): string
    {
        if ($this->currentReport instanceof CustomReport && $this->currentReport->data_model) {
            try {
                $modelClass = $this->currentReport->data_model;
                if (class_exists($modelClass)) {
                    return (new $modelClass)->getKeyName();
                }
            } catch (Exception) {
                // Ignore
            }
        }

        return 'id';
    }

    private function getTableNameForRelationship(string $relationshipName): string
    {
        // Try to get the actual table name from the model's relationship
        if ($this->currentReport instanceof CustomReport && $this->currentReport->data_model) {
            try {
                $modelClass = $this->currentReport->data_model;
                if (class_exists($modelClass)) {
                    $relationship = ModelService::resolveRelation($modelClass, $relationshipName);

                    if ($relationship instanceof Relation) {
                        // Get the related model from the relationship
                        $relatedModel = $relationship->getRelated();

                        // Return the table name from the related model
                        return $relatedModel->getTable();
                    }
                }
            } catch (Exception $e) {
                if (config('app.debug')) {
                    Log::debug('Could not get table name from relationship', [
                        'relationship' => $relationshipName,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        // Fallback: Map common relationship names to their actual table names
        $tableMapping = [
            'posts' => 'blog_posts',
            'authors' => 'blog_authors',
            'categories' => 'blog_categories',
            'comments' => 'blog_comments',
            'products' => 'shop_products',
            'orders' => 'shop_orders',
            'customers' => 'shop_customers',
            'brands' => 'shop_brands',
            'payments' => 'shop_payments',
            'orderAddresses' => 'shop_order_addresses',
        ];

        // Return the mapped table name if it exists, otherwise use snake_case of relationship
        return $tableMapping[$relationshipName] ?? Str::snake($relationshipName);
    }

    private function buildRelationshipReference(ColumnData $columnData): string
    {
        $model = $this->reportModel();

        if (! $model instanceof Model) {
            return 'NULL';
        }

        // Keep morph-branch encoding (relation@TargetFQCN) — the shared
        // compiler resolves the target table. Bare MorphTo stays NULL.
        $compiled = RelationColumnExpressionCompiler::compile(
            $model,
            (string) $columnData->relationship,
            $columnData->field,
        );

        if (! $compiled instanceof CompiledExpression || $compiled->isNull()) {
            return 'NULL';
        }

        $this->pendingBindings = $compiled->bindings;

        // RelationColumnExpressionCompiler already wraps the fragment in
        // parentheses.
        return $compiled->sql;
    }

    /**
     * Keep mappingBindings[key] aligned with the SQL fragment just written to
     * mappings[key]. Clearing when empty prevents a later unbound column that
     * shares a legacy field name from inheriting a prior operand's bindings.
     */
    private function syncMappingBindingsForKey(string $key): void
    {
        if ($this->pendingBindings !== []) {
            $this->mappingBindings[$key] = $this->pendingBindings;

            return;
        }

        unset($this->mappingBindings[$key]);
    }

    private function addCalculatedFieldToQuery(Builder $query, ColumnData | array $column, array $availableColumns): void
    {
        $columnData = ColumnData::from($column);
        $expression = $columnData->calculatedExpression;

        if (! $expression instanceof CalculatedFieldExpression) {
            return;
        }

        try {
            $safeAlias = $this->getSafeCalculatedColumnAlias($columnData);

            // Pre-validate the expression to avoid exceptions
            if ($expression->leftOperand === '' || $expression->rightOperand === '') {
                Log::warning('Invalid calculated field expression - empty operands', [
                    'field' => $columnData->field ?? 'unknown',
                    'leftOperand' => $expression->leftOperand,
                    'rightOperand' => $expression->rightOperand,
                ]);
                $query->addSelect(DB::raw("NULL as {$safeAlias}"));

                return;
            }

            $this->assertExpressionOperandsAllowed($expression, $availableColumns);

            $compiled = $expression->toCompiledExpression(
                $availableColumns,
                $this->mappingBindings,
                $this->driverName,
            );

            $query->selectRaw("{$compiled->sql} as {$safeAlias}", $compiled->bindings);
        } catch (InvalidArgumentException $e) {
            // Log the error and skip this calculated field
            Log::warning('Invalid calculated field expression', [
                'field' => $columnData->field ?? 'unknown',
                'label' => $columnData->label ?? 'unknown',
                'error' => $e->getMessage(),
            ]);

            // Add a NULL value for this column to maintain consistency
            $safeAlias = $this->getSafeCalculatedColumnAlias($columnData);
            $query->addSelect(DB::raw("NULL as {$safeAlias}"));
        } catch (Exception $e) {
            // Log unexpected errors but don't fail the entire query
            Log::error('Unexpected error in calculated field', [
                'field' => $columnData->field ?? 'unknown',
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Get a safe alias for calculated column (used in SQL queries)
     */
    private function getSafeCalculatedColumnAlias(ColumnData $columnData): string
    {
        return FallbackColumnNaming::sanitize($this->getCalculatedColumnName($columnData));
    }

    /**
     * Get the user-facing calculated column name (for display/mapping)
     */
    private function getCalculatedColumnName(ColumnData $columnData): string
    {
        if ($columnData->alias instanceof ColumnAliasData && ! in_array($columnData->alias->alias, [null, '', '0'], true)) {
            return Str::snake($columnData->alias->alias);
        }

        return 'calculated_' . Str::snake($columnData->field);
    }

    private function addAggregateColumns(Builder $query, Collection $columns): void
    {
        foreach ($columns as $column) {
            $columnData = ColumnData::from($column);

            if ($columnData->aggregateFunction instanceof AggregateFunction) {
                if (in_array($columnData->aggregateFunction, [
                    AggregateFunction::COUNT,
                    AggregateFunction::SUM,
                    AggregateFunction::AVG,
                    AggregateFunction::MIN,
                    AggregateFunction::MAX,
                    AggregateFunction::CONCATENATE,
                ], true)) {
                    continue;
                }

                $userLabel = $this->buildAggregateColumnName($columnData);
                $safeAlias = $this->sanitizeAlias($userLabel);
                $compiled = $this->aggregateSourceAllowed($columnData)
                    ? $this->buildAggregateSubquery($columnData)
                    : CompiledExpression::null();
                $query->selectRaw("({$compiled->sql}) as {$safeAlias}", $compiled->bindings);
            }
        }
    }

    private function aggregateSourceAllowed(ColumnData $columnData): bool
    {
        $model = $this->reportModel();
        $relationship = (string) $columnData->relationship;

        if ($relationship === '') {
            return true;
        }

        if (! $model instanceof Model || ! ModelService::isRelationshipAllowed($model, $relationship)) {
            return false;
        }

        $relatedModel = ModelService::getClassFromRelationship($model, $relationship);

        if ($relatedModel === null || ModelService::isModelExcluded($relatedModel)) {
            return false;
        }

        $field = trim($columnData->field);

        return $field === '' || $field === '*' || ModelService::isFieldAllowed($relatedModel, $field);
    }

    /**
     * Ensure non-constant operands that fall back to direct base-table column
     * references are allowed on the report model.
     *
     * @param  array<string, string>  $availableColumns
     */
    private function assertExpressionOperandsAllowed(CalculatedFieldExpression $expression, array $availableColumns): void
    {
        $model = $this->reportModel();

        if (! $model instanceof Model) {
            return;
        }

        if (! $expression->isLeftOperandConstant() && ! array_key_exists($expression->leftOperand, $availableColumns)) {
            if (! ModelService::isFieldAllowed($model, $expression->leftOperand)) {
                throw new InvalidArgumentException("Left operand '{$expression->leftOperand}' is not an allowed column.");
            }
        }

        if (! $expression->isRightOperandConstant() && ! array_key_exists($expression->rightOperand, $availableColumns)) {
            if (! ModelService::isFieldAllowed($model, $expression->rightOperand)) {
                throw new InvalidArgumentException("Right operand '{$expression->rightOperand}' is not an allowed column.");
            }
        }
    }

    /**
     * Sanitize an alias to ensure it only contains safe characters for SQL identifiers
     */
    private function sanitizeAlias(string $alias): string
    {
        // Limit to database identifier max length (MySQL=64, PostgreSQL=63)
        $alias = substr($alias, 0, 64);

        // Remove any characters that aren't alphanumeric or underscore
        $sanitized = preg_replace('/[^a-zA-Z0-9_]/', '_', $alias);

        // Ensure the alias doesn't start with a number (invalid in SQL)
        if (preg_match('/^\d/', (string) $sanitized)) {
            return '_' . $sanitized;
        }

        return $sanitized;
    }
}

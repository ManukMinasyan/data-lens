<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Table;

use Exception;
use Filament\Support\Contracts\HasLabel as LabelInterface;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn as BaseTextColumn;
use Illuminate\Contracts\Database\Eloquent\Castable;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Padmission\DataLens\Data\ColumnAliasData;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Services\ColumnFormattingService;
use Padmission\DataLens\Services\EnumService;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\CompiledExpression;
use Padmission\DataLens\Support\CustomFieldExpressionCompiler;
use Padmission\DataLens\Support\MorphTargetResolver;
use Padmission\DataLens\Support\RelationshipPathSegment;
use Padmission\DataLens\Support\Utils;
use Relaticle\CustomFields\Models\Contracts\HasCustomFields;
use Relaticle\CustomFields\Services\ValueResolver\LookupMultiValueResolver;
use Relaticle\CustomFields\Services\ValueResolver\LookupSingleValueResolver;
use Stringable;
use Throwable;
use Traversable;
use UnitEnum;

class TableColumnConfigurator
{
    public function __construct(
        private readonly ColumnFormattingService $columnFormattingService
    ) {}

    public function configure(Model $dataModel, Column $column, ColumnData $columnData, bool $isSearchable = false): Column
    {
        $fieldName = $this->getFieldName($columnData);

        $column
            ->name($fieldName)
            ->label($columnData->label);

        // Search by the attribute, not the column name: a report that shows
        // the same field twice renames each copy to `{name}__{n}`, and
        // Filament would otherwise search that non-existent column.
        $column->searchable($isSearchable ? [$column->getFullAttributeName($dataModel)] : false);

        $this->applyAliasConfiguration($column, $columnData);

        // MorphTo branch columns ('@' sigil in the relationship path) need
        // custom state extraction because Filament's default data_get walker
        // only splits on '.' — it can't navigate the encoded morph segment.
        if ($this->hasMorphBranch($columnData)) {
            $this->configureMorphBranchState($column, $columnData);
        }

        if ($this->isEncryptedField($dataModel, $columnData)) {
            $this->wrapColumnStateForEncryptionErrors($column, $columnData);
        } elseif (Utils::integrationCustomFieldsEnabled() && ModelService::isCustomField($columnData->field)) {
            $this->configureCustomField($dataModel, $column, $columnData);
        } else {
            $this->configureStandardFieldSorting($dataModel, $column, $columnData);
        }

        $this->makeNonScalarStateRenderable($dataModel, $column, $columnData);

        if ($columnData->format !== null && $columnData->format !== []) {
            $this->columnFormattingService->applyFormatSettings($column, $columnData->format, $columnData->type);
        }

        if ($this->fieldCastsToEnum($dataModel, $columnData)) {
            $column->formatStateUsing(
                fn (mixed $state): mixed => $state instanceof UnitEnum
                    ? EnumService::getEnumLabel($state)
                    : $state
            );
        }

        return $column;
    }

    /**
     * A report field can be cast to a nested array — a repeater-style value such as
     * `phones`, held as `[['number' => …, 'type' => …], …]`. Filament renders each
     * state item with `e()`, and since v5.7 `formatState()` returns the item
     * untouched whenever no state formatting is configured, skipping the
     * `is_array()` normalisation it applies on every other path. The array item then
     * reaches `htmlspecialchars()` and 500s the whole report.
     *
     * Registering before the format settings and enum label formatters lets either
     * of them take over: both mark the column as formatted, which puts Filament's
     * own array handling back in play. Date columns are left alone because
     * SafeDateFormatter has already installed a formatter that is defensive about
     * non-scalar state.
     */
    private function makeNonScalarStateRenderable(Model $dataModel, Column $column, ColumnData $columnData): void
    {
        if (! $column instanceof BaseTextColumn) {
            return;
        }

        if (in_array($columnData->type, [ColumnType::DATE, ColumnType::DATE_TIME], true)) {
            return;
        }

        if (! $this->fieldCastMayProduceArray($dataModel, $columnData)) {
            return;
        }

        $column->formatStateUsing(fn (mixed $state): mixed => $this->toRenderableState($state));
    }

    public function renderNonScalarItems(Column $column): Column
    {
        if (! $column instanceof BaseTextColumn) {
            return $column;
        }

        // Filament below 5.7 has no hasStateFormatting() and normalises array state itself.
        if (! method_exists($column, 'hasStateFormatting') || $column->hasStateFormatting()) { // @phpstan-ignore function.alreadyNarrowedType
            return $column;
        }

        return $column->formatStateUsing(fn (mixed $state): mixed => $this->toRenderableState($state));
    }

    private function fieldCastMayProduceArray(Model $dataModel, ColumnData $columnData): bool
    {
        try {
            $targetModel = $dataModel;

            if (! in_array($columnData->relationship, [null, '', '0'], true)) {
                $targetModel = $this->resolveRelatedModel($dataModel, $columnData->relationship);
            }

            $cast = $targetModel->getCasts()[$columnData->field] ?? null;

            if (! is_string($cast)) {
                return false;
            }

            // Laravel resolves a cast by the segment before the first ':' argument
            // separator, so AsCollection::using(Foo::class) has to be stripped the same
            // way before the name or the class is recognisable.
            $castName = strtolower(Str::of($cast)->after('encrypted:')->before(':')->toString());

            if (in_array($castName, ['array', 'json', 'collection', 'object'], true)) {
                return true;
            }

            $castClass = Str::before($cast, ':');

            if (! class_exists($castClass)) {
                return false;
            }

            // A custom cast can return anything, including a nested array. The framework's
            // own array-producing casts (AsArrayObject, AsCollection, AsEnumCollection and
            // their encrypted variants) are Castable rather than CastsAttributes, so both
            // interfaces have to be recognised. Enum casts implement neither.
            return is_subclass_of($castClass, CastsAttributes::class)
                || is_subclass_of($castClass, Castable::class);
        } catch (Throwable) {
            return false;
        }
    }

    public function toRenderableState(mixed $state): mixed
    {
        if ($state instanceof LabelInterface) {
            return $state->getLabel();
        }

        if ($state === null || is_scalar($state) || $state instanceof Stringable || $state instanceof Htmlable) {
            return $state;
        }

        $state = match (true) {
            is_array($state) => $state,
            $state instanceof Arrayable => $state->toArray(),
            $state instanceof Traversable => iterator_to_array($state),
            is_object($state) => get_object_vars($state),
            default => $state,
        };

        if (! is_array($state)) {
            return $state;
        }

        $values = array_map(
            // Mirrors how the export normaliser renders booleans, so a report cell and its
            // exported column agree.
            static fn (mixed $value): string => is_bool($value)
                ? ($value ? __('data-lens::data-lens.yes') : __('data-lens::data-lens.no'))
                : (string) $value,
            array_filter(
                Arr::flatten($state),
                static fn (mixed $value): bool => is_bool($value) || (is_scalar($value) && filled($value)),
            ),
        );

        return implode(' — ', $values);
    }

    public function getFieldName(ColumnData $columnData): string
    {
        $field = $columnData->field;

        // Replace '::' with '__' to avoid conflict with Filament's sort delimiter ':'
        // Filament stores sort state as "column:direction" and uses str()->before(':')
        // to extract column name, which breaks with 'custom_fields::field_name'
        if (str_contains($field, '::')) {
            $field = str_replace('::', '__', $field);
        }

        if (! in_array($columnData->relationship, [null, '', '0'], true)) {
            $name = "{$columnData->relationship}.{$field}";

            // Backslashes in the FQCN portion of a MorphTo branch encoding
            // (relation@App\Models\Foo) survive HTML escaping but get
            // stripped by Livewire's snapshot serializer, breaking column
            // lookup for sort/search/state. Replace with a safe separator
            // for the Filament-visible column name; the stored relationship
            // on ColumnData keeps the real backslashes for SQL traversal.
            return str_replace('\\', '__', $name);
        }

        return $field;
    }

    private function isEncryptedField(Model $dataModel, ColumnData $columnData): bool
    {
        try {
            $targetModel = $dataModel;

            if (! in_array($columnData->relationship, [null, '', '0'], true)) {
                $targetModel = $this->resolveRelatedModel($dataModel, $columnData->relationship);
            }

            $casts = $targetModel->getCasts();
            $cast = $casts[$columnData->field] ?? null;

            return $cast !== null && str_contains(strtolower((string) $cast), 'encrypted');

        } catch (Exception $e) {
            if (config('app.debug')) {
                Log::debug('DataLens: Could not determine if field is encrypted', [
                    'field' => $columnData->field,
                    'relationship' => $columnData->relationship,
                    'error' => $e->getMessage(),
                ]);
            }

            return false;
        }
    }

    private function wrapColumnStateForEncryptionErrors(Column $column, ColumnData $columnData): void
    {
        $column->getStateUsing(function ($record) use ($columnData) {
            try {
                $fieldPath = $this->getFieldName($columnData);

                return data_get($record, $fieldPath);
            } catch (DecryptException $e) {
                if (config('app.debug')) {
                    Log::warning('DataLens: Failed to decrypt field in report', [
                        'field' => $columnData->field,
                        'relationship' => $columnData->relationship,
                        'error' => $e->getMessage(),
                    ]);
                }

                return __('data-lens::data-lens.columns.encrypted_field_error');
            } catch (Exception $e) {
                if (config('app.debug')) {
                    Log::warning('DataLens: Error retrieving field value in report', [
                        'field' => $columnData->field,
                        'relationship' => $columnData->relationship,
                        'error' => $e->getMessage(),
                    ]);
                }

                return null;
            }
        });

        $column->sortable(false);
    }

    private function configureCustomField(Model $model, Column $column, ColumnData $columnData): void
    {
        if (! in_array($columnData->relationship, [null, '', '0'], true)) {
            $model = $this->resolveRelatedModel($model, $columnData->relationship);
        }

        $customField = ModelService::getCustomField($model, $columnData->field);
        $siblingCustomFields = $this->resolveSiblingCustomFields($model, $columnData->field);

        $column->searchable(false);
        $column->getStateUsing(function ($record) use ($customField, $siblingCustomFields, $columnData) {
            if ($customField === null || ! $this->areCustomFieldDependenciesAvailable()) {
                return null;
            }

            if (! in_array($columnData->relationship, [null, '', '0'], true)) {
                $record = MorphTargetResolver::traverse($record, $columnData->relationship);
                if ($record === null) {
                    return null;
                }
            }

            return $this->resolveCustomFieldValue($record, $customField, $siblingCustomFields);
        });

        $this->configureSorting($column, $customField, $columnData);

    }

    /**
     * Every custom field row sharing $columnData->field's code, keyed by id.
     * Form versioning can clone a field's code across
     * sibling rows with different ids, so a record's value may live on any
     * one of them rather than the single row getCustomField() resolves.
     *
     * @return Collection<int|string, mixed>
     */
    private function resolveSiblingCustomFields(Model $model, string $fieldName): Collection
    {
        if (! $model instanceof HasCustomFields) {
            return collect();
        }

        $customFieldIds = ModelService::getCustomFieldIds($model, $fieldName);

        if ($customFieldIds === []) {
            return collect();
        }

        return $model->customFields()
            ->whereIn('id', $customFieldIds)
            ->get()
            ->keyBy(fn ($field): int | string => $field->getKey());
    }

    private function configureSorting(Column $column, $customField, ColumnData $columnData): void
    {
        if ($customField === null) {
            $column->sortable(false);

            return;
        }

        if ($customField->isMultiChoiceField()) {
            $column->sortable(false);

            return;
        }

        if ($customField->settings?->encrypted) {
            $column->sortable(false);

            return;
        }

        $column->sortable(query: fn (Builder $query, string $direction): Builder => $this->buildSortQuery($query, $direction, $columnData));
    }

    private function buildSortQuery(Builder $query, string $direction, ColumnData $columnData): Builder
    {
        $compiled = CustomFieldExpressionCompiler::compile(
            $query->getModel(),
            $columnData->field,
            $columnData->relationship,
        );

        if (! $compiled instanceof CompiledExpression) {
            return $query;
        }

        return $this->applyNullsLastSorting($query, $compiled, $direction);
    }

    private function applyNullsLastSorting(Builder $query, CompiledExpression $compiled, string $direction): Builder
    {
        $query->orderByRaw("{$compiled->sql} IS NULL", $compiled->bindings);

        return $query->orderByRaw("{$compiled->sql} {$this->sortDirection($direction)}", $compiled->bindings);
    }

    private function sortDirection(string $direction): string
    {
        return strtolower($direction) === 'desc' ? 'desc' : 'asc';
    }

    public function fieldCastsToEnum(Model $dataModel, ColumnData $columnData): bool
    {
        try {
            $targetModel = $dataModel;

            if (! in_array($columnData->relationship, [null, '', '0'], true)) {
                $targetModel = $this->resolveRelatedModel($dataModel, $columnData->relationship);
            }

            return EnumService::castsToEnum($targetModel, $columnData->field);
        } catch (Throwable) {
            return false;
        }
    }

    private function hasMorphBranch(ColumnData $columnData): bool
    {
        $relationship = $columnData->relationship;

        return is_string($relationship)
            && str_contains($relationship, RelationshipPathSegment::SIGIL);
    }

    private function configureMorphBranchState(Column $column, ColumnData $columnData): void
    {
        $column->getStateUsing(function ($record) use ($columnData): mixed {
            $value = MorphTargetResolver::traverse($record, (string) $columnData->relationship);

            if ($value === null) {
                return null;
            }

            $field = $columnData->field;

            if ($value instanceof Model) {
                return $value->getAttribute($field);
            }

            return data_get($value, $field);
        });
    }

    private function resolveRelatedModel(Model $baseModel, string $relationshipPath): Model
    {
        $current = $baseModel;

        foreach (RelationshipPathSegment::decodedPath($relationshipPath) as [$relationName, $morphTarget]) {
            $relation = ModelService::resolveRelation($current, $relationName);

            if (! $relation instanceof Relation) {
                return $current;
            }

            if ($relation instanceof MorphTo && $morphTarget !== null) {
                if (! MorphTargetResolver::isAllowedTarget($current::class, $relationName, $morphTarget)) {
                    return $current;
                }

                $current = app($morphTarget);

                continue;
            }

            $current = $relation->getRelated();
        }

        return $current;
    }

    private function areCustomFieldDependenciesAvailable(): bool
    {
        return Utils::integrationCustomFieldsEnabled()
            && class_exists(LookupSingleValueResolver::class)
            && class_exists(LookupMultiValueResolver::class);
    }

    /**
     * @param  Collection<int|string, mixed>  $siblingCustomFields
     */
    private function resolveCustomFieldValue(Model & HasCustomFields $record, $customField, Collection $siblingCustomFields): mixed
    {
        $recordCustomField = $this->matchCustomFieldForRecord($record, $customField, $siblingCustomFields);

        if ($recordCustomField->isMultiChoiceField()) {
            return app(LookupMultiValueResolver::class)
                ->resolve($record, $recordCustomField);
        }

        if ($recordCustomField->isChoiceField()) {
            return app(LookupSingleValueResolver::class)
                ->resolve($record, $recordCustomField);
        }

        return $record?->getCustomFieldValue($recordCustomField);
    }

    /**
     * The sibling row this record actually stores a value against, falling
     * back to $customField when none of the siblings have one (record has no
     * value at all, or the siblings couldn't be resolved).
     *
     * @param  Collection<int|string, mixed>  $siblingCustomFields
     */
    private function matchCustomFieldForRecord(Model & HasCustomFields $record, $customField, Collection $siblingCustomFields): mixed
    {
        if ($siblingCustomFields->count() <= 1) {
            return $customField;
        }

        // getRelationValue() rather than the magic ->customFieldValues property:
        // both read the same already-loaded-or-lazy-loaded relation, but the
        // former is a real Model method phpstan can type-check through the
        // Model&HasCustomFields intersection.
        //
        // sortBy(custom_field_id) before first(): a record should only ever
        // have a value on one sibling row, but if it somehow has more than
        // one, lowest custom_field_id wins — matching
        // CustomFieldExpressionCompiler's orderBy so this column's rendered
        // value can't disagree with its own sort/filter for the same record.
        $matchedValue = $record->getRelationValue('customFieldValues')
            ->filter(fn ($value): bool => $siblingCustomFields->has($value->custom_field_id))
            ->sortBy('custom_field_id')
            ->first();

        if ($matchedValue === null) {
            return $customField;
        }

        return $siblingCustomFields->get($matchedValue->custom_field_id, $customField);
    }

    /**
     * Build a sort subquery for a MorphTo branch column.
     * Selects the target field where the row's morph id/type matches the
     * declared branch, ordering by that value.
     */
    private function buildMorphBranchSortQuery(
        Builder $query,
        string $direction,
        Model $dataModel,
        string $relationName,
        string $morphTarget,
        string $field,
    ): Builder {
        try {
            if (! MorphTargetResolver::isAllowedTarget($dataModel::class, $relationName, $morphTarget)) {
                return $query;
            }

            $relation = ModelService::resolveRelation($dataModel, $relationName);

            if (! $relation instanceof MorphTo) {
                return $query;
            }

            $targetInstance = app($morphTarget);
            $targetTable = $targetInstance->getTable();
            $targetKey = $targetInstance->getKeyName();
            $morphIdColumn = $relation->getForeignKeyName();
            $morphTypeColumn = $relation->getMorphType();
            $parentTable = $query->getModel()->getTable();

            // Bind the type literal Eloquent actually stores (morph map
            // alias when defined, otherwise FQCN).
            $morphMap = Relation::morphMap();
            $alias = array_flip($morphMap)[$morphTarget] ?? null;
            $morphTypeValue = $alias ?? $morphTarget;

            $sortSubQuery = $targetInstance->newQuery()
                ->select("{$targetTable}.{$field}")
                ->whereColumn("{$parentTable}.{$morphIdColumn}", "{$targetTable}.{$targetKey}")
                ->where("{$parentTable}.{$morphTypeColumn}", $morphTypeValue)
                ->limit(1);

            return $query->orderBy($sortSubQuery, $direction);
        } catch (Exception $e) {
            Log::error('DataLens: Error in morph branch sort query', [
                'model' => $dataModel::class,
                'relation' => $relationName,
                'morphTarget' => $morphTarget,
                'field' => $field,
                'error' => $e->getMessage(),
            ]);

            return $query;
        }
    }

    private function configureStandardFieldSorting(Model $dataModel, Column $column, ColumnData $columnData): void
    {
        if (in_array($columnData->relationship, [null, '', '0'], true)) {
            // Pinned for the same reason as search: duplicate copies are renamed.
            $column->sortable([$column->getFullAttributeName($dataModel)]);

            return;
        }

        $column->sortable(query: fn (Builder $query, string $direction): Builder => $this->buildStandardFieldSortQuery($query, $direction, $dataModel, $columnData));
    }

    private function buildStandardFieldSortQuery(Builder $query, string $direction, Model $dataModel, ColumnData $columnData): Builder
    {
        try {
            $relationshipParts = explode('.', (string) $columnData->relationship);

            if (config('app.debug')) {
                Log::debug('DataLens: Sorting by relationship', [
                    'model' => $dataModel::class,
                    'relationship' => $columnData->relationship,
                    'field' => $columnData->field,
                    'direction' => $direction,
                ]);
            }

            if (count($relationshipParts) === 1) {
                [$relationName, $morphTarget] = RelationshipPathSegment::decodeSegment($relationshipParts[0]);

                if ($morphTarget !== null && is_subclass_of($morphTarget, Model::class)) {
                    return $this->buildMorphBranchSortQuery($query, $direction, $dataModel, $relationName, $morphTarget, $columnData->field);
                }

                return $this->buildSingleLevelStandardSort($query, $direction, $dataModel, $relationName, $columnData->field);
            }

            if (config('app.debug')) {
                Log::debug('DataLens: Multi-level relationship sorting not yet implemented', [
                    'relationship' => $columnData->relationship,
                ]);
            }

            return $query;
        } catch (Exception $e) {
            Log::error('DataLens: Error in standard field sort query', [
                'model' => $dataModel::class,
                'relationship' => $columnData->relationship,
                'field' => $columnData->field,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return $query;
        }
    }

    private function buildSingleLevelStandardSort(Builder $query, string $direction, Model $dataModel, string $relationName, string $field): Builder
    {
        try {
            $relation = $this->validateAndGetRelation($dataModel, $relationName);
            if (! $relation instanceof Relation) {
                return $query;
            }

            $isOneOfMany = method_exists($relation, 'isOneOfMany') ? $relation->isOneOfMany() : false;

            if ($relation instanceof HasOne && $isOneOfMany) {
                if (config('app.debug')) {
                    Log::debug('DataLens: Detected HasOne-ofMany, calling buildHasOneOfManySortQuery');
                }

                return $this->buildHasOneOfManySortQuery($query, $direction, $relation, $field, $relationName);
            }

            if ($relation instanceof BelongsTo) {
                return $this->buildBelongsToSortQuery($query, $direction, $relation, $field);
            }

            if ($relation instanceof HasOne) {
                return $this->buildStandardHasOneSortQuery($query, $direction, $relation, $field);
            }

            if ($relation instanceof MorphMany || $relation instanceof MorphOne) {
                return $this->buildMorphRelationSortQuery($query, $direction, $relation, $field);
            }

            return $this->buildGenericRelationshipSortQuery($query, $relation, $field);

        } catch (Exception $e) {
            Log::error('DataLens: Error in single-level standard sort', [
                'model' => $dataModel::class,
                'relationship' => $relationName,
                'field' => $field,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return $query;
        }
    }

    private function buildHasOneOfManySortQuery(Builder $query, string $direction, HasOne $relation, string $field, string $relationName): Builder
    {
        try {
            $oneOfManySubQuery = $relation->getOneOfManySubQuery();

            if (! $oneOfManySubQuery) {
                if (config('app.debug')) {
                    Log::debug('DataLens: No oneOfManySubQuery found, falling back to standard HasOne sorting');
                }

                return $this->buildStandardHasOneSortQuery($query, $direction, $relation, $field);
            }

            $relatedModel = $relation->getRelated();
            $relatedTable = $relatedModel->getTable();
            $foreignKey = $relation->getForeignKeyName();
            $localKey = $relation->getLocalKeyName();
            $parentTable = $query->getModel()->getTable();

            $aggregateSubQuery = $this->buildOfManyAggregateSubQuery($relatedModel, $relatedTable, $foreignKey, $oneOfManySubQuery);

            $subQueryAlias = 'ofMany_' . $relationName;
            $sortSubQuery = $relatedModel->newQuery()
                ->select($field)
                ->from($relatedTable)
                ->joinSub($aggregateSubQuery, $subQueryAlias, function ($join) use ($relatedTable, $foreignKey, $subQueryAlias): void {
                    $join->on("{$subQueryAlias}.id_aggregate", '=', "{$relatedTable}.id")
                        ->on("{$subQueryAlias}.{$foreignKey}", '=', "{$relatedTable}.{$foreignKey}");
                })
                ->whereColumn("{$relatedTable}.{$foreignKey}", "{$parentTable}.{$localKey}");

            $query->orderBy($sortSubQuery, $direction);

            if (config('app.debug')) {
                Log::debug('DataLens: Applied HasOne-ofMany sorting using Laravel\'s ofMany subquery', [
                    'relationName' => $relationName,
                    'field' => $field,
                    'direction' => $direction,
                    'sql' => $sortSubQuery->toSql(),
                    'bindings' => $sortSubQuery->getBindings(),
                    'ofManySubQuerySql' => $oneOfManySubQuery->toSql(),
                    'ofManySubQueryBindings' => $oneOfManySubQuery->getBindings(),
                    'note' => 'Uses Laravel\'s internal ofMany subquery constraints',
                ]);
            }

            return $query;

        } catch (Exception $e) {
            Log::error('DataLens: Error in HasOne-ofMany sort query', [
                'relationName' => $relationName,
                'field' => $field,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return $this->buildStandardHasOneSortQuery($query, $direction, $relation, $field);
        }
    }

    private function validateAndGetRelation(Model $dataModel, string $relationName): ?Relation
    {
        $relation = ModelService::resolveRelation($dataModel, $relationName);

        if (! $relation instanceof Relation) {
            if (config('app.debug')) {
                Log::debug('DataLens: Relationship method not found or is not a relationship', [
                    'model' => $dataModel::class,
                    'relationship' => $relationName,
                ]);
            }

            return null;
        }

        if (config('app.debug')) {
            $relationshipType = $relation::class;
            $isOneOfMany = method_exists($relation, 'isOneOfMany') ? $relation->isOneOfMany() : false;

            Log::debug('DataLens: Detected relationship type', [
                'relationship' => $relationName,
                'type' => $relationshipType,
                'isOneOfMany' => $isOneOfMany,
                'relationName' => method_exists($relation, 'getRelationName') ? $relation->getRelationName() : 'none',
            ]);
        }

        return $relation;
    }

    private function buildOfManyAggregateSubQuery(Model $relatedModel, string $relatedTable, string $foreignKey, Builder $oneOfManySubQuery): Builder
    {
        $aggregateSubQuery = $relatedModel->newQuery()
            ->select([$foreignKey])
            ->from($relatedTable)
            ->groupBy($foreignKey);

        $this->applyOfManyConstraintsToSubQuery($aggregateSubQuery, $oneOfManySubQuery);
        $this->addOfManyAggregateSelection($aggregateSubQuery, $oneOfManySubQuery);

        if (config('app.debug')) {
            Log::debug('DataLens: Debug ofMany subquery details', [
                'oneOfManySubQuerySql' => $oneOfManySubQuery->toSql(),
                'oneOfManySubQueryBindings' => $oneOfManySubQuery->getBindings(),
                'oneOfManySubQueryWheres' => $oneOfManySubQuery->getQuery()->wheres,
                'oneOfManySubQueryColumns' => $oneOfManySubQuery->getQuery()->columns,
                'aggregateSubQuerySql' => $aggregateSubQuery->toSql(),
                'aggregateSubQueryBindings' => $aggregateSubQuery->getBindings(),
            ]);
        }

        return $aggregateSubQuery;
    }

    private function applyOfManyConstraintsToSubQuery(Builder $aggregateSubQuery, Builder $oneOfManySubQuery): void
    {
        $wheres = $oneOfManySubQuery->getQuery()->wheres ?? [];

        $aggregateSubQuery->where(function (Builder $query) use ($wheres): void {
            foreach ($wheres as $where) {
                if ($this->shouldSkipOfManyConstraint($where)) {
                    continue;
                }

                $this->applyWhereConstraint($query, $where);
            }
        });
    }

    private function shouldSkipOfManyConstraint(array $where): bool
    {
        $column = $where['column'] ?? '';

        if (! is_string($column)) {
            return false;
        }

        // Never drop tenant isolation constraints when copying ofMany wheres.
        if ($this->isTenantColumn($column)) {
            return false;
        }

        if (($where['type'] === 'Null' || $where['type'] === 'NotNull') && $this->isForeignKeyColumn($column)) {
            return true;
        }

        if ($where['type'] === 'Basic' && isset($where['column'])) {
            if (str_contains($column, '.') && str_ends_with($column, '_id')) {
                return true;
            }
        }

        return false;
    }

    private function isTenantColumn(string $column): bool
    {
        $tenantColumn = Utils::getTenantKeyName();

        return $column === $tenantColumn || str_ends_with($column, '.' . $tenantColumn);
    }

    private function isForeignKeyColumn(string $column): bool
    {
        return str_ends_with($column, '_id') || str_contains($column, '_id');
    }

    private function applyWhereConstraint(Builder $query, array $where): void
    {
        $boolean = $where['boolean'] ?? 'and';

        switch ($where['type']) {
            case 'Basic':
                if (isset($where['column'], $where['operator'], $where['value'])) {
                    $query->where($where['column'], $where['operator'], $where['value'], $boolean);
                }

                break;
            case 'In':
                if (isset($where['column'], $where['values'])) {
                    $query->whereIn($where['column'], $where['values'], $boolean);
                }

                break;
            case 'NotIn':
                if (isset($where['column'], $where['values'])) {
                    $query->whereNotIn($where['column'], $where['values'], $boolean);
                }

                break;
            case 'Null':
            case 'NotNull':
                if (is_string($where['column'] ?? null)) {
                    $query->whereNull($where['column'], $boolean, $where['type'] === 'NotNull');
                }

                break;
        }
    }

    private function addOfManyAggregateSelection(Builder $aggregateSubQuery, Builder $oneOfManySubQuery): void
    {
        $columns = $oneOfManySubQuery->getQuery()->columns ?? [];

        foreach ($columns as $column) {
            if (is_string($column) && str_contains($column, '_aggregate')) {
                // Use addSelect with column name instead of selectRaw
                $aggregateSubQuery->addSelect($column);
            }
        }

        if (empty($columns) || ! collect($columns)->contains(fn ($column): bool => is_string($column) && str_contains($column, '_aggregate'))) {
            // This is a static expression, safe to use selectRaw
            $aggregateSubQuery->selectRaw('MAX(id) as id_aggregate');
        }
    }

    private function buildBelongsToSortQuery(Builder $query, string $direction, BelongsTo $relation, string $field): Builder
    {
        try {
            $relatedModel = $relation->getRelated();
            $relatedTable = $relatedModel->getTable();
            $foreignKey = $relation->getForeignKeyName();
            $ownerKey = $relation->getOwnerKeyName();

            $subquery = $relatedModel->newQuery()
                ->select("{$relatedTable}.{$field}")
                ->whereColumn("{$relatedTable}.{$ownerKey}", "{$query->getModel()->getTable()}.{$foreignKey}")
                ->limit(1);

            return $query->orderBy($subquery, $direction);

        } catch (Exception $e) {
            Log::error('DataLens: Error in BelongsTo sort query', [
                'field' => $field,
                'error' => $e->getMessage(),
            ]);

            return $query;
        }
    }

    private function buildStandardHasOneSortQuery(Builder $query, string $direction, HasOne $relation, string $field): Builder
    {
        try {
            $relatedModel = $relation->getRelated();
            $relatedTable = $relatedModel->getTable();
            $foreignKey = $relation->getForeignKeyName();
            $localKey = $relation->getLocalKeyName();
            $parentTable = $query->getModel()->getTable();

            $sortSubQuery = $relatedModel->newQuery()
                ->select("{$relatedTable}.{$field}")
                ->whereColumn("{$relatedTable}.{$foreignKey}", "{$parentTable}.{$localKey}")
                ->limit(1);

            return $query->orderBy($sortSubQuery, $direction);

        } catch (Exception $e) {
            Log::error('DataLens: Error in standard HasOne sort query', [
                'field' => $field,
                'error' => $e->getMessage(),
            ]);

            return $query;
        }
    }

    private function buildGenericRelationshipSortQuery(Builder $query, Relation $relation, string $field): Builder
    {
        try {
            if (config('app.debug')) {
                Log::debug('DataLens: Using generic relationship sorting', [
                    'relationshipType' => $relation::class,
                    'field' => $field,
                ]);
            }

            return $query;

        } catch (Exception $e) {
            Log::error('DataLens: Error in generic relationship sort query', [
                'relationshipType' => $relation::class,
                'field' => $field,
                'error' => $e->getMessage(),
            ]);

            return $query;
        }
    }

    private function buildMorphRelationSortQuery(
        Builder $query,
        string $direction,
        MorphMany | MorphOne $relation,
        string $field
    ): Builder {
        try {
            $relatedModel = $relation->getRelated();
            $relatedTable = $relatedModel->getTable();
            $morphIdColumn = $relation->getForeignKeyName();
            $morphTypeColumn = $relation->getMorphType();
            $morphClass = $relation->getMorphClass();
            $localKey = $relation->getLocalKeyName();
            $parentTable = $query->getModel()->getTable();

            $sortSubQuery = $relatedModel->newQuery()
                ->select("{$relatedTable}.{$field}")
                ->whereColumn("{$relatedTable}.{$morphIdColumn}", "{$parentTable}.{$localKey}")
                ->where("{$relatedTable}.{$morphTypeColumn}", $morphClass)
                ->limit(1);

            return $query->orderBy($sortSubQuery, $direction);

        } catch (Exception $e) {
            Log::error('DataLens: Error in MorphMany/MorphOne sort query', [
                'field' => $field,
                'error' => $e->getMessage(),
            ]);

            return $query;
        }
    }

    private function applyAliasConfiguration(Column $column, ColumnData $columnData): void
    {
        if (! $columnData->alias instanceof ColumnAliasData) {
            return;
        }

        if (! in_array($columnData->alias->alias, [null, '', '0'], true)) {
            $column->extraAttributes([
                'data-lens-alias' => $columnData->alias->alias,
                'data-lens-use-alias-for-exports' => $columnData->alias->use_for_exports ? 'true' : 'false',
                'data-lens-use-alias-for-schedules' => $columnData->alias->use_for_schedules ? 'true' : 'false',
            ], merge: true);
        }
    }
}

<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Exceptions\UnsupportedRelationException;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\SafeIdentifierEscaper;
use Throwable;

/**
 * Compiles a column on a to-one related model into a correlated subquery.
 *
 * Qualifying the column with the relation name — `user.name` — emits SQL for a
 * table that is not in the query, so a relationship source has to correlate
 * instead. Only the first hop references the outer row; every later hop is an
 * ordinary join inside the subquery, which is the most portable shape.
 *
 * To-many relations are refused rather than resolved with an arbitrary
 * `limit 1`: "the first of many" is a value nobody asked for, and picking one
 * silently is how a report ends up quietly wrong. Aggregating over a to-many
 * relation is a separate source type.
 *
 * One-of-many and HasOneThrough hops go through Laravel's
 * getRelationExistenceQuery() + mergeConstraintsFrom() so ofMany aggregate
 * joins and relation-query wheres travel with the operand. Alone, that query
 * reads the field itself. Inside a longer path it reads only the key of the
 * row the relation resolves, and the related table joins the path on that key,
 * so the "which row" rule stays Laravel's at every depth. Plain to-one hops
 * (including nested / morph-branch / self-referential) use an aliased join
 * path and merge the related model's global scopes plus the relation query's
 * own wheres and ordering onto that alias.
 *
 * The aliased path rebuilds a relation by hand, so it can only honour query
 * state it knows how to requalify. Anything else it would silently drop —
 * a relation-defined join, a group or having — makes the operand degrade to
 * NULL instead. Answering with a row the relation excludes is the failure this
 * whole class exists to avoid.
 */
class RelationColumnExpressionCompiler
{
    private const string ALIAS_PREFIX = 'dl_fb_';

    private const string BASE_ALIAS = 'dl_fb_base';

    public static function compile(Model $baseModel, string $relationship, string $field): ?CompiledExpression
    {
        if ($relationship === '' || $field === '') {
            return null;
        }

        return self::attempt($baseModel, $relationship, $field);
    }

    /**
     * The key of the related row the path resolves. Internal to query building, so the
     * field exclusions that guard a displayed column do not apply to it.
     */
    public static function compileKey(Model $baseModel, string $relationship): ?CompiledExpression
    {
        return $relationship === '' ? null : self::attempt($baseModel, $relationship, null);
    }

    private static function attempt(Model $baseModel, string $relationship, ?string $field): ?CompiledExpression
    {
        try {
            return self::build($baseModel, $relationship, $field);
        } catch (Throwable $e) {
            Log::warning('DataLens: could not compile relationship column expression', [
                'relationship' => $relationship,
                'field' => $field,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private static function build(Model $baseModel, string $relationship, ?string $field): ?CompiledExpression
    {
        if (! ModelService::isRelationshipAllowed($baseModel, $relationship)) {
            return null;
        }

        $segments = RelationshipPathSegment::decodedPath($relationship);

        if ($segments === []) {
            return null;
        }

        // Single-hop ofMany / HasOneThrough: Laravel's existence query carries
        // aggregate joins we cannot reconstruct by hand.
        if (count($segments) === 1) {
            [$segment, $morphTarget] = $segments[0];

            if ($morphTarget === null) {
                $resolvedBase = self::onReportingConnection($baseModel);
                $relation = ModelService::resolveRelation($resolvedBase, $segment);

                // A one-of-many over its own table joins its aggregate to the outer row instead of
                // the related one, so it takes the aliased path below.
                if ($relation instanceof Relation
                    && self::usesExistenceQuery($relation)
                    && (! self::isOneOfMany($relation) || ! self::readsTable($relation, $baseModel->getTable()))) {
                    $field = self::readableField($relation->getRelated(), $field);

                    return $field === null ? null : self::compileViaExistenceQuery($resolvedBase, $relation, $field);
                }
            }
        }

        return self::compileViaAliasedJoins($baseModel, $segments, $field);
    }

    /**
     * @param  array<int, array{0: string, 1: ?string}>  $segments
     */
    private static function compileViaAliasedJoins(Model $baseModel, array $segments, ?string $field): ?CompiledExpression
    {
        $currentModel = $baseModel;
        $subQuery = null;
        $alias = '';

        foreach ($segments as $index => [$segment, $morphTarget]) {
            $relation = ModelService::resolveRelation($currentModel, $segment);

            if (! $relation instanceof Relation) {
                return null;
            }

            $usesExistenceQuery = self::usesExistenceQuery($relation);

            if (! $usesExistenceQuery && ! self::hasOnlyExpressibleQueryState($relation->getQuery()->getQuery(), $segment, 'relation')) {
                return null;
            }

            $relatedModel = self::relatedModelFor($currentModel, $segment, $relation, $morphTarget);

            if (! $relatedModel instanceof Model) {
                return null;
            }

            $relatedModel = clone $relatedModel;
            $resolvedConnection = DataLens::resolveConnectionFor($relatedModel);
            if ($resolvedConnection !== null) {
                $relatedModel->setConnection($resolvedConnection);
            }

            $previousAlias = $alias;
            $alias = self::ALIAS_PREFIX . $index;
            $aliased = $relatedModel->getTable() . ' as ' . $alias;

            if ($usesExistenceQuery) {
                $subQuery = self::joinResolvedRow($subQuery, $currentModel, $relation, $segment, $previousAlias, $relatedModel, $alias);

                if (! $subQuery instanceof Builder) {
                    return null;
                }

                // The existence query already applied the related model's scopes and the
                // relation's own constraints when it picked the row.
                $currentModel = $relatedModel;

                continue;
            }

            if ($index === 0) {
                $subQuery = $relatedModel->getConnection()->table($aliased);
                self::correlateToOuterRow($subQuery, $relation, $baseModel->getTable(), $alias, $morphTarget);
            } else {
                self::joinHop($subQuery, $relation, $previousAlias, $aliased, $alias, $morphTarget);
            }

            // Global scopes first: they define which rows of the related model
            // exist at all, and a raw connection builder applies none of them
            // (soft deletes included — hence no separate trashed check).
            if (! self::applyModelScopes($subQuery, $relatedModel, $alias)) {
                return null;
            }

            self::applyRelationConstraints($subQuery, $relation, $alias);

            $currentModel = $relatedModel;
        }

        $field = self::readableField($currentModel, $field);

        if (! $subQuery instanceof Builder || $field === null) {
            return null;
        }

        $subQuery
            ->selectRaw(SafeIdentifierEscaper::buildColumnReference($field, $alias))
            ->limit(1);

        return new CompiledExpression('(' . $subQuery->toSql() . ')', $subQuery->getBindings());
    }

    /**
     * Join the related table on the key of the one row the relation resolves for the
     * previous hop. The key comes from a correlated existence query whose parent is the
     * previous hop's alias.
     */
    private static function joinResolvedRow(
        ?Builder $subQuery,
        Model $currentModel,
        Relation $relation,
        string $segment,
        string $previousAlias,
        Model $relatedModel,
        string $alias,
    ): ?Builder {
        $parent = self::onReportingConnection($currentModel);
        $aliased = $relatedModel->getTable() . ' as ' . $alias;

        if ($subQuery instanceof Builder) {
            $parentTable = $previousAlias;
            $subQuery->crossJoin($aliased);
        } elseif (self::readsTable($relation, $currentModel->getTable())) {
            // Inside the existence query the relation's own table would hide the outer row of
            // the same name, so the outer row is read again under an alias.
            $parentTable = self::BASE_ALIAS;
            $key = $currentModel->getKeyName();
            $subQuery = $relatedModel->getConnection()
                ->table($currentModel->getTable() . ' as ' . $parentTable)
                ->whereColumn("{$parentTable}.{$key}", "{$currentModel->getTable()}.{$key}")
                ->crossJoin($aliased);
        } else {
            $parentTable = $currentModel->getTable();
            $subQuery = $relatedModel->getConnection()->table($aliased);
        }

        $parent->setTable($parentTable);

        // A model that computes its table name ignores setTable(), and would correlate to the wrong row.
        if ($parent->getTable() !== $parentTable) {
            return null;
        }

        $relation = ModelService::resolveRelation($parent, $segment);

        if (! $relation instanceof Relation) {
            return null;
        }

        $key = self::compileViaExistenceQuery($parent, $relation, $relatedModel->getKeyName());

        return $key instanceof CompiledExpression
            ? $subQuery->whereRaw(SafeIdentifierEscaper::buildColumnReference($relatedModel->getKeyName(), $alias) . ' = ' . $key->sql, $key->bindings)
            : null;
    }

    /**
     * A one-of-many relation creates its aggregate subquery when it is defined, on the
     * connection its related model inherits, so the parent has to be there first.
     */
    private static function onReportingConnection(Model $model): Model
    {
        $resolved = $model->newInstance();
        $resolved->setConnection(DataLens::resolveConnectionFor($model));

        return $resolved;
    }

    private static function readsTable(Relation $relation, string $table): bool
    {
        return $relation->getRelated()->getTable() === $table
            || ($relation instanceof HasOneThrough && $relation->getParent()->getTable() === $table);
    }

    private static function readableField(Model $model, ?string $field): ?string
    {
        if ($field === null) {
            return $model->getKeyName();
        }

        return ModelService::isFieldAllowed($model, $field) ? $field : null;
    }

    /**
     * @param  Model  $resolvedBase  already on its resolved connection; it is not resolved again
     */
    private static function compileViaExistenceQuery(Model $resolvedBase, Relation $relation, string $field): ?CompiledExpression
    {
        // The related model inherits the resolved base connection, so ask the resolver about
        // a fresh instance, as every other call site does. No answer keeps the inherited one.
        $related = clone $relation->getRelated();
        $relatedConnection = DataLens::resolveConnectionFor(new ($related::class));

        if ($relatedConnection !== null) {
            $related->setConnection($relatedConnection);
        }

        // A related model that pins its own connection keeps the aggregate there, and Laravel
        // qualifies it with that database's name, so the latest row would come from the wrong data.
        if (self::isOneOfMany($relation)
            && $relation->getRelated()->getConnection()->getDatabaseName() !== $related->getConnection()->getDatabaseName()) {
            Log::warning('DataLens: one-of-many relation is defined on a different database than the reporting connection', [
                'relation' => $relation::class,
                'related' => $related::class,
            ]);

            return null;
        }

        $selectColumn = SafeIdentifierEscaper::escapeTableName($related->getTable())
            . '.'
            . SafeIdentifierEscaper::escapeColumnName($field);

        $subQuery = $relation->getRelationExistenceQuery(
            $related->newQuery(),
            $resolvedBase->newQuery(),
            [new Expression($selectColumn)],
        )->limit(1);

        // Match QueriesRelationships::withAggregate / addHasWhere — relation
        // query wheres (non-ofMany constraints) live on $relation->getQuery().
        $subQuery->mergeConstraintsFrom($relation->getQuery());

        // mergeConstraintsFrom copies wheres only, so an ordered relation
        // (`->latest()`, `->orderByDesc(...)`) would otherwise resolve whichever
        // row the engine returns first. A one-of-many keeps its rule in the
        // aggregate join instead, so it has nothing to carry here.
        self::carryOrders($subQuery->getQuery(), $relation->getQuery()->getQuery());

        self::requalifySelfRelationSelect($subQuery, $related->getTable(), $field);

        return new CompiledExpression('(' . $subQuery->toSql() . ')', $subQuery->getBindings());
    }

    /**
     * getRelationExistenceQueryForSelfRelation aliases FROM to
     * `{table} as laravel_reserved_N` but leaves a SELECT that still names
     * `{table}.{field}`, which binds to the outer row in a correlated
     * scalar subquery. Point the SELECT at the alias instead.
     */
    private static function requalifySelfRelationSelect(
        EloquentBuilder $subQuery,
        string $table,
        string $field,
    ): void {
        $from = $subQuery->getQuery()->from;

        if (! is_string($from)) {
            return;
        }

        if (! preg_match('/^' . preg_quote($table, '/') . '\s+as\s+(\S+)$/i', $from, $matches)) {
            return;
        }

        $alias = $matches[1];
        $subQuery->getQuery()->columns = [
            new Expression(
                SafeIdentifierEscaper::escapeTableName($alias)
                . '.'
                . SafeIdentifierEscaper::escapeColumnName($field)
            ),
        ];
        $subQuery->getQuery()->orders = self::requalifyOrders(
            $subQuery->getQuery()->orders ?? [],
            $table,
            $alias,
        );
    }

    /**
     * One predicate owns the routing decision: only a relation that resolves to
     * a single row, and whose "which row" rule lives somewhere hand-built SQL
     * cannot reach, needs Laravel's existence query.
     */
    private static function usesExistenceQuery(Relation $relation): bool
    {
        if (! self::isSingleResultRelation($relation)) {
            return false;
        }

        if ($relation instanceof HasOneThrough) {
            return true;
        }

        return self::isOneOfMany($relation);
    }

    private static function isSingleResultRelation(Relation $relation): bool
    {
        if ($relation instanceof MorphTo) {
            return false;
        }

        if ($relation instanceof HasOne || $relation instanceof MorphOne || $relation instanceof BelongsTo) {
            return true;
        }

        return $relation instanceof HasOneThrough;
    }

    private static function isOneOfMany(Relation $relation): bool
    {
        return method_exists($relation, 'isOneOfMany') && $relation->isOneOfMany();
    }

    /**
     * The aliased path can requalify wheres and orders and nothing else. A
     * relation carrying state outside that set would be compiled without it,
     * which means answering with a row the relation never selects — refuse
     * instead, exactly as a to-many operand is refused.
     */
    private static function hasOnlyExpressibleQueryState(Builder $query, string $subject, string $origin): bool
    {
        foreach (['joins', 'groups', 'havings', 'unions'] as $clause) {
            if (! empty($query->{$clause})) {
                Log::warning('DataLens: relationship operand carries query state that cannot be requalified', [
                    'subject' => $subject,
                    'origin' => $origin,
                    'clause' => $clause,
                ]);

                return false;
            }
        }

        return true;
    }

    /**
     * A raw connection builder applies no global scopes, so soft deletes,
     * tenant scoping and every other scope on the related model would vanish
     * from the sub-query. Replay them from a scoped Eloquent query, requalified
     * onto the alias.
     */
    private static function applyModelScopes(Builder $subQuery, Model $relatedModel, string $alias): bool
    {
        // applyScopes(), not newQuery() alone: newQuery() only *registers* the
        // global scopes on the Eloquent builder, and they are not folded into
        // the underlying query until it is compiled.
        $scoped = $relatedModel->newQuery()->applyScopes()->getQuery();

        if (! self::hasOnlyExpressibleQueryState($scoped, $relatedModel::class, 'global scope')) {
            return false;
        }

        if ($scoped->wheres !== []) {
            $subQuery->mergeWheres(
                self::requalifyWheres($scoped->wheres, $relatedModel->getTable(), $alias),
                $scoped->getRawBindings()['where'],
            );
        }

        self::carryOrders($subQuery, $scoped, $relatedModel->getTable(), $alias);

        return true;
    }

    /**
     * Copy wheres and ordering from the relation query onto the aliased
     * subquery, rewriting `{related_table}.col` to `{alias}.col`. Obtained via
     * noConstraints so parent-key equality from addConstraints is not present.
     */
    private static function applyRelationConstraints(Builder $subQuery, Relation $relation, string $alias): void
    {
        $relationBase = $relation->getQuery()->getQuery();
        $table = $relation->getRelated()->getTable();
        $wheres = $relationBase->wheres ?? [];

        if ($wheres !== []) {
            $subQuery->mergeWheres(
                self::requalifyWheres($wheres, $table, $alias),
                $relationBase->getRawBindings()['where'] ?? [],
            );
        }

        // Without this the sub-query is a bare `limit 1`, so an ordered
        // relation resolves whichever row the engine happens to return first
        // rather than the row Eloquent resolves for the same relation.
        self::carryOrders($subQuery, $relationBase, $table, $alias);
    }

    private static function carryOrders(
        Builder $target,
        Builder $source,
        ?string $table = null,
        ?string $alias = null,
    ): void {
        $orders = $source->orders ?? [];

        if ($orders === []) {
            return;
        }

        $target->orders = array_merge(
            $target->orders ?? [],
            $table !== null && $alias !== null
                ? self::requalifyOrders($orders, $table, $alias)
                : $orders,
        );

        foreach ($source->getRawBindings()['order'] as $binding) {
            $target->addBinding($binding, 'order');
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $orders
     * @return array<int, array<string, mixed>>
     */
    private static function requalifyOrders(array $orders, string $table, string $alias): array
    {
        return array_map(
            function (array $order) use ($table, $alias): array {
                if (isset($order['column']) && is_string($order['column'])) {
                    $order['column'] = self::requalifyIdentifier($order['column'], $table, $alias);
                }

                return $order;
            },
            $orders,
        );
    }

    /**
     * Rewrite `{related_table}.col` to `{alias}.col` across a where list.
     *
     * Closure constraints are stored by Laravel as `Nested` entries holding a
     * child Builder rather than a string, and the array form of whereColumn
     * nests the same way. Rewriting only top-level strings would leave those
     * children pointing at the un-aliased table, which the aliased sub-query no
     * longer exposes — so recurse into them.
     *
     * Identifiers are not always top-level strings. `whereBetweenColumns` keeps
     * its two bounds in `values` (which the grammar wraps as identifiers, not
     * as bindings), and `whereRowValues`/`whereFullText` keep theirs in a
     * `columns` array. Those need requalifying too, while genuinely literal
     * arrays — `whereIn`, `whereBetween` — must be left alone.
     *
     * @param  array<int, array<string, mixed>>  $wheres
     * @return array<int, array<string, mixed>>
     */
    private static function requalifyWheres(array $wheres, string $table, string $alias): array
    {
        $requalified = [];

        foreach ($wheres as $where) {
            $copy = [];
            $type = $where['type'] ?? null;

            foreach ($where as $key => $value) {
                if ($key === 'values') {
                    $copy[$key] = $type === 'betweenColumns' && is_array($value)
                        ? self::requalifyIdentifiers($value, $table, $alias)
                        : $value;

                    continue;
                }

                if ($key === 'columns' && is_array($value) && in_array($type, ['RowValues', 'Fulltext'], true)) {
                    $copy[$key] = self::requalifyIdentifiers($value, $table, $alias);

                    continue;
                }

                if ($value instanceof Builder) {
                    $value->wheres = self::requalifyWheres($value->wheres ?? [], $table, $alias);
                    $copy[$key] = $value;

                    continue;
                }

                if ($value instanceof EloquentBuilder) {
                    $base = $value->getQuery();
                    $base->wheres = self::requalifyWheres($base->wheres ?? [], $table, $alias);
                    $copy[$key] = $value;

                    continue;
                }

                $copy[$key] = is_string($value)
                    ? self::requalifyIdentifier($value, $table, $alias)
                    : $value;
            }

            $requalified[] = $copy;
        }

        return $requalified;
    }

    /**
     * @param  array<int|string, mixed>  $identifiers
     * @return array<int|string, mixed>
     */
    private static function requalifyIdentifiers(array $identifiers, string $table, string $alias): array
    {
        return array_map(
            fn (mixed $identifier): mixed => is_string($identifier)
                ? self::requalifyIdentifier($identifier, $table, $alias)
                : $identifier,
            $identifiers,
        );
    }

    private static function requalifyIdentifier(string $identifier, string $table, string $alias): string
    {
        return str_starts_with($identifier, $table . '.')
            ? $alias . '.' . Str::afterLast($identifier, '.')
            : $identifier;
    }

    /**
     * The only reference to the outer query. Everything downstream joins
     * normally, so drivers never have to resolve an outer name inside a join.
     */
    private static function correlateToOuterRow(
        Builder $subQuery,
        Relation $relation,
        string $outerTable,
        string $alias,
        ?string $morphTarget,
    ): void {
        if ($relation instanceof MorphTo) {
            if ($morphTarget === null) {
                throw new UnsupportedRelationException(MorphTo::class);
            }

            $subQuery
                ->whereColumn("{$alias}." . (new $morphTarget)->getKeyName(), "{$outerTable}.{$relation->getForeignKeyName()}")
                ->where("{$outerTable}.{$relation->getMorphType()}", (new $morphTarget)->getMorphClass());

            return;
        }

        if ($relation instanceof BelongsTo) {
            $subQuery->whereColumn(
                "{$alias}.{$relation->getOwnerKeyName()}",
                "{$outerTable}.{$relation->getForeignKeyName()}",
            );

            return;
        }

        self::guardToOne($relation);

        $subQuery->whereColumn(
            "{$alias}.{$relation->getForeignKeyName()}",
            "{$outerTable}.{$relation->getLocalKeyName()}",
        );

        if ($relation instanceof MorphOne) {
            $subQuery->where("{$alias}.{$relation->getMorphType()}", $relation->getMorphClass());
        }
    }

    private static function joinHop(
        Builder $subQuery,
        Relation $relation,
        string $previousAlias,
        string $aliased,
        string $alias,
        ?string $morphTarget,
    ): void {
        if ($relation instanceof MorphTo) {
            if ($morphTarget === null) {
                throw new UnsupportedRelationException(MorphTo::class);
            }

            $subQuery->join($aliased, function (JoinClause $join) use ($alias, $previousAlias, $relation, $morphTarget): void {
                $join
                    ->on("{$alias}." . (new $morphTarget)->getKeyName(), '=', "{$previousAlias}.{$relation->getForeignKeyName()}")
                    ->where("{$previousAlias}.{$relation->getMorphType()}", (new $morphTarget)->getMorphClass());
            });

            return;
        }

        if ($relation instanceof BelongsTo) {
            $subQuery->join(
                $aliased,
                "{$alias}.{$relation->getOwnerKeyName()}",
                '=',
                "{$previousAlias}.{$relation->getForeignKeyName()}",
            );

            return;
        }

        self::guardToOne($relation);

        $subQuery->join($aliased, function (JoinClause $join) use ($alias, $previousAlias, $relation): void {
            $join->on("{$alias}.{$relation->getForeignKeyName()}", '=', "{$previousAlias}.{$relation->getLocalKeyName()}");

            if ($relation instanceof MorphOne) {
                $join->where("{$alias}.{$relation->getMorphType()}", $relation->getMorphClass());
            }
        });
    }

    private static function guardToOne(Relation $relation): void
    {
        if ($relation instanceof HasOne || $relation instanceof MorphOne) {
            return;
        }

        throw new UnsupportedRelationException($relation::class);
    }

    /**
     * A MorphTo has no single related model, so the declared branch is the only
     * thing that can answer which table to read.
     */
    private static function relatedModelFor(Model $currentModel, string $segment, Relation $relation, ?string $morphTarget): ?Model
    {
        if ($relation instanceof MorphTo) {
            if (! MorphTargetResolver::isAllowedTarget($currentModel::class, $segment, $morphTarget)) {
                return null;
            }

            return new $morphTarget;
        }

        $related = $relation->getRelated();

        return ModelService::isModelExcluded($related::class) ? null : $related;
    }
}

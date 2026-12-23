<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Illuminate\Database\Eloquent\Builder;

/**
 * LIMIT/OFFSET pages need a total order: without one, rows that tie on every
 * sort can come back in a different order on each request, so pages overlap
 * and other rows are never returned.
 */
class KeyTiebreaker
{
    public static function apply(Builder $query): Builder
    {
        $model = $query->getModel();
        $keyName = $model->getKeyName();

        if (blank($keyName)) {
            return $query;
        }

        $qualifiedKeyName = $model->getQualifiedKeyName();

        foreach ($query->getQuery()->orders ?? [] as $order) {
            // SQL Server rejects a column listed twice in ORDER BY.
            if (in_array($order['column'] ?? null, [$keyName, $qualifiedKeyName], true)) {
                return $query;
            }
        }

        // Pivot-style tables with a composite key have no column behind the default "id" key.
        if (! SchemaColumnInspector::tableHasColumn($model, $keyName)) {
            return $query;
        }

        return $query->orderBy($qualifiedKeyName);
    }

    // Id-range exports page with `key > last` and split ranges at a key, so a
    // key column that repeats (a view, a legacy table) would drop or repeat rows.
    public static function hasUsableKey(Builder $query): bool
    {
        $model = $query->getModel();
        $keyName = $model->getKeyName();

        if (blank($keyName) || ! SchemaColumnInspector::tableHasColumn($model, $keyName)) {
            return false;
        }

        return collect($model->getConnection()->getSchemaBuilder()->getIndexes($model->getTable()))
            ->contains(fn (array $index): bool => ($index['primary'] || $index['unique']) && $index['columns'] === [$keyName]);
    }
}

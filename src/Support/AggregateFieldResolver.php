<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Closure;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;

class AggregateFieldResolver
{
    /**
     * @param  Closure(): bool  $relatedHasColumn
     */
    public static function pivotColumn(Relation $relation, string $field, Closure $relatedHasColumn): ?string
    {
        if (! $relation instanceof BelongsToMany) {
            return null;
        }

        if (str_starts_with($field, 'pivot.')) {
            return $relation->qualifyPivotColumn(substr($field, 6));
        }

        // The field picker offers the related model's columns, so a name both tables carry means the related one.
        if (in_array($field, $relation->getPivotColumns(), true) && ! $relatedHasColumn()) {
            return $relation->qualifyPivotColumn($field);
        }

        return null;
    }

    public static function relatedHasColumn(Relation $relation, string $field): Closure
    {
        return fn (): bool => SchemaColumnInspector::tableHasColumn($relation->getRelated(), $field);
    }
}

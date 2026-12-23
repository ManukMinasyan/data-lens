<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Table\Strategies\Aggregate;

use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Padmission\DataLens\Services\ModelService;

class RelationshipResolver
{
    public function getForeignKeyFromRelationship(Model | string $model, string $relationship): ?string
    {
        try {
            $relation = ModelService::resolveRelation($model, $relationship);

            if (! $relation instanceof Relation) {
                return null;
            }

            return $this->extractForeignKey($relation);
        } catch (Exception) {
            return null;
        }
    }

    private function extractForeignKey(Relation $relation): ?string
    {
        if ($this->isThroughRelation($relation)) {
            return $relation->getFirstKeyName();
        }

        // MorphTo extends BelongsTo but has no single owner table, so it keeps its foreign key.
        if ($relation instanceof BelongsTo && ! $relation instanceof MorphTo) {
            return $relation->getOwnerKeyName();
        }

        if (method_exists($relation, 'getForeignKeyName')) {
            return $relation->getForeignKeyName();
        }

        return null;
    }

    private function isThroughRelation(Relation $relation): bool
    {
        return $relation instanceof HasManyThrough ||
               $relation instanceof HasOneThrough;
    }
}

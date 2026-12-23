<?php

namespace Padmission\DataLens\Services\ModelInfo\Relations;

use Illuminate\Database\Eloquent\Relations\Relation as IlluminateRelation;

class RelationType
{
    /**
     * @return class-string<IlluminateRelation>
     */
    public static function of(IlluminateRelation $relation): string
    {
        /** @var array<class-string<IlluminateRelation>, class-string<IlluminateRelation>> $aliases */
        $aliases = config('data-lens.relationship_type_aliases', []);

        $alias = $aliases[$relation::class] ?? null;

        return $alias !== null && $relation instanceof $alias ? $alias : $relation::class;
    }
}

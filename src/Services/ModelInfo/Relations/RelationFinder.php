<?php

namespace Padmission\DataLens\Services\ModelInfo\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation as IlluminateRelation;
use Illuminate\Support\Collection;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionUnionType;
use Throwable;

class RelationFinder
{
    /**
     * @param  class-string<Model>|Model  $model
     * @return Collection<int, Relation>
     */
    public static function forModel(string | Model $model): Collection
    {
        if (is_string($model)) {
            $model = new $model;
        }

        return (new self)->relations($model);
    }

    /**
     * @return Collection<Relation>
     */
    public function relations(Model $model): Collection
    {
        $class = new ReflectionClass($model);

        return collect($class->getMethods())
            ->filter($this->hasRelationReturnType(...))
            ->map(function (ReflectionMethod $method) use ($model): ?Relation {

                try {
                    $relation = $method->invoke($model);
                } catch (Throwable) {
                    return null;
                }

                if (! $relation instanceof IlluminateRelation) {
                    return null;
                }

                return new Relation(
                    $method->getName(),
                    RelationType::of($relation),
                    $relation->getRelated()::class,
                );
            })
            ->filter();
    }

    protected function hasRelationReturnType(
        ReflectionMethod $method
    ): bool {
        if ($method->getReturnType() instanceof ReflectionNamedType) {
            $returnType = $method->getReturnType()->getName();

            return is_a($returnType, IlluminateRelation::class, true);
        }

        if ($method->getReturnType() instanceof ReflectionUnionType) {
            foreach ($method->getReturnType()->getTypes() as $type) {
                $returnType = $type->getName();

                if (is_a($returnType, IlluminateRelation::class, true)) {
                    return true;
                }
            }
        }

        return false;
    }
}

<?php

namespace Padmission\DataLens\Services\ModelInfo;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Services\ModelInfo\Attributes\Attribute;
use Padmission\DataLens\Services\ModelInfo\Attributes\AttributeFinder;
use Padmission\DataLens\Services\ModelInfo\Relations\Relation;
use Padmission\DataLens\Services\ModelInfo\Relations\RelationFinder;
use ReflectionClass;

class ModelInfo
{
    /**
     * @return Collection<ModelInfo>
     */
    public static function forAllModels(
        ?string $directory = null,
        ?string $basePath = null,
        ?string $baseNamespace = null
    ): Collection {
        return ModelFinder::all($directory, $basePath, $baseNamespace)
            ->map(self::forModel(...));
    }

    /**
     * @param  class-string<Model>|Model|ReflectionClass  $model
     */
    public static function forModel(string | Model | ReflectionClass $model): self
    {
        if ($model instanceof ReflectionClass) {
            $model = $model->getName();
        }

        if (is_string($model)) {
            $model = new $model;
        }

        $overrideConnectionName = DataLens::resolveConnectionFor($model);
        $connection = $overrideConnectionName !== null
            ? DB::connection($overrideConnectionName)
            : $model->getConnection();
        $connectionName = $connection->getName() ?? 'default';

        return new self(
            $model::class,
            (new ReflectionClass($model))->getFileName(),
            $connectionName,
            $connection->getTablePrefix() . $model->getTable(),
            RelationFinder::forModel($model),
            AttributeFinder::forModel($model),
            self::getTraits($model),
            self::getExtraModelInfo($model),
        );
    }

    public function __construct(
        public string $class,
        public string $fileName,
        public string $connectionName,
        public string $tableName,
        public Collection $relations,
        public Collection $attributes,
        public Collection $traits,
        public mixed $extra = null,
    ) {}

    protected static function getExtraModelInfo(Model $model): mixed
    {
        if (method_exists($model, 'extraModelInfo')) {
            return $model->extraModelInfo();
        }

        return null;
    }

    protected static function getTraits(Model $model): Collection
    {
        return collect(array_values(class_uses($model)));
    }

    public function toArray(): array
    {
        $properties = get_object_vars($this);
        $properties['relations'] = $properties['relations']->toArray();
        $properties['attributes'] = $properties['attributes']->toArray();

        return $properties;
    }

    public function attribute(string $name): ?Attribute
    {
        return $this->attributes->first(
            fn (Attribute $attribute): bool => $attribute->name === $name
        );
    }

    public function relation(string $name): ?Relation
    {
        return $this->relations->first(
            fn (Relation $relation): bool => $relation->name === $name
        );
    }
}

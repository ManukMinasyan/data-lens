<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Padmission\DataLens\Concerns\HasDataLensMorphTargets;
use Padmission\DataLens\Services\CacheManager;
use Padmission\DataLens\Services\ModelService;
use ReflectionClass;
use Throwable;

class MorphTargetResolver
{
    public static function targetsFor(string $modelClass, string $relation): array
    {
        $cacheKey = ModelService::getPanelCacheKeyPrefix() . ":morph_targets:{$modelClass}:{$relation}";

        $cached = CacheManager::get(CacheManager::TYPE_MODEL_RELATIONSHIPS, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $targets = self::resolveTargets($modelClass, $relation);
        CacheManager::put(CacheManager::TYPE_MODEL_RELATIONSHIPS, $cacheKey, $targets);

        return $targets;
    }

    public static function isSupported(string $modelClass, string $relation): bool
    {
        if (self::targetsFor($modelClass, $relation) === []) {
            return false;
        }

        return self::isMorphToRelation($modelClass, $relation);
    }

    public static function isAllowedTarget(string $modelClass, string $relation, ?string $targetClass): bool
    {
        if ($targetClass === null || $targetClass === '') {
            return false;
        }

        if (! is_subclass_of($targetClass, Model::class)) {
            return false;
        }

        // targetsFor() is cached per model and relation, so exclusions are rechecked here.
        if (ModelService::isModelExcluded($targetClass)) {
            return false;
        }

        return in_array($targetClass, self::targetsFor($modelClass, $relation), true);
    }

    public static function optionsFor(string $modelClass, string $relation): array
    {
        $options = [];

        foreach (self::targetsFor($modelClass, $relation) as $targetClass) {
            $options[$targetClass] = ModelLabelResolver::singular($targetClass);
        }

        return $options;
    }

    /**
     * Take a relationships map (relation => label) and replace every
     * declared MorphTo with one entry per concrete target branch.
     *
     *   ['payeeable' => 'payeeable']
     * becomes
     *   ['payeeable@App\\Models\\Agency' => 'payeeable → Agency', ...]
     *
     * Non-MorphTo relations pass through unchanged.
     */
    public static function expandMorphRelations(string $modelClass, array $relationships): array
    {
        $expanded = [];

        foreach ($relationships as $relationName => $label) {
            if (! self::isSupported($modelClass, $relationName)) {
                $expanded[$relationName] = $label;

                continue;
            }

            foreach (self::optionsFor($modelClass, $relationName) as $targetClass => $targetLabel) {
                $key = RelationshipPathSegment::encodeSegment($relationName, $targetClass);
                $expanded[$key] = $label . ' → ' . $targetLabel;
            }
        }

        return $expanded;
    }

    public static function syntheticFields(string $modelClass): array
    {
        $panelId = filament()->getCurrentPanel()?->getId() ?? 'default';
        $cacheKey = "synthetic_morph_fields:{$panelId}:{$modelClass}";

        $cached = CacheManager::get(CacheManager::TYPE_MODEL_FIELDS, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $fields = self::buildSyntheticFields($modelClass);
        CacheManager::put(CacheManager::TYPE_MODEL_FIELDS, $cacheKey, $fields);

        return $fields;
    }

    /**
     * Flat ['key' => 'label'] mapping suitable for merging into a Filament
     * Select's options array (the rich syntheticFields() metadata above is
     * for the filter UI that needs to know about each field's options/type).
     */
    public static function syntheticFieldLabels(string $modelClass): array
    {
        $labels = [];

        foreach (self::syntheticFields($modelClass) as $key => $meta) {
            $labels[$key] = is_string($meta['label'] ?? null) ? $meta['label'] : $key;
        }

        return $labels;
    }

    private static function buildSyntheticFields(string $modelClass): array
    {
        if (! self::usesTrait($modelClass)) {
            return [];
        }

        $fields = [];
        $declarations = $modelClass::dataLensMorphTargets();

        if (! is_array($declarations)) {
            return [];
        }

        foreach (array_keys($declarations) as $relation) {
            if (! self::isMorphToRelation($modelClass, $relation)) {
                continue;
            }

            $fields["{$relation}_type"] = [
                'key' => "{$relation}_type",
                'label' => trans('data-lens::data-lens.fields.morph_type_label', ['relation' => $relation]),
                'type' => 'select',
                'options' => self::typeOptionsFor($modelClass, $relation),
            ];
        }

        return $fields;
    }

    private static function typeOptionsFor(string $modelClass, string $relation): array
    {
        $options = [];
        $morphMap = Relation::morphMap();
        $reverseMap = array_flip($morphMap);

        foreach (self::targetsFor($modelClass, $relation) as $targetClass) {
            $key = $reverseMap[$targetClass] ?? $targetClass;
            $options[$key] = ModelLabelResolver::singular($targetClass);
        }

        return $options;
    }

    private static function resolveTargets(string $modelClass, string $relation): array
    {
        if (! class_exists($modelClass)) {
            return [];
        }

        if (! self::usesTrait($modelClass)) {
            return [];
        }

        $all = $modelClass::dataLensMorphTargets();

        if (! is_array($all) || ! isset($all[$relation]) || ! is_array($all[$relation])) {
            return [];
        }

        return array_values(array_filter(
            $all[$relation],
            fn (string $targetClass): bool => is_subclass_of($targetClass, Model::class)
                && ! ModelService::isDataLensModel($targetClass)
                && ! ModelService::isModelExcluded($targetClass),
        ));
    }

    private static function usesTrait(string $modelClass): bool
    {
        try {
            $reflection = new ReflectionClass($modelClass);

            do {
                $traits = $reflection->getTraitNames();

                if (in_array(HasDataLensMorphTargets::class, $traits, true)) {
                    return true;
                }

                $reflection = $reflection->getParentClass();
            } while ($reflection !== false);
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    private static function isMorphToRelation(string $modelClass, string $relation): bool
    {
        try {
            if (! class_exists($modelClass) || ! is_subclass_of($modelClass, Model::class)) {
                return false;
            }

            $result = ModelService::resolveRelation($modelClass, $relation);

            return $result instanceof MorphTo;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Follow a relationship path on one record. A morph segment only continues
     * when the record points at that branch; any other row reads as null.
     */
    public static function traverse(mixed $record, string $relationshipPath): mixed
    {
        $current = $record;

        foreach (RelationshipPathSegment::decodedPath($relationshipPath) as [$relation, $morphTarget]) {
            if ($current === null) {
                return null;
            }

            if ($morphTarget !== null && method_exists($current, 'getAttribute')) {
                if (! $current instanceof Model || ! self::isAllowedTarget($current::class, $relation, $morphTarget)) {
                    return null;
                }

                $storedType = $current->getAttribute("{$relation}_type");

                if ($storedType !== $morphTarget && $storedType !== null) {
                    $morphMap = Relation::morphMap();
                    $alias = array_flip($morphMap)[$morphTarget] ?? null;

                    if ($alias === null || $storedType !== $alias) {
                        return null;
                    }
                }
            }

            $current = $current->{$relation};
        }

        return $current;
    }
}

<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\Builder;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Services\CacheManager;
use Padmission\DataLens\Services\FilterTypeResolver;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\MorphTargetResolver;
use Padmission\DataLens\Support\RelationshipPathSegment;
use Throwable;

/**
 * What the builder's picker can offer for a model: its fields (with their
 * filter type) and its relationships. Everything comes from the same services
 * the classic field and relationship selects use, so the same fields and
 * relationships are available in both builders.
 */
final class FieldCatalog
{
    /**
     * @var array<string, array<int, array{key: string, label: string, type: string, custom: bool}>>
     */
    private static array $fieldCache = [];

    /**
     * @var array<string, array<int, array{key: string, label: string, model: ?string}>>
     */
    private static array $relationshipCache = [];

    /**
     * @var array<string, array<int, string>>
     */
    private static array $columnCache = [];

    /**
     * @return array<int, array{key: string, label: string, type: string, custom: bool}>
     */
    public static function fields(?string $model): array
    {
        if (blank($model) || ! class_exists($model)) {
            return [];
        }

        if (isset(self::$fieldCache[$model])) {
            return self::$fieldCache[$model];
        }

        try {
            $fields = ModelService::getModelFields($model);
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        $catalog = [];

        foreach ($fields as $key => $label) {
            $key = (string) $key;

            $catalog[] = [
                'key' => $key,
                'label' => (string) $label,
                'type' => self::type($key, $model),
                'custom' => ModelService::isCustomField($key),
            ];
        }

        return self::$fieldCache[$model] = $catalog;
    }

    public static function type(?string $field, ?string $model): string
    {
        if (blank($field) || blank($model)) {
            return FilterType::TEXT->value;
        }

        try {
            return FilterTypeResolver::resolve($field, $model)->value;
        } catch (Throwable) {
            return FilterType::TEXT->value;
        }
    }

    public static function fieldLabel(?string $field, ?string $model): string
    {
        if (blank($field)) {
            return '';
        }

        foreach (self::fields($model) as $entry) {
            if ($entry['key'] === $field) {
                return $entry['label'];
            }
        }

        return ModelService::createLabelFromColumn($field);
    }

    /**
     * Relationships the relationship condition can follow from a model,
     * including one entry per declared morph target.
     *
     * @return array<int, array{key: string, label: string, model: ?string}>
     */
    public static function relationships(?string $model): array
    {
        if (blank($model) || ! class_exists($model)) {
            return [];
        }

        if (isset(self::$relationshipCache[$model])) {
            return self::$relationshipCache[$model];
        }

        try {
            $relationships = MorphTargetResolver::expandMorphRelations(
                $model,
                ModelService::getRelationships($model, 'all'),
            );
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        $keys = array_map(strval(...), array_keys($relationships));

        $connectionKey = class_exists($model) && is_subclass_of($model, Model::class)
            ? DataLens::resolvedConnectionName(new $model)
            : (string) config('database.default');

        // Panels and reporting connections can offer different relationships/schemas for the same model.
        $unusable = CacheManager::remember(
            CacheManager::TYPE_MODEL_RELATIONSHIPS,
            $connectionKey . ':' . str_replace('\\', '_', $model) . ':missing_foreign_key_columns:' . md5(implode(',', $keys)),
            fn (): array => array_values(array_filter(
                $keys,
                fn (string $key): bool => self::isMissingForeignKeyColumn($model, $key),
            )),
        );

        $catalog = [];

        foreach ($relationships as $key => $label) {
            $key = (string) $key;

            if (in_array($key, $unusable, true)) {
                continue;
            }

            $catalog[] = [
                'key' => $key,
                'label' => (string) $label,
                'model' => self::relatedModel($model, $key),
            ];
        }

        return self::$relationshipCache[$model] = $catalog;
    }

    /**
     * Whether a belongs-to relationship uses a foreign key column the model's
     * table doesn't have, e.g. one inherited from a trait shared by models
     * with different tables. A condition through it always fails in SQL, so
     * the picker doesn't offer it. Saved conditions and the classic builder
     * are unaffected. When it can't be told for sure, it's offered.
     */
    private static function isMissingForeignKeyColumn(string $model, string $relationship): bool
    {
        if (str_contains($relationship, '@') || ! method_exists($model, $relationship)) {
            return false;
        }

        try {
            /** @var Model $instance */
            $instance = new $model;
            $relation = $instance->{$relationship}();
        } catch (Throwable) {
            return false;
        }

        if (! $relation instanceof BelongsTo || $relation instanceof MorphTo || $relation->getChild()::class !== $model) {
            return false;
        }

        $foreignKey = $relation->getForeignKeyName();

        if (str_contains($foreignKey, '->')) {
            return false;
        }

        try {
            $connection = DataLens::resolveConnectionFor($instance);
            $cacheKey = DataLens::resolvedConnectionName($instance) . ':' . $model;
            self::$columnCache[$cacheKey] ??= array_map(strtolower(...), Schema::connection($connection)->getColumnListing($instance->getTable()));
        } catch (Throwable) {
            return false;
        }

        return self::$columnCache[$cacheKey] !== []
            && ! in_array(strtolower(Str::afterLast($foreignKey, '.')), self::$columnCache[$cacheKey], true);
    }

    public static function relatedModel(?string $model, ?string $path): ?string
    {
        if (blank($model) || blank($path)) {
            return null;
        }

        try {
            $related = ModelService::getClassFromRelationship($model, $path);
        } catch (Throwable) {
            return null;
        }

        return blank($related) ? null : $related;
    }

    /**
     * Human label for a relationship path, e.g. "Household Members › Incomes".
     */
    public static function relationshipPathLabel(?string $model, array $segments): string
    {
        $labels = [];
        $current = $model;

        foreach (array_values(array_filter($segments, filled(...))) as $segment) {
            $label = null;

            foreach (self::relationships($current) as $relationship) {
                if ($relationship['key'] === $segment || RelationshipPathSegment::relation($relationship['key']) === $segment) {
                    $label = $relationship['label'];

                    break;
                }
            }

            $labels[] = $label ?? ModelService::createLabelFromRelationship(RelationshipPathSegment::relation((string) $segment));
            $current = self::relatedModel($current, (string) $segment);
        }

        return implode(' › ', $labels);
    }

    /**
     * Lower-case singular noun for a relationship label, used in sentences
     * such as "Has a household member where…".
     */
    public static function noun(string $label): string
    {
        $last = Str::afterLast($label, ' › ');

        // "Payeeable → Agency": the morph target is the thing being described.
        if (Str::contains($last, ' → ')) {
            $last = Str::afterLast($last, ' → ');
        }

        return Str::lower(Str::singular($last));
    }

    public static function article(string $noun): string
    {
        $word = Str::lower(trim($noun));

        // Vowel letters with a consonant sound ("a user", "a one-time fee")
        // and a silent h ("an hour").
        if (Str::startsWith($word, ['uni', 'use', 'usu', 'uti', 'ura', 'uro', 'eu', 'one', 'once'])) {
            return 'a';
        }

        if (Str::startsWith($word, ['hour', 'honest', 'honor', 'honour', 'heir'])) {
            return 'an';
        }

        return in_array(Str::substr($word, 0, 1), ['a', 'e', 'i', 'o', 'u'], true) ? 'an' : 'a';
    }

    /**
     * Fields on directly related models whose label (or relationship label)
     * matches a search term. Used by the picker's search.
     *
     * @return array<int, array{relationship: string, relationshipLabel: string, key: string, label: string, type: string}>
     */
    public static function searchRelatedFields(?string $model, string $term, int $limit = 12): array
    {
        $term = Str::lower(trim($term));

        if ($term === '' || blank($model)) {
            return [];
        }

        $results = [];

        foreach (self::relationships($model) as $relationship) {
            if ($relationship['model'] === null) {
                continue;
            }

            $relationshipMatches = Str::contains(Str::lower($relationship['label']), $term);

            foreach (self::fields($relationship['model']) as $field) {
                if (! $relationshipMatches && ! Str::contains(Str::lower($field['label']), $term)) {
                    continue;
                }

                $results[] = [
                    'relationship' => $relationship['key'],
                    'relationshipLabel' => $relationship['label'],
                    'key' => $field['key'],
                    'label' => $field['label'],
                    'type' => $field['type'],
                ];

                if (count($results) >= $limit) {
                    return $results;
                }
            }
        }

        return $results;
    }

    public static function flush(): void
    {
        self::$fieldCache = [];
        self::$relationshipCache = [];
        self::$columnCache = [];
    }
}

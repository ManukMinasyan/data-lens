<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\Conditions\BooleanCondition;
use Padmission\DataLens\Enums\Conditions\DateCondition;
use Padmission\DataLens\Enums\Conditions\NumberCondition;
use Padmission\DataLens\Enums\Conditions\SelectCondition;
use Padmission\DataLens\Enums\Conditions\TextCondition;
use Padmission\DataLens\Enums\DatabaseColumnType;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Support\Filters\CustomFieldFilterTypes;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Support\Utils;
use Relaticle\CustomFields\Models\Contracts\HasCustomFields;
use Throwable;

/**
 * Determines the appropriate filter type for any field in the system
 */
class FilterTypeResolver
{
    /**
     * Operators that don't require a value input
     */
    protected const array NO_VALUE_OPERATORS = [
        BooleanCondition::IS_NULL->value,
        BooleanCondition::IS_NOT_NULL->value,
        BooleanCondition::IS_TRUE->value,
        BooleanCondition::IS_FALSE->value,
        TextCondition::IS_EMPTY->value,
        TextCondition::IS_NOT_EMPTY->value,
        DateCondition::IS_NULL->value,
        DateCondition::IS_NOT_NULL->value,
        DateCondition::TODAY->value,
        DateCondition::YESTERDAY->value,
        DateCondition::THIS_WEEK->value,
        DateCondition::LAST_WEEK->value,
        DateCondition::THIS_MONTH->value,
        DateCondition::LAST_MONTH->value,
        DateCondition::THIS_YEAR->value,
        DateCondition::LAST_YEAR->value,
        NumberCondition::IS_NULL->value,
        NumberCondition::IS_NOT_NULL->value,
        SelectCondition::IS_NULL->value,
        SelectCondition::IS_NOT_NULL->value,
    ];

    /**
     * Custom field type mappings
     *
     * @var array<string, FilterType>
     */
    private static array $customMappings = [];

    /**
     * Cache of field type resolutions to prevent repetitive database lookups
     */
    private static array $fieldTypeCache = [];

    /**
     * Determine the appropriate filter type for a field
     *
     * @param  string  $field  Field name to check
     * @param  string|Model  $model  Model class name or instance
     * @return FilterType The determined filter type
     */
    public static function resolve(string $field, string | Model $model): FilterType
    {
        // Convert model to class name if it's an instance, but also keep an
        // instance to feed the resolver.
        $modelClass = is_string($model) ? $model : $model::class;
        $modelInstance = is_string($model)
            ? (class_exists($model) ? app($model) : null)
            : $model;
        $resolvedConnection = $modelInstance instanceof Model
            ? DataLens::resolvedConnectionName($modelInstance)
            : (string) config('database.default');

        // Connection-aware mapping key prevents cache poisoning across connections,
        // and the in-memory key is scoped by tenant so Octane/workers don't leak
        // custom field types across tenants.
        $mappingKey = "{$resolvedConnection}.{$modelClass}.{$field}";
        $tenantId = Utils::isTenantEnabled() ? TenantResolver::getTenantId() : null;
        $tenantSuffix = match (true) {
            ! Utils::isTenantEnabled() => 'untenanted',
            $tenantId === null => 'no-tenant',
            default => 'tenant-' . $tenantId,
        };
        $memoryKey = "{$tenantSuffix}:{$mappingKey}";

        // Check local cache first for performance
        if (isset(self::$fieldTypeCache[$memoryKey])) {
            return self::$fieldTypeCache[$memoryKey];
        }

        // Check for custom mapping second. Custom mappings stay model-keyed
        // (developer-registered, not a per-connection schema fact).
        $customMappingKey = "{$modelClass}.{$field}";
        if (isset(self::$customMappings[$customMappingKey])) {
            self::$fieldTypeCache[$memoryKey] = self::$customMappings[$customMappingKey];

            return self::$fieldTypeCache[$memoryKey];
        }

        // Persistent cache key matches the in-memory key.
        $cacheKey = $mappingKey;
        $cachedType = CacheManager::get(CacheManager::TYPE_FILTER_TYPE, $cacheKey);
        if ($cachedType !== null) {
            // Store in memory cache for subsequent calls
            self::$fieldTypeCache[$memoryKey] = $cachedType;

            return $cachedType;
        }

        // Check for direct custom fields (custom_fields::code format, without relationship prefix)
        if (ModelService::isCustomField($field) && ! str_contains($field, '.')) {
            $resolvedType = self::resolveCustomFieldType($field, $modelClass);
            self::$fieldTypeCache[$memoryKey] = $resolvedType;
            CacheManager::put(CacheManager::TYPE_FILTER_TYPE, $cacheKey, $resolvedType);

            return $resolvedType;
        }

        // Handle relationship fields (with dots)
        if (str_contains($field, '.')) {
            $resolvedType = self::resolveRelationshipField($field, $modelClass);
            // Cache the result
            self::$fieldTypeCache[$memoryKey] = $resolvedType;
            CacheManager::put(CacheManager::TYPE_FILTER_TYPE, $cacheKey, $resolvedType);

            return $resolvedType;
        }

        try {
            // Skip if model doesn't exist
            if (! class_exists($modelClass)) {
                $guessedType = self::guessTypeFromFieldName($field);
                self::$fieldTypeCache[$memoryKey] = $guessedType;
                CacheManager::put(CacheManager::TYPE_FILTER_TYPE, $cacheKey, $guessedType);

                return $guessedType;
            }

            // Create model instance
            $model = $modelInstance ?? new $modelClass;

            // First, check if the field is an enum
            if (self::isEnumField($model, $field)) {
                self::$fieldTypeCache[$memoryKey] = FilterType::SELECT;
                CacheManager::put(CacheManager::TYPE_FILTER_TYPE, $cacheKey, FilterType::SELECT);

                return FilterType::SELECT;
            }

            // Check model casts first (most reliable)
            $casts = $model->getCasts();
            if (isset($casts[$field])) {
                $castType = $casts[$field];

                // Boolean types
                if (str_contains((string) $castType, 'bool')) {
                    self::$fieldTypeCache[$memoryKey] = FilterType::BOOLEAN;
                    CacheManager::put(CacheManager::TYPE_FILTER_TYPE, $cacheKey, FilterType::BOOLEAN);

                    return FilterType::BOOLEAN;
                }

                // Date types
                if (str_contains((string) $castType, 'date') || str_contains((string) $castType, 'time')) {
                    self::$fieldTypeCache[$memoryKey] = FilterType::DATE;
                    CacheManager::put(CacheManager::TYPE_FILTER_TYPE, $cacheKey, FilterType::DATE);

                    return FilterType::DATE;
                }

                // Number types
                if (str_contains((string) $castType, 'int') || str_contains((string) $castType, 'float') ||
                    str_contains((string) $castType, 'decimal') || str_contains((string) $castType, 'double')) {
                    self::$fieldTypeCache[$memoryKey] = FilterType::NUMBER;
                    CacheManager::put(CacheManager::TYPE_FILTER_TYPE, $cacheKey, FilterType::NUMBER);

                    return FilterType::NUMBER;
                }

                // Select/enum types
                if (str_contains((string) $castType, 'array') || str_contains((string) $castType, 'json') ||
                    str_contains((string) $castType, 'collection') || str_contains((string) $castType, 'enum')) {
                    self::$fieldTypeCache[$memoryKey] = FilterType::SELECT;
                    CacheManager::put(CacheManager::TYPE_FILTER_TYPE, $cacheKey, FilterType::SELECT);

                    return FilterType::SELECT;
                }
            }

            // Then check database schema
            $table = $model->getTable();
            $schema = Schema::connection(DataLens::resolveConnectionFor($model));
            if ($schema->hasTable($table) && $schema->hasColumn($table, $field)) {
                $columnType = $schema->getColumnType($table, $field);
                $filterType = DatabaseColumnType::fromType($columnType)->toFilterType();
                self::$fieldTypeCache[$memoryKey] = $filterType;
                CacheManager::put(CacheManager::TYPE_FILTER_TYPE, $cacheKey, $filterType);

                return $filterType;
            }
        } catch (Throwable) {
            // If anything fails, we'll fall back to field name guessing
        }

        // Fall back to guessing from field name
        $guessedType = self::guessTypeFromFieldName($field);
        self::$fieldTypeCache[$memoryKey] = $guessedType;
        CacheManager::put(CacheManager::TYPE_FILTER_TYPE, $cacheKey, $guessedType);

        return $guessedType;
    }

    /**
     * Check if a condition requires a value input
     *
     * @param  string  $condition  The condition value
     * @return bool True if the condition requires a value
     */
    public static function conditionRequiresValue(string $condition): bool
    {
        return ! in_array($condition, self::NO_VALUE_OPERATORS);
    }

    /**
     * Check if a field is an enum type in the model
     *
     * @param  Model|string  $model  Model class name or instance
     * @param  string  $field  Field name to check
     * @return bool True if the field is an enum type
     */
    public static function isEnumField(Model | string $model, string $field): bool
    {
        return EnumService::isEnum($model, $field);
    }

    /**
     * Get the enum class for a field if it exists
     *
     * @param  Model|string  $model  Model class name or instance
     * @param  string  $field  Field name to check
     * @return string|null The enum class name or null if not found
     */
    public static function getEnumClass(Model | string $model, string $field): ?string
    {
        return EnumService::getEnumClass($model, $field);
    }

    /**
     * Handle relationship fields
     */
    private static function resolveRelationshipField(string $field, string $modelClass): FilterType
    {
        // Handle custom fields with special prefix
        if (ModelService::isCustomField($field)) {
            // Extract the custom field code and resolve it directly
            $model = app($modelClass);
            $customField = ModelService::getCustomField($model, $field);

            if ($customField) {
                // Map the custom field type to a filter type
                return CustomFieldFilterTypes::filterType(CustomFieldFilterTypes::typeOf($customField));
            }

            // Default to text if we can't resolve the custom field
            return FilterType::TEXT;
        }

        // Simple case: one level of relationship (e.g., "user.name")
        $parts = explode('.', $field, 2);
        [$relationship, $relatedField] = $parts;

        try {
            $relatedModel = ModelService::getClassFromRelationship($modelClass, $relationship);

            if (! in_array($relatedModel, [null, '', '0'], true)) {
                // Recursively resolve the related field
                return self::resolve($relatedField, $relatedModel);
            }
        } catch (Throwable) {
            // Ignore errors and fall back to guessing
        }

        // If we can't resolve the relationship, guess from the field name
        return self::guessTypeFromFieldName($relatedField);
    }

    /**
     * Guess filter type based on field name patterns
     */
    private static function guessTypeFromFieldName(string $field): FilterType
    {
        // Boolean fields
        $booleanPatterns = [
            'is_', 'has_', 'can_', 'should_', 'active', 'enabled', 'verified', 'approved',
        ];

        foreach ($booleanPatterns as $pattern) {
            if (str_starts_with($field, $pattern) || $field === $pattern) {
                return FilterType::BOOLEAN;
            }
        }

        // Date fields
        $datePatterns = [
            '_at', '_date', '_on', 'date', 'created_at', 'updated_at', 'deleted_at', 'published_at',
        ];

        foreach ($datePatterns as $pattern) {
            if (str_ends_with($field, $pattern) || $field === $pattern) {
                return FilterType::DATE;
            }
        }

        // Number fields
        $numberPatterns = [
            '_id', 'count', 'amount', 'total', 'sum', 'price', 'cost', 'fee', 'tax',
            'quantity', 'qty', 'number', 'num', 'age', 'score', 'rating',
        ];

        foreach ($numberPatterns as $pattern) {
            if (str_ends_with($field, $pattern) || str_starts_with($field, $pattern) ||
                $field === $pattern || $field === 'id') {
                return FilterType::NUMBER;
            }
        }

        // Select fields
        $selectPatterns = [
            'type', 'status', 'state', 'category', 'tag', 'priority', 'level', 'role',
            'group', 'mode', 'method', 'format',
        ];

        foreach ($selectPatterns as $pattern) {
            if (str_ends_with($field, "_$pattern") || $field === $pattern) {
                return FilterType::SELECT;
            }
        }

        // Default to text
        return FilterType::TEXT;
    }

    /**
     * Resolve filter type for custom fields (custom_fields::code format)
     */
    private static function resolveCustomFieldType(string $field, string $modelClass): FilterType
    {
        try {
            if (! class_exists($modelClass)) {
                return FilterType::TEXT;
            }

            /** @var Model $model */
            $model = new $modelClass;

            // Check if model implements HasCustomFields interface
            if (! interface_exists(HasCustomFields::class) ||
                ! $model instanceof HasCustomFields) {
                return FilterType::TEXT;
            }

            $customField = ModelService::getCustomField($model, $field);

            if ($customField instanceof Model) {
                return CustomFieldFilterTypes::filterType(CustomFieldFilterTypes::typeOf($customField));
            }
        } catch (Throwable) {
            // Fall back to text on any error
        }

        return FilterType::TEXT;
    }
}

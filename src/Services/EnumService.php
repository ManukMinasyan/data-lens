<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use BackedEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;
use UnitEnum;

class EnumService
{
    /**
     * Get the enum class for a model field
     *
     * @param  Model|string  $model  Model instance or class name
     * @param  string  $field  Field name
     * @return string|null The enum class name or null if not found
     */
    public static function getEnumClass(Model | string $model, string $field): ?string
    {
        $modelInstance = is_string($model) ? new $model : $model;

        try {
            $casts = $modelInstance->getCasts();
            if (! isset($casts[$field])) {
                return null;
            }

            $castType = $casts[$field];
            if (! is_string($castType)) {
                return null;
            }

            // Format: 'Enum:ClassName' or 'enum:ClassName'
            if (str_contains(strtolower($castType), 'enum:')) {
                $enumClass = str_replace(['Enum:', 'enum:'], '', $castType);

                return explode(':', $enumClass)[0]; // Handle cases like 'Enum:class,type'
            }

            // Format: Direct class reference that is an enum
            if (class_exists($castType) && enum_exists($castType)) {
                return $castType;
            }

            // Format: Just 'enum' with a model method to get the class
            if (strtolower($castType) === 'enum' && method_exists($modelInstance, 'getEnumClass')) {
                return $modelInstance->getEnumClass($field);
            }

        } catch (Throwable $e) {
            Log::warning("Failed to determine enum class for field {$field}: " . $e->getMessage());
        }

        return null;
    }

    /**
     * Check if a field is an enum type
     *
     * @param  Model|string  $model  Model instance or class name
     * @param  string  $field  Field name
     * @return bool True if the field is an enum
     */
    public static function isEnum(Model | string $model, string $field): bool
    {
        return self::getEnumClass($model, $field) !== null;
    }

    /**
     * Check if a field is cast to a class that really exists as an enum.
     *
     * Stricter than isEnum(): a model's getEnumClass() hook can name a class
     * that is not an enum. Column type resolution and state formatting must
     * agree on the answer, so both go through this.
     *
     * @param  Model|string  $model  Model instance or class name
     * @param  string  $field  Field name
     */
    public static function castsToEnum(Model | string $model, string $field): bool
    {
        $enumClass = self::getEnumClass($model, $field);

        return $enumClass !== null && enum_exists($enumClass);
    }

    /**
     * Get all possible enum values with labels
     *
     * @param  string  $enumClass  The enum class name
     * @return Collection A collection of enum values with their labels
     */
    public static function getEnumValues(string $enumClass): Collection
    {
        if (! class_exists($enumClass) || ! enum_exists($enumClass)) {
            return collect([]);
        }

        // Get all enum cases
        $cases = $enumClass::cases();

        return collect($cases)->mapWithKeys(function ($case): array {
            $value = $case instanceof BackedEnum ? $case->value : $case->name;
            $label = self::getEnumLabel($case);

            return [$value => $label];
        });
    }

    /**
     * Get a formatted label for an enum value
     *
     * @param  UnitEnum  $enum  The enum value
     * @return string The formatted label
     */
    public static function getEnumLabel(UnitEnum $enum): string
    {
        // Check if the enum has a getLabel method
        if (method_exists($enum, 'getLabel')) {
            return $enum->getLabel();
        }

        // Check if the enum has a label method
        if (method_exists($enum, 'label')) {
            return $enum->label();
        }

        // Check if the enum has a getName method
        if (method_exists($enum, 'getName')) {
            return $enum->getName();
        }

        // Check if the enum has a name method
        if (method_exists($enum, 'name')) {
            return $enum->name();
        }

        // Use the name property (available on all enums)
        $name = $enum->name;

        // Format the name for display (convert snake_case or camelCase to Title Case)
        return ucwords(str_replace(['_', '-'], ' ', strtolower((string) preg_replace('/(?<!^)[A-Z]/', ' $0', $name))));
    }
}

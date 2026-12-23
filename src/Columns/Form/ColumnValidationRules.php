<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Form;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;

class ColumnValidationRules
{
    public static function relationshipRules(): array
    {
        return [
            'nullable',
            'string',
            'max:255',
            'regex:/^[a-zA-Z0-9_.@\\\\]+$/',  // Only allow alphanumeric, underscore, and dot characters for relationships
        ];
    }

    /**
     * Get validation rules for the field name field.
     */
    public static function fieldRules(): array
    {
        return [
            'required',
            'string',
            'max:255',
            'regex:/^[a-zA-Z0-9_]+(::)?[a-zA-Z0-9_]+$/',  // Allow alphanumeric, underscore, and double colon syntax for field names
        ];
    }

    /**
     * Get validation rules for the column type field.
     */
    public static function typeRules(): array
    {
        return [
            'required',
            'string',
            Rule::enum(ColumnType::class),
        ];
    }

    /**
     * Get validation rules for the label field.
     */
    public static function labelRules(): array
    {
        return [
            'required',
            'string',
            'max:255',
        ];
    }

    /**
     * Get validation rules for the format field.
     */
    public static function formatRules(): array
    {
        return [
            'nullable',
            'array',
            new class implements ValidationRule
            {
                public function validate(string $attribute, mixed $value, Closure $fail): void
                {
                    if (! is_array($value)) {
                        return;
                    }

                    $allowedKeys = [
                        'color', 'size', 'weight', 'family',
                        'icon', 'icon_position', 'icon_color',
                        'prefix', 'suffix', 'copyable', 'copy_message',
                        'limit', 'words', 'line_clamp', 'wrap', 'html',
                        'decimal_places', 'locale', 'thousands_separator', 'decimal_separator', 'divide_by',
                        'currency', 'date_format', 'date_format_custom', 'date_tooltip',
                    ];

                    foreach ($value as $key => $item) {
                        if (! is_string($key) || ! in_array($key, $allowedKeys, true)) {
                            $fail("The {$attribute}.{$key} format option is not supported.");

                            return;
                        }

                        if ($item === null || $item === '') {
                            continue;
                        }

                        if ($key === 'divide_by' && (! is_numeric($item) || (int) $item < 1)) {
                            $fail("The {$attribute}.divide_by must be a positive integer.");

                            return;
                        }

                        if (in_array($key, ['limit', 'words', 'line_clamp', 'decimal_places'], true) && (! is_numeric($item) || (int) $item < 0)) {
                            $fail("The {$attribute}.{$key} must be a non-negative integer.");

                            return;
                        }

                        if (in_array($key, ['wrap', 'html', 'copyable', 'date_tooltip'], true) && ! is_bool($item)) {
                            $fail("The {$attribute}.{$key} must be a boolean.");

                            return;
                        }
                    }
                }
            },
        ];
    }

    /**
     * Get validation rules for the aggregate function field.
     */
    public static function aggregateFunctionRules(): array
    {
        return [
            'nullable',
            Rule::enum(AggregateFunction::class),
        ];
    }

    /**
     * Get validation rules for the column classification field.
     */
    public static function classificationRules(): array
    {
        return [
            'required',
            'string',
            Rule::enum(ColumnClassification::class),
        ];
    }

    /**
     * Get validation rules for the filter group logic operator field.
     */
    public static function logicOperatorRules(): array
    {
        return [
            'required',
            'string',
            Rule::in(['and', 'or']),
        ];
    }

    /**
     * Get validation rules for deep relationship levels.
     */
    public static function relationshipLevelRules(): array
    {
        return [
            'nullable',
            'string',
            'max:100',
            'regex:/^[a-zA-Z0-9_.@\\\\]+$/',  // Only allow alphanumeric, underscore, and dot characters
        ];
    }

    /**
     * Get validation rules for the aggregate filter.
     */
    public static function aggregateFilterRules(): array
    {
        return [
            'nullable',
            'array',
        ];
    }

    /**
     * Get validation rules for the alias field.
     */
    public static function aliasRules(): array
    {
        return [
            'nullable',
            'string',
            'max:50',
            'regex:/^[a-zA-Z_][a-zA-Z0-9_]*$/',
        ];
    }
}

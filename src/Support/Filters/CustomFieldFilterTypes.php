<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support\Filters;

use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Enums\FilterType;

/**
 * How custom field types map onto filter types.
 *
 * Keys are the ones custom-fields v3 registers (`date-time`, `checkbox-list`,
 * `multi-select`). The underscore spellings are older custom-fields names,
 * still accepted for data that was never upgraded.
 *
 * Multi-choice types (`checkbox-list`, `multi-select`, `tags-input`) store a
 * JSON list. The select strategy compares one stored option id and can't
 * match a list, so they resolve to text, as they always have.
 */
final class CustomFieldFilterTypes
{
    private const array TYPES = [
        'number' => FilterType::NUMBER,
        'currency' => FilterType::NUMBER,
        'date' => FilterType::DATE,
        'date-time' => FilterType::DATE,
        'datetime' => FilterType::DATE,
        'checkbox' => FilterType::BOOLEAN,
        'toggle' => FilterType::BOOLEAN,
        'select' => FilterType::SELECT,
        'radio' => FilterType::SELECT,
    ];

    private const array DATE_TIME = ['date-time', 'datetime'];

    public static function filterType(?string $type): FilterType
    {
        return self::TYPES[$type ?? ''] ?? FilterType::TEXT;
    }

    public static function isDateTime(?string $type): bool
    {
        return in_array($type, self::DATE_TIME, true);
    }

    /**
     * Text, number, date, yes/no and single-choice types: the ones every
     * filter strategy reads correctly.
     */
    public static function isFilterable(?string $type): bool
    {
        return in_array($type, ['text', 'textarea', 'email', 'phone', 'link'], true)
            || array_key_exists($type ?? '', self::TYPES);
    }

    /**
     * The type key of a custom field model, whether it's cast to a string or
     * to an enum.
     */
    public static function typeOf(mixed $customField): string
    {
        $type = $customField instanceof Model ? $customField->getAttribute('type') : null;

        return match (true) {
            is_string($type) => $type,
            is_object($type) && property_exists($type, 'value') => (string) $type->value,
            default => '',
        };
    }
}

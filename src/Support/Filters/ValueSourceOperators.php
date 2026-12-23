<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support\Filters;

use Padmission\DataLens\Enums\Conditions\DateCondition;
use Padmission\DataLens\Enums\Conditions\NumberCondition;
use Padmission\DataLens\Enums\FilterType;

class ValueSourceOperators
{
    /**
     * Field types whose conditions can use a non-literal value source (v1).
     *
     * @var array<int, FilterType>
     */
    private const SUPPORTED_FIELD_TYPES = [
        FilterType::DATE,
        FilterType::NUMBER,
    ];

    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        return [
            DateCondition::EQUALS->value,
            DateCondition::NOT_EQUALS->value,
            DateCondition::BEFORE->value,
            DateCondition::ON_OR_BEFORE->value,
            DateCondition::AFTER->value,
            DateCondition::ON_OR_AFTER->value,
            NumberCondition::EQUALS->value,
            NumberCondition::NOT_EQUALS->value,
            NumberCondition::GREATER_THAN->value,
            NumberCondition::GREATER_THAN_OR_EQUAL->value,
            NumberCondition::LESS_THAN->value,
            NumberCondition::LESS_THAN_OR_EQUAL->value,
        ];
    }

    public static function supports(?string $operator): bool
    {
        if ($operator === null || $operator === '') {
            return false;
        }

        return in_array($operator, self::all(), true);
    }

    /**
     * Whether a condition on this field type + operator may use a non-literal
     * value source. Operator strings are shared across condition enums (e.g.
     * "equals" exists for text, number and date), so the field type — not the
     * operator alone — is what gates the value-source UI.
     */
    public static function appliesTo(?FilterType $fieldType, ?string $operator): bool
    {
        if (! in_array($fieldType, self::SUPPORTED_FIELD_TYPES, true)) {
            return false;
        }

        return self::supports($operator);
    }

    /**
     * The value sources actually offerable for a condition. "literal" is always
     * available; "field"/"dynamic" only when a compatible comparison field /
     * dynamic value exists — so the UI never offers a source that resolves to
     * an empty picker (e.g. a number field has no date-typed dynamic values).
     *
     * @return array<int, string>
     */
    public static function availableSources(
        ?FilterType $fieldType,
        ?string $operator,
        bool $hasComparableField,
        bool $hasDynamicValue,
    ): array {
        if (! self::appliesTo($fieldType, $operator)) {
            return [];
        }

        $sources = ['literal'];

        if ($hasComparableField) {
            $sources[] = 'field';
        }

        if ($hasDynamicValue) {
            $sources[] = 'dynamic';
        }

        return $sources;
    }
}

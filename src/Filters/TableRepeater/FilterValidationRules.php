<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\TableRepeater;

use Illuminate\Validation\Rule;
use Padmission\DataLens\Enums\Conditions\DateCondition;
use Padmission\DataLens\Enums\Conditions\NumberCondition;
use Padmission\DataLens\Enums\Conditions\TextCondition;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Enums\LogicOperator;

class FilterValidationRules
{
    public static function textValueRules(): array
    {
        return [
            'required',
            'string',
            'max:255',
        ];
    }

    /**
     * Get validation rules for number filter values.
     */
    public static function numberValueRules(): array
    {
        return [
            'required',
            'numeric',
        ];
    }

    /**
     * Get validation rules for number range start value.
     */
    public static function numberRangeStartRules(): array
    {
        return [
            'required',
            'numeric',
        ];
    }

    /**
     * Get validation rules for number range end value.
     */
    public static function numberRangeEndRules(string $startField = 'value_start'): array
    {
        return [
            'required',
            'numeric',
            //            'gte:' . $startField, // End value must be greater than or equal to start value
        ];
    }

    /**
     * Get validation rules for date filter values.
     */
    public static function dateValueRules(): array
    {
        return [
            'required',
            'date',
        ];
    }

    /**
     * Get validation rules for date range start value.
     */
    public static function dateRangeStartRules(): array
    {
        return [
            'required',
            'date',
        ];
    }

    /**
     * Get validation rules for date range end value.
     */
    public static function dateRangeEndRules(string $startField = 'date_value_start'): array
    {
        return [
            'required',
            'date',
            'after_or_equal:' . $startField, // End date must be after or equal to start date
        ];
    }

    /**
     * Get validation rules for filter field.
     */
    public static function fieldRules(): array
    {
        return [
            'required',
            'string',
            'max:255',
            'regex:/^[a-zA-Z0-9_.@\\\\]+$/', // Allow alphanumeric, underscore, and dot for field paths
        ];
    }

    /**
     * Get validation rules for the filter operator field.
     */
    public static function operatorRules(FilterType $filterType): array
    {
        $operatorEnum = match ($filterType) {
            FilterType::TEXT => TextCondition::class,
            FilterType::NUMBER => NumberCondition::class,
            FilterType::DATE => DateCondition::class,
            default => null,
        };

        $rules = [
            'required',
            'string',
        ];

        $rules[] = Rule::enum($operatorEnum);

        return $rules;
    }

    /**
     * Get validation rules for the filter logic operator field.
     */
    public static function logicOperatorRules(): array
    {
        return [
            'required',
            'string',
            Rule::enum(LogicOperator::class),
        ];
    }

    /**
     * Get validation rules for relationship field.
     */
    public static function relationshipRules(): array
    {
        return [
            'required',
            'string',
            'max:255',
            'regex:/^[a-zA-Z0-9_.@\\\\]+$/', // Allow alphanumeric, underscore, and dot for relationship paths
        ];
    }

    /**
     * Get validation rules for aggregate filter field.
     */
    public static function aggregateFilterRules(): array
    {
        return [
            'required',
            'array',
        ];
    }
}

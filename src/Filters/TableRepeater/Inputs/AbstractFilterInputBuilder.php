<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\TableRepeater\Inputs;

use Exception;
use Filament\Schemas\Components\Utilities\Get;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Filters\TableRepeater\Contracts\FilterInputBuilderInterface;
use Padmission\DataLens\Services\FilterTypeResolver;

abstract class AbstractFilterInputBuilder implements FilterInputBuilderInterface
{
    /**
     * Check if the value input should be shown
     */
    protected function shouldShowValueInput(Get $get, ?string $model): bool
    {
        if ($model === null) {
            return false;
        }

        $operator = $this->getOperator($get);
        if (blank($operator)) {
            return false;
        }

        // Skip no-value operators
        if (! FilterTypeResolver::conditionRequiresValue($operator)) {
            return false;
        }

        // Check if field is selected
        return filled($get('field'));
    }

    /**
     * Safely get value from form state, handling array/string conversions
     */
    protected function getSafeValue(Get $get): mixed
    {
        // Check if we have an array value stored separately
        $arrayValue = $get('value_array');
        if (is_array($arrayValue) && $arrayValue !== []) {
            return $arrayValue;
        }

        // Try to get the regular value
        try {
            $value = $get('value');
            // If it's a non-empty value, return it
            if (! in_array($value, [null, '', []], true)) {
                return $value;
            }
        } catch (Exception) {
            // Silently handle cast errors
        }

        return null;
    }

    /**
     * Get the filter type for a field
     */
    protected function getFieldFilterType(Get $get, ?string $model): ?FilterType
    {
        if ($model === null) {
            return null;
        }

        $field = $get('field');
        if (! $field) {
            return null;
        }

        return FilterTypeResolver::resolve($field, $model);
    }

    /**
     * Check if the input builder should handle the filter type
     */
    public function shouldHandle(Get $get, ?string $model): bool
    {
        if ($model === null) {
            return false;
        }

        $filterType = $this->getFieldFilterType($get, $model);

        return $filterType === $this->getFilterType();
    }

    public function getOperator(Get $get): ?string
    {
        return $get('operator');
    }
}

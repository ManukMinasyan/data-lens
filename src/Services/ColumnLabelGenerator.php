<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Illuminate\Support\Str;
use Padmission\DataLens\Enums\AggregateFunction;

/**
 * Service for generating human-readable column labels.
 */
class ColumnLabelGenerator
{
    /**
     * Generate a human-readable label for aggregate columns.
     */
    public function generateForAggregate(
        AggregateFunction $function,
        string $relationship,
        string $field
    ): string {
        $functionLabel = $function->getLabel();
        $relationshipLabel = $this->humanize($relationship);

        // Special handling for COUNT operations on ID fields
        if ($function === AggregateFunction::COUNT && strtolower($field) === 'id') {
            return "{$functionLabel} of {$relationshipLabel}";
        }

        // For other fields, include the field name in a readable format
        $fieldLabel = $this->humanize($field);

        return "{$functionLabel} of {$relationshipLabel} {$fieldLabel}";
    }

    /**
     * Convert camelCase or snake_case strings to human-readable format.
     */
    private function humanize(string $value): string
    {
        return Str::of($value)
            ->replace('_', ' ')
            ->replaceMatches('/([a-z])([A-Z])/', '$1 $2')
            ->title()
            ->toString();
    }
}

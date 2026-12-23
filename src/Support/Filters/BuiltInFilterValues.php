<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support\Filters;

use Padmission\DataLens\Data\Filters\DynamicValueDefinition;
use Padmission\DataLens\Enums\FilterType;

class BuiltInFilterValues
{
    /**
     * @return array<string, DynamicValueDefinition>
     */
    public static function all(): array
    {
        $definitions = [
            DynamicValueDefinition::make('today')
                ->label(__('data-lens::data-lens.filters.dynamic_values.today'))
                ->type(FilterType::DATE)
                ->resolveUsing(fn () => now()->startOfDay()),

            DynamicValueDefinition::make('start_of_current_month')
                ->label(__('data-lens::data-lens.filters.dynamic_values.start_of_current_month'))
                ->type(FilterType::DATE)
                ->resolveUsing(fn () => now()->startOfMonth()),

            DynamicValueDefinition::make('end_of_current_month')
                ->label(__('data-lens::data-lens.filters.dynamic_values.end_of_current_month'))
                ->type(FilterType::DATE)
                ->resolveUsing(fn () => now()->endOfMonth()),
        ];

        $keyed = [];
        foreach ($definitions as $definition) {
            $keyed[$definition->getName()] = $definition;
        }

        return $keyed;
    }
}

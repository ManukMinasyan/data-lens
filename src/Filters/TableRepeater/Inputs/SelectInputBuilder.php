<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\TableRepeater\Inputs;

use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Padmission\DataLens\Enums\Conditions\SelectCondition;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Filters\TableRepeater\TableRepeaterFilterBuilder;
use Padmission\DataLens\Services\CustomFieldOptionsService;
use Padmission\DataLens\Services\EnumService;
use Padmission\DataLens\Services\FilterTypeResolver;
use Padmission\DataLens\Services\ModelService;

class SelectInputBuilder extends AbstractFilterInputBuilder
{
    public function build(?string $model = null): Component
    {
        return Select::make('select_value')
            ->multiple(fn (Get $get): bool => $this->isMultiSelectOperator($this->getOperator($get)))
            ->columnSpan(1)
            ->options(function (Get $get) use ($model) {
                $field = $get('field');
                if (empty($field)) {
                    return [];
                }

                $resolvedModel = $model ?? TableRepeaterFilterBuilder::trustedModel($get('../../../../../../data_model'));

                if ($resolvedModel === null) {
                    return [];
                }

                // Check for enum field first
                $enumClass = FilterTypeResolver::getEnumClass($resolvedModel, $field);
                if (! in_array($enumClass, [null, '', '0'], true)) {
                    return EnumService::getEnumValues($enumClass)->toArray();
                }

                // Check for custom field with options
                if (ModelService::isCustomField($field)) {
                    return CustomFieldOptionsService::getOptions($resolvedModel, $field);
                }

                return [];
            })
            ->afterStateHydrated(function ($component, Get $get): void {
                $value = $this->getSafeValue($get);
                $isMultiple = $this->isMultiSelectOperator($this->getOperator($get));

                if ($value !== null) {
                    if ($isMultiple && ! is_array($value)) {
                        $component->state([$value]);
                    } elseif (! $isMultiple && is_array($value)) {
                        $component->state($value === [] ? null : reset($value));
                    } else {
                        $component->state($value);
                    }
                }
            })
            ->afterStateUpdated(function ($state, Set $set, Get $get): void {
                $isMultiple = $this->isMultiSelectOperator($this->getOperator($get));

                if ($isMultiple) {
                    $arrayValue = is_array($state) ? $state : ($state !== null ? [$state] : []);
                    $set('value_array', $arrayValue);
                    $set('value', null);
                } else {
                    $singleValue = is_array($state) ? ($state === [] ? null : reset($state)) : $state;
                    $set('value', $singleValue);
                    $set('value_array', []);
                }
            })
            ->live()
            ->dehydrated(false)
            ->searchable()
            ->preload()
            ->label(fn (Get $get): string => $this->isMultiSelectOperator($this->getOperator($get)) ? __('data-lens::data-lens.filters.values') : __('data-lens::data-lens.filters.value'))
            ->visible(fn (Get $get): bool => $this->shouldHandle($get, $model) && $this->shouldShowValueInput($get, $model))
            ->required();
    }

    public function getFilterType(): FilterType
    {
        return FilterType::SELECT;
    }

    /**
     * Check if the operator is a multi-select type
     *
     * @param  string|null  $operator  The operator value
     * @return bool True if the operator supports multiple values
     */
    protected function isMultiSelectOperator(?string $operator): bool
    {
        if (in_array($operator, [null, '', '0'], true)) {
            return false;
        }

        return in_array($operator, [
            SelectCondition::IN->value,
            SelectCondition::NOT_IN->value,
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\TableRepeater\Inputs;

use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Padmission\DataLens\Enums\FilterType;

class BooleanInputBuilder extends AbstractFilterInputBuilder
{
    public function build(?string $model = null): Component
    {
        return Select::make('bool_value')
            ->statePath('value')
            ->options(['true' => __('data-lens::data-lens.filters.true'), 'false' => __('data-lens::data-lens.filters.false')])
            ->label(__('data-lens::data-lens.filters.value'))
            ->visible(function (Get $get) use ($model): bool {
                if (! $this->shouldShowValueInput($get, $model)) {
                    return false;
                }

                return $this->shouldHandle($get, $model);
            })
            ->required(function (Get $get) use ($model): bool {
                if (! $this->shouldShowValueInput($get, $model)) {
                    return false;
                }

                return $this->shouldHandle($get, $model);
            });
    }

    public function getFilterType(): FilterType
    {
        return FilterType::BOOLEAN;
    }
}

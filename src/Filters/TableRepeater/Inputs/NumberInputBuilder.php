<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\TableRepeater\Inputs;

use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Padmission\DataLens\Enums\Conditions\NumberCondition;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Filters\TableRepeater\FilterValidationRules;

class NumberInputBuilder extends AbstractFilterInputBuilder
{
    public function build(?string $model = null): Component
    {
        return Grid::make()
            ->columnSpan(1)
            ->visible(fn (Get $get): bool => $this->shouldHandle($get, $model)
                && $this->shouldShowValueInput($get, $model)
                && in_array($get('value_source'), [null, '', 'literal'], true))
            ->schema([
                // Text/Number value input
                TextInput::make('number_value')
                    ->label(__('data-lens::data-lens.filters.value'))
                    ->visible(fn (Get $get): bool => $this->shouldHandle($get, $model) && ! $this->isNumberRangeOperator($this->getOperator($get)))
                    ->numeric()
                    ->placeholder(__('data-lens::data-lens.filters.enter_value'))
                    ->live(onBlur: true)
                    ->afterStateHydrated(function ($component, Get $get) use ($model): void {
                        if ($this->shouldHandle($get, $model) && ! $this->isNumberRangeOperator($this->getOperator($get))) {
                            $component->state($get('value'));
                        }
                    })
                    ->afterStateUpdated(function ($state, Set $set, Get $get) use ($model): void {
                        if ($this->shouldHandle($get, $model) && ! $this->isNumberRangeOperator($this->getOperator($get))) {
                            $set('value', $state);
                        }
                    })
                    ->dehydrated(false)
                    ->required(function (Get $get) use ($model): bool {
                        if (! $this->shouldShowValueInput($get, $model) || $this->isNumberRangeOperator($this->getOperator($get))) {
                            return false;
                        }

                        return $this->shouldHandle($get, $model);
                    })
                    ->rules(function (Get $get) use ($model): array {
                        if (! $this->shouldShowValueInput($get, $model) || $this->isNumberRangeOperator($this->getOperator($get))) {
                            return [];
                        }

                        return $this->shouldHandle($get, $model) ? FilterValidationRules::numberValueRules() : [];
                    }),

                // Number range
                Grid::make(2)
                    ->columnSpanFull()
                    ->visible(fn (Get $get): bool => $this->isNumberRangeOperator($this->getOperator($get)))
                    ->schema([
                        // Number range - start value
                        TextInput::make('number_value_start')
                            ->label(__('data-lens::data-lens.filters.from_value'))
                            ->numeric()
                            ->live(onBlur: true)
                            ->afterStateHydrated(function ($component, Get $get) use ($model): void {
                                if ($this->shouldHandle($get, $model) && $this->isNumberRangeOperator($this->getOperator($get))) {
                                    $component->state($get('value_start'));
                                }
                            })
                            ->afterStateUpdated(function ($state, Set $set, Get $get) use ($model): void {
                                if ($this->shouldHandle($get, $model) && $this->isNumberRangeOperator($this->getOperator($get))) {
                                    $set('value_start', $state);
                                }
                            })
                            ->dehydrated(false)
                            ->required(function (Get $get) use ($model): bool {
                                if (! $this->shouldShowValueInput($get, $model) || ! $this->isNumberRangeOperator($this->getOperator($get))) {
                                    return false;
                                }

                                return $this->shouldHandle($get, $model);
                            })
                            ->rules(function (Get $get) use ($model): array {
                                if (! $this->shouldShowValueInput($get, $model) || ! $this->isNumberRangeOperator($this->getOperator($get))) {
                                    return [];
                                }

                                return $this->shouldHandle($get, $model) ? FilterValidationRules::numberRangeStartRules() : [];
                            }),

                        // Number range - end value
                        TextInput::make('number_value_end')
                            ->label(__('data-lens::data-lens.filters.to_value'))
                            ->numeric()
                            ->live(onBlur: true)
                            ->afterStateHydrated(function ($component, Get $get) use ($model): void {
                                if ($this->shouldHandle($get, $model) && $this->isNumberRangeOperator($this->getOperator($get))) {
                                    $component->state($get('value_end'));
                                }
                            })
                            ->afterStateUpdated(function ($state, Set $set, Get $get) use ($model): void {
                                if ($this->shouldHandle($get, $model) && $this->isNumberRangeOperator($this->getOperator($get))) {
                                    $set('value_end', $state);
                                }
                            })
                            ->dehydrated(false)
                            ->required(function (Get $get) use ($model): bool {
                                if (! $this->shouldShowValueInput($get, $model) || ! $this->isNumberRangeOperator($this->getOperator($get))) {
                                    return false;
                                }

                                return $this->shouldHandle($get, $model);
                            })
                            ->rules(function (Get $get) use ($model): array {
                                if (! $this->shouldShowValueInput($get, $model) || ! $this->isNumberRangeOperator($this->getOperator($get))) {
                                    return [];
                                }

                                return $this->shouldHandle($get, $model) ? FilterValidationRules::numberRangeEndRules('number_value_start') : [];
                            }),
                    ]),
            ]);
    }

    public function getFilterType(): FilterType
    {
        return FilterType::NUMBER;
    }

    /**
     * Check if operator is a number range type
     */
    protected function isNumberRangeOperator(?string $operator): bool
    {
        if (in_array($operator, [null, '', '0'], true)) {
            return false;
        }

        return in_array($operator, [
            NumberCondition::BETWEEN->value,
            NumberCondition::NOT_BETWEEN->value,
        ]);
    }
}

<?php

namespace Padmission\DataLens\Filters\TableRepeater;

use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Filters\TableRepeater\Inputs\BooleanInputBuilder;
use Padmission\DataLens\Filters\TableRepeater\Inputs\DateInputBuilder;
use Padmission\DataLens\Filters\TableRepeater\Inputs\NumberInputBuilder;
use Padmission\DataLens\Filters\TableRepeater\Inputs\SelectInputBuilder;
use Padmission\DataLens\Filters\TableRepeater\Inputs\TextInputBuilder;
use Padmission\DataLens\Services\FilterTypeResolver;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\Filters\ValueSourceOperators;
use Throwable;

class FieldFilterBuilder
{
    public static function block(?string $model = null): Block
    {
        return Block::make('field_expression')
            ->label(__('data-lens::data-lens.filters.field_filter'))
            ->icon('heroicon-o-rectangle-stack')
            ->schema([
                Grid::make(3)
                    ->columnSpan(3)
                    ->schema(static::getSchema($model)),
            ])
            ->columns(3);
    }

    public static function getSchema(?string $model = null): array
    {
        return [
            // Field selector
            Select::make('field')
                ->label(__('data-lens::data-lens.filters.field'))
                ->placeholder(__('data-lens::data-lens.filters.select'))
                ->options(function () use ($model): array {
                    if (in_array($model, [null, '', '0'], true)) {
                        return [];
                    }

                    return ModelService::getModelFields($model);
                })
                ->required()
                ->searchable()
                ->live()
                ->reactive()
                ->afterStateUpdated(function ($state, Set $set): void {
                    self::clearAllFields($set);
                }),

            // Operator selector
            Select::make('operator')
                ->label(__('data-lens::data-lens.filters.operator'))
                ->placeholder(__('data-lens::data-lens.filters.select'))
                ->options(function (Get $get) use ($model): array {
                    $field = $get('field');
                    if (! $field) {
                        return [];
                    }

                    if (in_array($model, [null, '', '0'], true)) {
                        return [];
                    }

                    $filterType = FilterTypeResolver::resolve($field, $model);

                    return $filterType->getConditions();
                })
                ->live()
                ->reactive()
                ->required()
                ->disabled(fn (Get $get): bool => ! $get('field'))
                ->afterStateUpdated(function ($state, Set $set): void {
                    self::clearValueFields($set);
                }),

            Select::make('value_source')
                ->label(__('data-lens::data-lens.filters.value_source'))
                ->options(fn (Get $get): array => self::valueSourceOptions($get, $model))
                ->default('literal')
                ->selectablePlaceholder(false)
                ->live()
                ->reactive()
                ->dehydrated()
                ->visible(fn (Get $get): bool => count(self::availableValueSources($get, $model)) > 1)
                ->afterStateUpdated(function ($state, Set $set): void {
                    $set('value', null);
                    $set('value_field', null);
                    $set('value_dynamic', null);
                }),

            Select::make('value_field')
                ->label(__('data-lens::data-lens.filters.compare_to_field'))
                ->options(fn (Get $get): array => self::sameTypeFieldOptions($get, $model))
                ->searchable()
                ->dehydrated()
                ->visible(fn (Get $get): bool => $get('value_source') === 'field' && in_array('field', self::availableValueSources($get, $model), true))
                ->required(fn (Get $get): bool => $get('value_source') === 'field' && in_array('field', self::availableValueSources($get, $model), true)),

            Select::make('value_dynamic')
                ->label(__('data-lens::data-lens.filters.dynamic_value'))
                ->options(fn (Get $get): array => self::dynamicValueOptions($get, $model))
                ->searchable()
                ->dehydrated()
                ->visible(fn (Get $get): bool => $get('value_source') === 'dynamic' && in_array('dynamic', self::availableValueSources($get, $model), true))
                ->required(fn (Get $get): bool => $get('value_source') === 'dynamic' && in_array('dynamic', self::availableValueSources($get, $model), true)),

            // Value inputs from the input registry
            ...self::getValueInputs($model),

            // Hidden field for canonical value storage
            // All visible inputs (text_value, number_value, date_value, select_value) sync to this field
            // via afterStateUpdated callbacks and read from it via afterStateHydrated
            Hidden::make('value')
                ->dehydrated(),
            Hidden::make('value_array')
                ->default([])
                ->dehydrated(),
            Hidden::make('value_start')
                ->dehydrated(),
            Hidden::make('value_end')
                ->dehydrated(),
        ];
    }

    private static function getValueInputs(?string $model): array
    {
        $inputRegistry = new FilterInputRegistry;
        $inputRegistry
            ->register(new DateInputBuilder)
            ->register(new NumberInputBuilder)
            ->register(new TextInputBuilder)
            ->register(new BooleanInputBuilder)
            ->register(new SelectInputBuilder);

        return $inputRegistry->buildAllFor($model);
    }

    private static function clearAllFields(Set $set): void
    {
        $set('operator', null);
        self::clearValueFields($set);
    }

    private static function clearValueFields(Set $set): void
    {
        $set('value', null);
        $set('value_array', []);
        $set('value_start', null);
        $set('value_end', null);
        $set('value_source', 'literal');
        $set('value_field', null);
        $set('value_dynamic', null);
    }

    /**
     * @return array<int, string>
     */
    private static function availableValueSources(Get $get, ?string $model): array
    {
        $field = $get('field');
        if (in_array($model, [null, '', '0'], true) || ! $field) {
            return [];
        }

        try {
            return ValueSourceOperators::availableSources(
                FilterTypeResolver::resolve($field, $model),
                $get('operator'),
                self::sameTypeFieldOptions($get, $model) !== [],
                self::dynamicValueOptions($get, $model) !== [],
            );
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * @return array<string, string>
     */
    private static function valueSourceOptions(Get $get, ?string $model): array
    {
        $labels = [
            'literal' => __('data-lens::data-lens.filters.value_source_literal'),
            'field' => __('data-lens::data-lens.filters.value_source_field'),
            'dynamic' => __('data-lens::data-lens.filters.value_source_dynamic'),
        ];

        return array_intersect_key($labels, array_flip(self::availableValueSources($get, $model)));
    }

    private static function sameTypeFieldOptions(Get $get, ?string $model): array
    {
        $field = $get('field');
        if (in_array($model, [null, '', '0'], true) || ! $field) {
            return [];
        }

        try {
            $type = FilterTypeResolver::resolve($field, $model);

            $options = [];
            foreach (ModelService::getModelFields($model) as $name => $label) {
                if ($name === $field) {
                    continue;
                }
                if (FilterTypeResolver::resolve($name, $model) === $type) {
                    $options[$name] = $label;
                }
            }

            return $options;
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    private static function dynamicValueOptions(Get $get, ?string $model): array
    {
        $field = $get('field');
        if (in_array($model, [null, '', '0'], true) || ! $field) {
            return [];
        }

        try {
            $type = FilterTypeResolver::resolve($field, $model);

            $options = [];
            foreach (DataLens::getFilterValues() as $name => $definition) {
                if ($definition->getType() === $type && $definition->appliesToModel($model)) {
                    $options[$name] = $definition->getLabel();
                }
            }

            return $options;
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }
}

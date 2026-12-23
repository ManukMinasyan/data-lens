<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\TableRepeater;

use Filament\Actions\Action;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\FilterType;
use Padmission\DataLens\Filters\TableRepeater\Inputs\NumberInputBuilder;
use Padmission\DataLens\Services\ModelService;

class AggregateFilterBuilder
{
    private const array NULL_OPERATORS = ['is_null', 'is_not_null'];

    public static function block(?string $model = null): Block
    {
        return Block::make('aggregate_expression')
            ->label(__('data-lens::data-lens.filters.aggregate_filter'))
            ->icon('heroicon-o-calculator')
            ->schema(static::getSchema($model))
            ->columns(3);
    }

    public static function getSchema(?string $model = null): array
    {
        return [
            Grid::make()
                ->columnSpanFull()
                ->columns(5)
                ->schema([
                    static::buildRelationshipSelector($model),
                    static::buildAggregateFunctionSelector($model),
                    static::buildFieldSelector($model),
                    static::buildOperatorSelector(),
                    ...static::buildValueInputs($model),
                ]),

            // Hidden fields for value storage (outside Grid)
            Hidden::make('value')
                ->default(null)
                ->dehydrated(),
            Hidden::make('value_start')
                ->default(null)
                ->dehydrated(),
            Hidden::make('value_end')
                ->default(null)
                ->dehydrated(),
            Hidden::make('aggregate_filters')
                ->default([])
                ->dehydrated(),
            Hidden::make('aggregate_filters_logic_operator')
                ->default('and')
                ->dehydrated(),
        ];
    }

    protected static function buildRelationshipSelector(?string $model): Select
    {
        $relationships = in_array($model, [null, '', '0'], true) ? [] : ModelService::getRelationships($model, 'plural');
        $defaultRelationship = array_key_first($relationships);

        return Select::make('relationship')
            ->label(__('data-lens::data-lens.filters.relationship'))
            ->placeholder(__('data-lens::data-lens.filters.select'))
            ->default($defaultRelationship !== 0 && ($defaultRelationship !== '' && $defaultRelationship !== '0') ? $defaultRelationship : null)
            ->options($relationships)
            ->required()
            ->searchable()
            ->live()
            ->reactive()
            ->afterStateUpdated(function ($state, Set $set): void {
                static::clearAllDependentFields($set);
            });
    }

    protected static function buildAggregateFunctionSelector(?string $model): Select
    {
        return Select::make('aggregate_function')
            ->label(__('data-lens::data-lens.filters.function'))
            ->placeholder(__('data-lens::data-lens.filters.select'))
            ->options(AggregateFunction::class)
            ->default('COUNT')
            ->required()
            ->live()
            ->reactive()
            ->suffixActions([
                static::buildConfigurationAction($model),
            ])
            ->afterStateUpdated(function ($state, Set $set): void {
                static::handleAggregateFunctionChange($state, $set);
            });
    }

    protected static function buildFieldSelector(?string $model): Select
    {
        return Select::make('field')
            ->label(__('data-lens::data-lens.filters.field'))
            ->placeholder(__('data-lens::data-lens.filters.select_field'))
            ->options(fn (Get $get): array => static::getFieldOptions($get, $model))
            ->required()
            ->searchable()
            ->live()
            ->reactive()
            ->visible(static::shouldShowFieldSelector(...))
            ->afterStateUpdated(function ($state, Set $set): void {
                static::clearValueFields($set);
            });
    }

    protected static function buildOperatorSelector(): Select
    {
        return Select::make('operator')
            ->label(__('data-lens::data-lens.filters.operator'))
            ->placeholder(__('data-lens::data-lens.filters.select'))
            ->options(FilterType::AGGREGATE->getConditions())
            ->required()
            ->live()
            ->reactive()
            ->visible(static::shouldShowOperator(...))
            ->afterStateUpdated(function ($state, Set $set): void {
                static::clearValueFields($set);
            });
    }

    protected static function buildValueInputs(string $model): array
    {
        $numberInputBuilder = new NumberInputBuilder;

        return [
            $numberInputBuilder
                ->build($model)
                ->visible(fn (Get $get): bool => static::shouldShowOperator($get) &&
                    ! static::shouldShowNullPlaceholder($get)),

        ];
    }

    protected static function buildConfigurationAction(?string $model): Action
    {
        if (in_array($model, [null, '', '0'], true)) {
            return Action::make('configure')
                ->disabled()
                ->hidden();
        }

        $configAction = new AggregateFilterConfigAction;

        return $configAction->build($model);
    }

    protected static function getFieldOptions(Get $get, ?string $model): array
    {
        if (in_array($model, [null, '', '0'], true)) {
            return [];
        }

        $relationship = $get('relationship');
        if (! $relationship) {
            return [];
        }

        $relatedModel = ModelService::getClassFromRelationship($model, $relationship);
        if (in_array($relatedModel, [null, '', '0'], true)) {
            return [];
        }

        $fields = ModelService::getModelFields($relatedModel);
        $aggregateFunction = $get('aggregate_function');

        $isCount = $aggregateFunction instanceof AggregateFunction
            ? $aggregateFunction === AggregateFunction::COUNT
            : $aggregateFunction === 'COUNT';

        if ($isCount) {
            return array_merge(['*' => 'All Records'], $fields);
        }

        return $fields;
    }

    protected static function handleAggregateFunctionChange($state, Set $set): void
    {
        $isCount = $state instanceof AggregateFunction
            ? $state === AggregateFunction::COUNT
            : $state === 'COUNT';

        if ($isCount) {
            $set('field', '*');
        } else {
            $set('field', null);
        }

        static::clearValueFields($set);
    }

    protected static function clearAllDependentFields(Set $set): void
    {
        $set('aggregate_function', null);
        $set('field', null);
        static::clearValueFields($set);
    }

    protected static function clearValueFields(Set $set): void
    {
        $set('value', null);
        $set('value_start', null);
        $set('value_end', null);
    }

    protected static function shouldShowFieldSelector(Get $get): bool
    {
        return ! empty($get('relationship')) && ! empty($get('aggregate_function'));
    }

    protected static function shouldShowOperator(Get $get): bool
    {
        return ! empty($get('relationship')) &&
            ! empty($get('aggregate_function')) &&
            ! empty($get('field'));
    }

    protected static function shouldShowNullPlaceholder(Get $get): bool
    {
        $operator = $get('operator');
        if (! $operator || ! static::shouldShowOperator($get)) {
            return false;
        }

        return in_array($operator, self::NULL_OPERATORS);
    }
}

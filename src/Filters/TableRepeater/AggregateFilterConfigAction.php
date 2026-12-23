<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\TableRepeater;

use Filament\Actions\Action;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Container\Container;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\Utils;

class AggregateFilterConfigAction
{
    protected ModelService $modelService;

    protected FieldFilterBuilder $fieldFilterBuilder;

    protected RelationshipFilterBuilder $relationshipFilterBuilder;

    public function __construct(
        ?ModelService $modelService = null,
        ?FieldFilterBuilder $fieldFilterBuilder = null,
        ?RelationshipFilterBuilder $relationshipFilterBuilder = null
    ) {
        $this->modelService = $modelService ?? Container::getInstance()->make(ModelService::class);
        $this->fieldFilterBuilder = $fieldFilterBuilder ?? Container::getInstance()->make(FieldFilterBuilder::class);
        $this->relationshipFilterBuilder = $relationshipFilterBuilder ?? Container::getInstance()->make(RelationshipFilterBuilder::class);
    }

    /**
     * Build the Configure Aggregation action
     */
    public function build(string $baseModel): Action
    {
        return Action::make('configureAggregation')
            ->label(__('data-lens::data-lens.filters.configure_aggregation'))
            ->icon('heroicon-o-adjustments-horizontal')
            ->badge(function (Get $get): ?string {
                $filters = $get('aggregate_filters') ?? [];
                $count = count($filters);

                return $count !== 0 ? (string) $count : null;
            })
            ->color(function (Get $get): string {
                $filters = $get('aggregate_filters') ?? [];

                return count($filters) > 0 ? 'warning' : 'gray';
            })
            ->modalHeading(__('data-lens::data-lens.filters.configure_aggregation_filters'))
            ->modalDescription(__('data-lens::data-lens.filters.configure_aggregation_filters_description'))
            ->modalSubmitActionLabel(__('data-lens::data-lens.filters.apply_filters'))
            ->modalWidth('5xl')
            ->slideOver()
            ->visible(fn (Get $get): bool =>
                // Check if aggregate filters are enabled globally
                Utils::isAggregateFiltersEnabled() &&
                // Only show for aggregate columns with a relationship
                ! empty($get('aggregate_function')) && ! empty($get('relationship')))
            ->schema(function (Get $get) use ($baseModel): array {
                $relationship = $get('relationship');
                if (! $relationship) {
                    return [];
                }

                $relatedModelClass = $this->modelService::getClassFromRelationship($baseModel, $relationship);
                if (in_array($relatedModelClass, [null, '', '0'], true)) {
                    return [];
                }

                // Get default values from the aggregate filter fields
                $defaultFilters = $get('aggregate_filters') ?? [];
                $logicOperator = $get('aggregate_filters_logic_operator') ?? 'and';

                // Build a filter builder for the related model
                return [
                    Placeholder::make('filterDescription')
                        ->content(function () use ($get, $relatedModelClass): string {
                            $aggregateFunction = $get('aggregate_function');
                            $functionName = $aggregateFunction instanceof AggregateFunction
                                ? strtolower($aggregateFunction->value)
                                : strtolower((string) $aggregateFunction);

                            return 'These filters determine which records from the "' . class_basename($relatedModelClass) .
                                   '" model will be included in the ' . $functionName .
                                   ' calculation. Filter groups help you organize and combine different conditions.';
                        })
                        ->columnSpanFull(),

                    // Add global logic operator selection for combining filter groups
                    Select::make('aggregateFiltersLogicOperator')
                        ->label(__('data-lens::data-lens.filters.groups_logic_operator'))
                        ->options([
                            'and' => __('data-lens::data-lens.filters.combine_conditions_and'),
                            'or' => __('data-lens::data-lens.filters.combine_conditions_or'),
                        ])
                        ->default($logicOperator)
                        ->helperText(__('data-lens::data-lens.filters.groups_logic_operator_helper'))
                        ->columnSpanFull(),

                    // Filter groups container
                    Builder::make('aggregateFilters')
                        ->label(__('data-lens::data-lens.filters.filter_groups'))
                        ->addActionLabel(__('data-lens::data-lens.filters.add_filter_group'))
                        ->blocks([
                            $this->buildFilterGroupBlock($relatedModelClass),
                        ])
                        ->collapsed(false)
                        ->collapsible()
                        ->columnSpanFull()
                        ->default($defaultFilters),
                ];
            })
            ->action(function (array $data, Set $set): void {
                // Store the filters directly in the aggregate filter fields
                $filters = $data['aggregateFilters'] ?? [];
                $set('aggregate_filters', $filters);
                $set('aggregate_filters_logic_operator', $data['aggregateFiltersLogicOperator'] ?? 'and');
            });
    }

    /**
     * Build a filter group block
     */
    public function buildFilterGroupBlock(string $modelClass): Block
    {
        return Block::make('filter_group')
            ->label(__('data-lens::data-lens.filters.filter_group'))
            ->icon('heroicon-o-folder')
            ->schema([
                // Logic operator for this group
                Select::make('logic_operator')
                    ->label(__('data-lens::data-lens.filters.conditions_logic'))
                    ->options([
                        'and' => __('data-lens::data-lens.filters.combine_conditions_and'),
                        'or' => __('data-lens::data-lens.filters.combine_conditions_or'),
                    ])
                    ->default('and')
                    ->helperText(__('data-lens::data-lens.filters.conditions_logic_helper'))
                    ->columnSpanFull(),

                // Filter conditions within this group
                Builder::make('expressions')
                    ->label('Filter Conditions')
                    ->addActionLabel('Add Condition')
                    ->blocks([
                        // Field condition
                        $this->fieldFilterBuilder->block($modelClass),
                        // Relationship condition
                        $this->relationshipFilterBuilder->block($modelClass),
                    ])
                    ->columnSpanFull(),
            ]);
    }
}

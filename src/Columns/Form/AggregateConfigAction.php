<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Form;

use Filament\Actions\Action;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Container\Container;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Filters\TableRepeater\DataTransformer;
use Padmission\DataLens\Filters\TableRepeater\FieldFilterBuilder;
use Padmission\DataLens\Filters\TableRepeater\RelationshipFilterBuilder;
use Padmission\DataLens\Services\ColumnLabelGenerator;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\RelationshipPathSegment;
use Padmission\DataLens\Support\Utils;

class AggregateConfigAction
{
    protected ModelService $modelService;

    protected FieldFilterBuilder $fieldFilterBuilder;

    protected RelationshipFilterBuilder $relationshipFilterBuilder;

    protected ColumnLabelGenerator $labelGenerator;

    public function __construct(
        ?ModelService $modelService = null,
        ?FieldFilterBuilder $fieldFilterBuilder = null,
        ?RelationshipFilterBuilder $relationshipFilterBuilder = null,
        ?ColumnLabelGenerator $labelGenerator = null
    ) {
        $this->modelService = $modelService ?? Container::getInstance()->make(ModelService::class);
        $this->fieldFilterBuilder = $fieldFilterBuilder ?? Container::getInstance()->make(FieldFilterBuilder::class);
        $this->relationshipFilterBuilder = $relationshipFilterBuilder ?? Container::getInstance()->make(RelationshipFilterBuilder::class);
        $this->labelGenerator = $labelGenerator ?? Container::getInstance()->make(ColumnLabelGenerator::class);
    }

    /**
     * Build the Configure Aggregate action
     */
    public function build(): Action
    {
        return Action::make('configureAggregate')
            ->label(__('data-lens::data-lens.columns.configure_aggregation'))
            ->icon('heroicon-o-cog-6-tooth')
            ->tooltip(__('data-lens::data-lens.columns.configure_aggregate_tooltip'))
            ->badge(function (Get $get): ?string {
                $aggregateFunction = $get('aggregate_function');
                $filtersInSettings = $get('settings.aggregate_filters') ?? [];
                $directFilters = $get('aggregateFilters') ?? [];
                $filters = empty($filtersInSettings) ? $directFilters : $filtersInSettings;
                $filterCount = count($filters);
                if ($aggregateFunction && $filterCount > 0) {
                    return $filterCount . '+';
                }
                if ($aggregateFunction) {
                    return '✓';
                }

                if ($filterCount > 0) {
                    return (string) $filterCount;
                }

                return null;
            })
            ->color(function (Get $get): string {
                $aggregateFunction = $get('aggregate_function');
                $filtersInSettings = $get('settings.aggregate_filters') ?? [];
                $directFilters = $get('aggregateFilters') ?? [];
                $filters = empty($filtersInSettings) ? $directFilters : $filtersInSettings;

                if ($aggregateFunction) {
                    return count($filters) > 0 ? 'warning' : 'primary';
                }

                return 'gray';
            })
            ->modalHeading(__('data-lens::data-lens.columns.aggregate_configuration'))
            ->modalDescription(__('data-lens::data-lens.columns.configure_aggregate_description'))
            ->modalSubmitActionLabel(__('data-lens::data-lens.actions.save'))
            ->modalWidth('5xl')
            ->slideOver()
            ->visible(function (Get $get): bool {
                // Check if aggregate columns are enabled globally
                if (! Utils::isAggregateColumnsEnabled()) {
                    return false;
                }

                $classification = $get('classification');
                $settings = $get('settings');

                // Check classification from settings if available
                if ($settings && isset($settings['classification'])) {
                    $classification = $settings['classification'];
                }

                return $classification === ColumnClassification::AGGREGATE->value &&
                       ! empty($get('relationship'));
            })
            ->fillForm(function (Get $get): array {
                $aggregateFunction = $get('aggregate_function');
                $filtersInSettings = $get('settings.aggregate_filters') ?? [];
                $directFilters = $get('aggregateFilters') ?? [];
                $defaultFilters = empty($filtersInSettings) ? $directFilters : $filtersInSettings;
                $logicOperator = $get('settings.aggregate_filters_logic_operator') ?? 'and';

                return [
                    'aggregate_function' => $aggregateFunction,
                    'aggregateFilters' => DataTransformer::transformForForm($defaultFilters),
                    'aggregateFiltersLogicOperator' => $logicOperator,
                ];
            })
            ->schema(function (Get $get): array {
                $modelClass = $get('../../data_model');
                $relationship = $get('relationship');

                if (! $modelClass || ! $relationship) {
                    return [];
                }

                $relatedModelClass = $this->modelService::getClassFromRelationship($modelClass, $relationship);
                if ($relatedModelClass === null || $relatedModelClass === '') {
                    return [];
                }

                return [
                    Select::make('aggregate_function')
                        ->label(__('data-lens::data-lens.columns.aggregate_function'))
                        ->options(AggregateFunction::class)
                        ->searchable()
                        ->placeholder(__('data-lens::data-lens.columns.select_function'))
                        ->required()
                        ->rules(ColumnValidationRules::aggregateFunctionRules())
                        ->columnSpanFull()
                        ->reactive()
                        ->afterStateUpdated(function (Get $get, Set $set, $state): void {
                            // Update the main form's aggregate function
                            $set('../aggregate_function', $state);

                            if ($state !== null) {
                                $relationship = $get('../relationship');
                                $aggregateFunction = $state instanceof AggregateFunction ? $state : AggregateFunction::from($state);

                                // Auto-configure for COUNT function
                                if ($aggregateFunction === AggregateFunction::COUNT) {
                                    $set('../field', 'id');
                                    $set('../type', 'number');
                                    // Generate label like "Count of {relationshipName}"
                                    if ($relationship) {
                                        $relationshipParts = explode('.', (string) $relationship);
                                        $lastRelationship = RelationshipPathSegment::relation(end($relationshipParts));
                                        $humanReadableLabel = 'Count of ' . ucfirst(str_replace('_', ' ', $lastRelationship));
                                        $set('../label', $humanReadableLabel);
                                        $set('../_has_modified_label', false); // Allow future auto-updates

                                        // Notify user about auto-configuration
                                        Notification::make()
                                            ->title(__('data-lens::data-lens.messages.auto_configured_count'))
                                            ->body(__('data-lens::data-lens.messages.auto_configured_count_details', ['label' => $humanReadableLabel]))
                                            ->info()
                                            ->duration(4000)
                                            ->send();
                                    }
                                } elseif ($aggregateFunction === AggregateFunction::CONCATENATE) {
                                    $set('../type', 'text');
                                    if (! $get('../_has_modified_label')) {
                                        $field = $get('../field');
                                        if ($field && $relationship) {
                                            $humanReadableLabel = $this->labelGenerator->generateForAggregate(
                                                $aggregateFunction,
                                                $relationship,
                                                $field
                                            );
                                            $set('../label', $humanReadableLabel);
                                        }
                                    }
                                } elseif (! $get('../_has_modified_label')) {
                                    // Update label if not manually modified for other functions
                                    $field = $get('../field');
                                    if ($field && $relationship) {
                                        $humanReadableLabel = $this->labelGenerator->generateForAggregate(
                                            $aggregateFunction,
                                            $relationship,
                                            $field
                                        );
                                        $set('../label', $humanReadableLabel);
                                    }
                                }
                            }
                        }),

                    Placeholder::make('filterDescription')
                        ->content(__('data-lens::data-lens.columns.aggregate_filters_description'))
                        ->columnSpanFull()
                        ->visible(fn (Get $get): bool => ! empty($get('aggregate_function'))),

                    Select::make('aggregateFiltersLogicOperator')
                        ->label(__('data-lens::data-lens.filters.filter_groups_logic'))
                        ->options([
                            'and' => __('data-lens::data-lens.filters.and'),
                            'or' => __('data-lens::data-lens.filters.or'),
                        ])
                        ->default('and')
                        ->rules(ColumnValidationRules::logicOperatorRules())
                        ->helperText(__('data-lens::data-lens.filters.logic_between_groups'))
                        ->columnSpanFull()
                        ->visible(fn (Get $get): bool => ! empty($get('aggregate_function'))),

                    Builder::make('aggregateFilters')
                        ->label(__('data-lens::data-lens.filters.filter_groups'))
                        ->addActionLabel(__('data-lens::data-lens.filters.add_filter_group'))
                        ->blocks([
                            $this->buildFilterGroupBlock($relatedModelClass),
                        ])
                        ->rules(ColumnValidationRules::aggregateFilterRules())
                        ->collapsed(false)
                        ->collapsible()
                        ->columnSpanFull()
                        ->visible(fn (Get $get): bool => ! empty($get('aggregate_function'))),
                ];
            })
            ->action(function (array $data, Set $set, Get $get): void {
                $aggregateFunction = $data['aggregate_function'] ?? null;

                // Validate that aggregate function is selected
                if (empty($aggregateFunction)) {
                    Notification::make()
                        ->title(__('data-lens::data-lens.validation.aggregate_function_required'))
                        ->body(__('data-lens::data-lens.validation.aggregate_function_required'))
                        ->warning()
                        ->duration(5000)
                        ->send();

                    return; // Don't save if no aggregate function selected
                }

                $set('aggregate_function', $aggregateFunction);

                $currentType = $get('type');
                switch ($aggregateFunction) {
                    case AggregateFunction::COUNT->value:
                    case AggregateFunction::COUNT_DISTINCT->value:
                        $set('field', 'id');
                        $set('type', 'number');

                        $relationship = $get('relationship');
                        if ($relationship) {
                            $relationshipParts = explode('.', $relationship);
                            $lastRelationship = RelationshipPathSegment::relation(end($relationshipParts));
                            $functionLabel = $aggregateFunction === AggregateFunction::COUNT_DISTINCT->value ? 'Count Distinct' : 'Count';
                            $humanReadableLabel = $functionLabel . ' of ' . ucfirst(str_replace('_', ' ', $lastRelationship));
                            $set('label', $humanReadableLabel);
                            $set('_has_modified_label', false);
                        }

                        break;

                    case AggregateFunction::SUM->value:
                    case AggregateFunction::AVG->value:
                    case AggregateFunction::MIN->value:
                    case AggregateFunction::MAX->value:
                        if (empty($currentType)) {
                            $set('type', 'number');
                        }

                        break;

                    case AggregateFunction::CONCATENATE->value:
                        $set('type', 'text');

                        break;
                }

                // Store the filters in the settings
                $filters = DataTransformer::transformForDatabase($data['aggregateFilters'] ?? []);
                $set('settings.aggregate_filters', $filters);
                $set('settings.aggregate_filters_logic_operator', $data['aggregateFiltersLogicOperator'] ?? 'and');

                // Send success notification
                $functionName = $aggregateFunction instanceof AggregateFunction ? $aggregateFunction->name : $aggregateFunction;
                $filterCount = count($filters);
                $message = "Aggregate function '{$functionName}' configured successfully";
                if ($filterCount > 0) {
                    $message .= " with {$filterCount} filter group(s)";
                }

                Notification::make()
                    ->title(__('data-lens::data-lens.messages.aggregation_configured'))
                    ->body($message)
                    ->success()
                    ->duration(3000)
                    ->send();
            });
    }

    /**
     * Build a filter group block
     */
    protected function buildFilterGroupBlock(string $modelClass): Block
    {
        return Block::make('filter_group')
            ->label(__('data-lens::data-lens.filters.filter_groups'))
            ->icon('heroicon-o-folder')
            ->schema([
                Select::make('logic_operator')
                    ->label(__('data-lens::data-lens.filters.logic_operator'))
                    ->options([
                        'and' => __('data-lens::data-lens.filters.and'),
                        'or' => __('data-lens::data-lens.filters.or'),
                    ])
                    ->default('and')
                    ->rules(ColumnValidationRules::logicOperatorRules())
                    ->helperText(__('data-lens::data-lens.filters.logic_within_group'))
                    ->columnSpanFull(),

                Builder::make('expressions')
                    ->label(__('data-lens::data-lens.filters.conditions'))
                    ->addActionLabel(__('data-lens::data-lens.filters.add_condition'))
                    ->blocks([
                        $this->fieldFilterBuilder->block($modelClass),
                        $this->relationshipFilterBuilder->block($modelClass),
                    ])
                    ->columnSpanFull(),
            ]);
    }
}

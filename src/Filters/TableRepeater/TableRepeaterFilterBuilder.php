<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\TableRepeater;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Padmission\DataLens\Enums\LogicOperator;
use Padmission\DataLens\Services\FilterTypeResolver;
use Padmission\DataLens\Services\ModelService;

class TableRepeaterFilterBuilder
{
    protected ?FilterGroupRepeater $repeater = null;

    public function build(): Grid
    {
        return Grid::make()
            ->schema([
                $this->buildGlobalLogicOperator(),
                $this->buildFilterGroupsRepeater(),
            ])
            ->columnSpanFull()
            ->visible(fn (Get $get): bool => (bool) $get('data_model'));
    }

    protected function buildGlobalLogicOperator(): Select
    {
        return Select::make('settings.filters.global_logic_operator')
            ->options([
                LogicOperator::AND->value => __('data-lens::data-lens.filters.combine_groups_and'),
                LogicOperator::OR->value => __('data-lens::data-lens.filters.combine_groups_or'),
            ])
            ->default(LogicOperator::OR->value)
            ->required()
            ->rules(TableRepeaterValidationRules::logicOperatorRules())
            ->helperText(__('data-lens::data-lens.filters.how_to_combine_groups'))
            ->label(__('data-lens::data-lens.filters.filter_groups_logic'));
    }

    protected function buildFilterGroupsRepeater(): FilterGroupRepeater
    {
        $this->repeater = FilterGroupRepeater::make('filters')
            ->dehydrateStateUsing(fn ($state): array => DataTransformer::transformForDatabase($state))
            ->schema([
                Hidden::make('type')->default('filter_group'),
                // Conditions list - flexible wrap layout
                Grid::make([
                    'default' => 1,
                    'sm' => 1,
                    'md' => 2,
                    'lg' => 2,
                    'xl' => 3,
                    '2xl' => 3,
                ])
                    ->schema(fn (Get $get): array => $this->buildConditionComponents($get))
                    ->columnSpanFull(),
            ])
            ->addActionLabel(__('data-lens::data-lens.filters.add_filter_group'))
            ->reorderable()
            ->collapsible()
            ->collapsed(false)
            ->columnSpanFull()
            ->defaultItems(0)
            ->itemLabel(fn (array $state): string => $this->getGroupHeading($state))
            ->labeledItemActions([
                $this->buildLogicOperatorToggleAction(),
                ActionGroup::make([
                    $this->buildAddFieldConditionAction(),
                    $this->buildAddRelationshipConditionAction(),
                    $this->buildAddAggregateConditionAction(),
                ])
                    ->label(__('data-lens::data-lens.filters.add_condition'))
                    ->icon('heroicon-o-plus-circle')
                    ->color('gray')
                    ->outlined()
                    ->size('xs')
                    ->button(),
            ]);

        return $this->repeater;
    }

    /**
     * data_model is client-side form state: never build value inputs (and their suggestion
     * and option queries) for a model the report builder does not offer.
     */
    public static function trustedModel(mixed $model): ?string
    {
        return is_string($model) && ModelService::isModelAllowed($model) ? $model : null;
    }

    protected function buildConditionComponents(Get $get): array
    {
        $expressions = $get('data.expressions') ?? [];

        // Try multiple paths to get the model
        $model = $get('../../../../data_model')
            ?? $get('../../../data_model')
            ?? $get('../../data_model')
            ?? $get('../data_model')
            ?? $get('data_model');

        $model = self::trustedModel($model);

        if (empty($expressions)) {
            return [
                TextEntry::make('no_conditions')
                    ->state(__('data-lens::data-lens.filters.no_conditions_in_group'))
                    ->extraAttributes(['class' => 'flex items-center justify-center py-8 text-sm text-gray-500 dark:text-gray-400']),
            ];
        }

        // Clear previous condition actions before rebuilding
        if ($this->repeater instanceof FilterGroupRepeater) {
            $this->repeater->clearConditionActions();
        }

        $components = [];
        $statePath = 'data.expressions';

        foreach ($expressions as $index => $condition) {
            $editAction = $this->buildEditConditionAction($index, $condition, $model, $this->repeater);
            $deleteAction = $this->buildDeleteConditionAction($index, $this->repeater);

            // Create the Placeholder and register actions with it
            $placeholder = TextEntry::make("condition_{$index}")
                ->hiddenLabel()
                ->registerActions([
                    $editAction,
                    $deleteAction,
                ])
                ->state(function (TextEntry $component) use ($condition, $index, $statePath, $model, $editAction, $deleteAction): Factory | View {
                    // Prepare actions with the placeholder as their schema component
                    $preparedEditAction = $component->prepareAction($editAction);
                    $preparedDeleteAction = $component->prepareAction($deleteAction);

                    return view('data-lens::components.filter-inline.condition-card', [
                        'condition' => $condition,
                        'index' => $index,
                        'statePath' => $statePath,
                        'model' => $model,
                        'editAction' => $preparedEditAction,
                        'deleteAction' => $preparedDeleteAction,
                    ]);
                });

            // Also register with repeater for cacheActions
            if ($this->repeater instanceof FilterGroupRepeater) {
                $this->repeater->registerConditionActions([
                    $editAction->getName() => $editAction,
                    $deleteAction->getName() => $deleteAction,
                ]);
            }

            $components[] = $placeholder;
        }

        return $components;
    }

    protected function buildLogicOperatorToggleAction(): Action
    {
        return Action::make('toggleLogicOperator')
            ->label(function (array $arguments, FilterGroupRepeater $component): string {
                $itemId = $arguments['item'] ?? null;

                if ($itemId === null) {
                    return __('data-lens::data-lens.filters.match_all');
                }

                $state = $component->getRawState();
                $logicOperator = $this->normalizeLogicOperator($state[$itemId]['data']['logic_operator'] ?? 'and');

                return $logicOperator === 'and'
                    ? __('data-lens::data-lens.filters.match_all')
                    : __('data-lens::data-lens.filters.match_any');
            })
            ->badge()
            ->color(function (array $arguments, FilterGroupRepeater $component): string {
                $itemId = $arguments['item'] ?? null;

                if ($itemId === null) {
                    return 'info';
                }

                $state = $component->getRawState();
                $logicOperator = $this->normalizeLogicOperator($state[$itemId]['data']['logic_operator'] ?? 'and');

                return $logicOperator === 'and' ? 'info' : 'warning';
            })
            ->action(function (array $arguments, FilterGroupRepeater $component): void {
                $itemId = $arguments['item'] ?? null;

                if ($itemId === null) {
                    return;
                }

                $state = $component->getRawState();

                $currentOperator = $this->normalizeLogicOperator($state[$itemId]['data']['logic_operator'] ?? 'and');
                $newOperator = $currentOperator === 'and' ? 'or' : 'and';

                $state[$itemId]['data']['logic_operator'] = $newOperator;
                $component->rawState($state);
                $component->callAfterStateUpdated();
            })
            ->tooltip(function (array $arguments, FilterGroupRepeater $component): string {
                $itemId = $arguments['item'] ?? null;

                if ($itemId === null) {
                    return __('data-lens::data-lens.filters.click_to_match_any');
                }

                $state = $component->getRawState();
                $logicOperator = $this->normalizeLogicOperator($state[$itemId]['data']['logic_operator'] ?? 'and');

                return $logicOperator === 'and'
                    ? __('data-lens::data-lens.filters.click_to_match_any')
                    : __('data-lens::data-lens.filters.click_to_match_all');
            });
    }

    private function normalizeLogicOperator(mixed $value): string
    {
        if ($value instanceof LogicOperator) {
            return strtolower($value->value);
        }

        if (is_bool($value)) {
            return $value ? 'and' : 'or';
        }

        return strtolower((string) $value) === 'and' ? 'and' : 'or';
    }

    protected function buildAddFieldConditionAction(): Action
    {
        return Action::make('addFieldCondition')
            ->label(__('data-lens::data-lens.filters.field_filter'))
            ->icon('heroicon-o-rectangle-stack')
            ->color('gray')
            ->outlined()
            ->size('xs')
            ->modalHeading(__('data-lens::data-lens.filters.add_field_filter'))
            ->modalWidth('5xl')
            ->form(function (Action $action): array {
                // Access the form data from the schema component (repeater)
                $component = $action->getSchemaComponent();
                $livewire = $component->getLivewire();

                // The data might be in different places depending on the Livewire component type
                $model = self::trustedModel(
                    $livewire->data['data_model']
                        ?? data_get($livewire, 'record.data_model')
                        ?? data_get($livewire, 'data.data_model')
                );

                return array_merge(
                    [Hidden::make('type')->default('field_expression')],
                    $this->getFieldExpressionSchema($model)
                );
            })
            ->action(function (array $data, array $arguments, FilterGroupRepeater $component): void {
                $itemId = $arguments['item'] ?? null;

                if ($itemId === null) {
                    return;
                }

                $state = $component->getRawState();
                $expressions = $state[$itemId]['data']['expressions'] ?? [];

                $type = $data['type'] ?? 'field_expression';
                unset($data['type']);

                $newCondition = [
                    'type' => $type,
                    'data' => $data,
                    'id' => Str::uuid()->toString(),
                ];

                $expressions[] = $newCondition;

                $state[$itemId]['data']['expressions'] = $expressions;
                $component->rawState($state);
                $component->callAfterStateUpdated();
            });
    }

    protected function buildAddRelationshipConditionAction(): Action
    {
        return Action::make('addRelationshipCondition')
            ->label(__('data-lens::data-lens.filters.relationship_filter'))
            ->icon('heroicon-o-link')
            ->color('gray')
            ->outlined()
            ->size('xs')
            ->modalHeading(__('data-lens::data-lens.filters.add_relationship_filter'))
            ->modalWidth('6xl')
            ->form(function (Action $action): array {
                // Access the form data from the schema component (repeater)
                $component = $action->getSchemaComponent();
                $livewire = $component->getLivewire();

                // The data might be in different places depending on the Livewire component type
                $model = self::trustedModel(
                    $livewire->data['data_model']
                        ?? data_get($livewire, 'record.data_model')
                        ?? data_get($livewire, 'data.data_model')
                );

                return array_merge(
                    [Hidden::make('type')->default('relationship_expression')],
                    $this->getRelationshipExpressionSchema($model)
                );
            })
            ->action(function (array $data, array $arguments, FilterGroupRepeater $component): void {
                $itemId = $arguments['item'] ?? null;

                if ($itemId === null) {
                    return;
                }

                $state = $component->getRawState();
                $expressions = $state[$itemId]['data']['expressions'] ?? [];

                $type = $data['type'] ?? 'relationship_expression';
                unset($data['type']);

                $newCondition = [
                    'type' => $type,
                    'data' => $data,
                    'id' => Str::uuid()->toString(),
                ];

                $expressions[] = $newCondition;

                $state[$itemId]['data']['expressions'] = $expressions;
                $component->rawState($state);
                $component->callAfterStateUpdated();
            });
    }

    protected function buildAddAggregateConditionAction(): Action
    {
        return Action::make('addAggregateCondition')
            ->label(__('data-lens::data-lens.filters.aggregate_filter'))
            ->icon('heroicon-o-calculator')
            ->color('gray')
            ->outlined()
            ->size('xs')
            ->modalHeading(__('data-lens::data-lens.filters.add_aggregate_filter'))
            ->modalWidth('5xl')
            ->form(function (Action $action): array {
                // Access the form data from the schema component (repeater)
                $component = $action->getSchemaComponent();
                $livewire = $component->getLivewire();

                // The data might be in different places depending on the Livewire component type
                $model = self::trustedModel(
                    $livewire->data['data_model']
                        ?? data_get($livewire, 'record.data_model')
                        ?? data_get($livewire, 'data.data_model')
                );

                return array_merge(
                    [Hidden::make('type')->default('aggregate_expression')],
                    $this->getAggregateExpressionSchema($model)
                );
            })
            ->action(function (array $data, array $arguments, FilterGroupRepeater $component): void {
                $itemId = $arguments['item'] ?? null;

                if ($itemId === null) {
                    return;
                }

                $state = $component->getRawState();
                $expressions = $state[$itemId]['data']['expressions'] ?? [];

                $type = $data['type'] ?? 'aggregate_expression';
                unset($data['type']);

                $newCondition = [
                    'type' => $type,
                    'data' => $data,
                    'id' => Str::uuid()->toString(),
                ];

                $expressions[] = $newCondition;

                $state[$itemId]['data']['expressions'] = $expressions;
                $component->rawState($state);
                $component->callAfterStateUpdated();
            });
    }

    protected function buildEditConditionAction(int $conditionIndex, array $condition, ?string $model, ?FilterGroupRepeater $repeater): Action
    {
        $conditionType = $condition['type'] ?? null;

        return Action::make("editCondition_{$conditionIndex}")
            ->icon('heroicon-o-pencil-square')
            ->iconButton()
            ->size('sm')
            ->color('gray')
            ->tooltip(__('data-lens::data-lens.filters.edit'))
            ->modalHeading(__('data-lens::data-lens.filters.edit_condition'))
            ->modalWidth('6xl')
            ->fillForm(function () use ($condition, $model): array {
                // Flatten the nested data structure for the form
                $formData = array_merge(
                    ['type' => $condition['type']],
                    $condition['data'] ?? []
                );

                // Split array values (DB format → Form format)
                // If value is an array, move it to value_array and set value to null
                if (isset($formData['value']) && is_array($formData['value'])) {
                    $formData['value_array'] = $formData['value'];
                    $formData['value'] = null;
                }

                // Also populate the display fields based on the value type
                if (isset($formData['field']) && $model) {
                    $filterType = FilterTypeResolver::resolve($formData['field'], $model);

                    // Handle single value
                    if (isset($formData['value']) && $formData['value'] !== null) {
                        match ($filterType->value) {
                            'date' => $formData['value_date'] = $formData['value'],
                            'boolean' => $formData['value_boolean'] = $formData['value'],
                            'text', 'number' => $formData['value_display'] = $formData['value'],
                            'select' => $formData['select_value'] = $formData['value'],
                            default => null,
                        };
                    }

                    // Handle array value (for "in" operator)
                    if (isset($formData['value_array']) && is_array($formData['value_array']) && $formData['value_array'] !== [] && $filterType->value === 'select') {
                        $formData['select_value'] = $formData['value_array'];
                    }
                }

                return $formData;
            })
            ->form(function () use ($conditionType, $model): array {
                if (! $conditionType || in_array($model, [null, '', '0'], true)) {
                    return [];
                }

                $schemaFields = match ($conditionType) {
                    'field_expression' => $this->getFieldExpressionSchemaForModal($model),
                    'relationship_expression' => $this->getRelationshipExpressionSchema($model),
                    'aggregate_expression' => $this->getAggregateExpressionSchema($model),
                    default => [],
                };

                return array_merge(
                    [Hidden::make('type')],
                    $schemaFields
                );
            })
            ->action(function (array $data, Action $action, TextEntry $component) use ($conditionIndex, $condition): void {
                // Find the FilterGroupRepeater by traversing up the component tree
                $container = $component;
                $filterRepeater = null;

                while ($container && ! ($container instanceof FilterGroupRepeater)) {
                    // Try to get parent through state path
                    if (method_exists($container, 'getParentComponent')) {
                        $container = $container->getParentComponent();
                    } elseif (method_exists($container, 'getContainer')) {
                        $container = $container->getContainer();
                    } else {
                        // Try to find it through the livewire component
                        $livewire = $component->getLivewire();
                        $form = $livewire->getForm('form');

                        // Get the repeater from the form schema
                        $filterRepeater = $form->getComponent('data.filters');

                        break;
                    }
                }

                if (! $filterRepeater && $container instanceof FilterGroupRepeater) {
                    $filterRepeater = $container;
                }

                if (! $filterRepeater) {
                    return;
                }

                // Get the item's UUID from the component's state path
                $statePath = $component->getStatePath();
                preg_match('/filters\.([^.]+)\./', $statePath, $matches);
                $itemId = $matches[1] ?? null;

                if (! isset($matches[1])) {
                    return;
                }

                // Get the repeater's raw state
                $allFilters = $filterRepeater->getRawState();

                if (! isset($allFilters[$itemId])) {
                    return;
                }

                // Get the expressions for this specific filter group
                $expressions = $allFilters[$itemId]['data']['expressions'] ?? [];

                // Structure the data properly, preserving the ID
                $type = $data['type'] ?? $condition['type'];
                unset($data['type']);

                // Merge incoming data with existing condition data
                $existingData = $condition['data'] ?? [];
                $mergedData = array_merge($existingData, $data);

                $expressions[$conditionIndex] = [
                    'type' => $type,
                    'data' => $mergedData,
                    'id' => $condition['id'] ?? Str::uuid()->toString(),
                ];

                // Update the state
                $allFilters[$itemId]['data']['expressions'] = $expressions;

                // Use Filament's proper state management
                $filterRepeater->rawState($allFilters);
                $filterRepeater->callAfterStateUpdated();
            });
    }

    protected function buildDeleteConditionAction(int $conditionIndex, ?FilterGroupRepeater $repeater): Action
    {
        return Action::make("deleteCondition_{$conditionIndex}")
            ->icon('heroicon-o-trash')
            ->iconButton()
            ->size('sm')
            ->color('danger')
            ->tooltip(__('data-lens::data-lens.filters.delete'))
            ->requiresConfirmation()
            ->modalHeading(__('data-lens::data-lens.filters.delete_condition'))
            ->modalDescription(__('data-lens::data-lens.filters.confirm_delete_condition'))
            ->action(function (Action $action, TextEntry $component) use ($conditionIndex): void {
                // Find the FilterGroupRepeater by traversing up the component tree
                $container = $component;
                $filterRepeater = null;

                while ($container && ! ($container instanceof FilterGroupRepeater)) {
                    // Try to get parent through state path
                    if (method_exists($container, 'getParentComponent')) {
                        $container = $container->getParentComponent();
                    } elseif (method_exists($container, 'getContainer')) {
                        $container = $container->getContainer();
                    } else {
                        // Try to find it through the livewire component
                        $livewire = $component->getLivewire();
                        $form = $livewire->getForm('form');

                        // Get the repeater from the form schema
                        $filterRepeater = $form->getComponent('data.filters');

                        break;
                    }
                }

                if (! $filterRepeater && $container instanceof FilterGroupRepeater) {
                    $filterRepeater = $container;
                }

                if (! $filterRepeater) {
                    return;
                }

                // Get the item's UUID from the component's state path
                $statePath = $component->getStatePath();
                preg_match('/filters\.([^.]+)\./', $statePath, $matches);
                $itemId = $matches[1] ?? null;

                if (! isset($matches[1])) {
                    return;
                }

                // Get the repeater's raw state
                $allFilters = $filterRepeater->getRawState();

                if (! isset($allFilters[$itemId])) {
                    return;
                }

                // Get the expressions for this specific filter group
                $expressions = $allFilters[$itemId]['data']['expressions'] ?? [];

                // Delete the condition and re-index
                unset($expressions[$conditionIndex]);
                $expressions = array_values($expressions);

                // Update the state
                $allFilters[$itemId]['data']['expressions'] = $expressions;

                // Use Filament's proper state management
                $filterRepeater->rawState($allFilters);
                $filterRepeater->callAfterStateUpdated();
            });
    }

    private function getFieldExpressionSchema(?string $model): array
    {
        return FieldFilterBuilder::getSchema($model);
    }

    private function getRelationshipExpressionSchema(?string $model): array
    {
        return RelationshipFilterBuilder::getSchema($model);
    }

    private function getAggregateExpressionSchema(?string $model): array
    {
        return AggregateFilterBuilder::getSchema($model);
    }

    private function getFieldExpressionSchemaForModal(string $model): array
    {
        return FieldFilterBuilder::getSchema($model);
    }

    private function getGroupHeading(mixed $state): string
    {
        if (! is_array($state) || ! isset($state['data']['expressions'])) {
            return __('data-lens::data-lens.filters.filter_group');
        }

        $count = count($state['data']['expressions']);
        if ($count === 0) {
            return __('data-lens::data-lens.filters.filter_group_no_conditions');
        }

        return __('data-lens::data-lens.filters.filter_group_with_conditions', ['count' => $count]);
    }

    private function getGroupDescription(mixed $state): string
    {
        if (! is_array($state) || ! isset($state['data']['expressions']) || empty($state['data']['expressions'])) {
            return '';
        }

        $logicOperator = $this->normalizeLogicOperator($state['data']['logic_operator'] ?? 'and');

        return __('data-lens::data-lens.filters.conditions_combined_by') . ': ' . strtoupper($logicOperator);
    }
}

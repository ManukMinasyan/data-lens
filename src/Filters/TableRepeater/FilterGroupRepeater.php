<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\TableRepeater;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Repeater;
use Filament\Support\Enums\Size;
use Illuminate\Support\Arr;

class FilterGroupRepeater extends Repeater
{
    protected string $view = 'data-lens::filters.filter-group-repeater';

    /**
     * @var array<Action | Closure>
     */
    protected array $labeledItemActions = [];

    /**
     * @var array<string, Action>
     */
    protected array $cachedLabeledItemActions = [];

    /**
     * @var array<string, Action>
     */
    protected array $conditionActions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $parentAfterStateHydrated = $this->afterStateHydrated;

        $this->afterStateHydrated(static function (FilterGroupRepeater $component, ?array $rawState) use ($parentAfterStateHydrated): void {
            if ($parentAfterStateHydrated instanceof Closure) {
                $component->evaluate($parentAfterStateHydrated, ['rawState' => $rawState]);
            }

            $state = $component->getRawState();

            if (is_array($state) && $state !== []) {
                $transformed = DataTransformer::transformForLivewire($state);
                $component->rawState($transformed);
            }
        });
    }

    public function clearCachedDefaultChildSchemas(): void
    {
        parent::clearCachedDefaultChildSchemas();

        foreach ($this->getChildComponents() as $component) {
            $component->clearCachedDefaultChildSchemas();
        }
    }

    /**
     * Register labeled item actions (will show with labels, not just icons)
     *
     * @param  array<Action | Closure>  $actions
     */
    public function labeledItemActions(array $actions): static
    {
        $this->labeledItemActions = $actions;

        return $this;
    }

    /**
     * Register condition actions for a specific item
     *
     * @param  array<string, Action>  $actions
     */
    public function registerConditionActions(array $actions): void
    {
        foreach ($actions as $name => $action) {
            $this->conditionActions[$name] = $action;
        }
    }

    /**
     * Clear condition actions (useful when rebuilding)
     */
    public function clearConditionActions(): void
    {
        $this->conditionActions = [];
    }

    /**
     * Override cacheActions to include labeled item actions and condition actions
     *
     * @return array<Action>
     */
    public function cacheActions(): array
    {
        // Call parent to get base actions
        $actions = parent::cacheActions();

        // Add labeled item actions with BUTTON_VIEW
        foreach ($this->labeledItemActions as $labeledItemAction) {
            foreach (Arr::wrap($this->evaluate($labeledItemAction)) as $action) {
                if ($action instanceof ActionGroup) {
                    // For ActionGroup, set its schema component and livewire references
                    $action->schemaComponent($this);
                    $action->livewire($this->getLivewire());

                    // Use a unique key for the group
                    $groupKey = 'group_' . spl_object_hash($action);
                    $actions[$groupKey] = $action;
                    $this->cachedLabeledItemActions[$groupKey] = $action;

                    // Register all flat actions from the group with prepareAction
                    foreach ($action->getFlatActions() as $flatAction) {
                        $preparedFlatAction = $this->prepareAction($flatAction);
                        $actions[$preparedFlatAction->getName()] = $preparedFlatAction;
                    }
                } else {
                    // Regular actions get prepared with BUTTON_VIEW
                    $preparedAction = $this->prepareAction(
                        $action
                            ->defaultColor('gray')
                            ->defaultSize(Size::Small)
                            ->defaultView(Action::BUTTON_VIEW), // Use BUTTON_VIEW to show labels
                    );
                    $actions[$preparedAction->getName()] = $preparedAction;
                    $this->cachedLabeledItemActions[$preparedAction->getName()] = $preparedAction;
                }
            }
        }

        // Add condition actions (edit/delete actions for individual conditions)
        foreach ($this->conditionActions as $action) {
            $preparedAction = $this->prepareAction($action);
            $actions[$preparedAction->getName()] = $preparedAction;
        }

        return $actions;
    }

    /**
     * Cache labeled item actions without forcing ICON_BUTTON_VIEW
     *
     * @return array<string, Action>
     */
    public function cacheLabeledItemActions(): array
    {
        // Ensure actions are cached
        if ($this->cachedLabeledItemActions === []) {
            $this->getActions(); // This will trigger cacheActions()
        }

        return $this->cachedLabeledItemActions;
    }

    /**
     * Get cached labeled item actions
     *
     * @return array<string, Action>
     */
    public function getCachedLabeledItemActions(): array
    {
        return $this->cacheLabeledItemActions();
    }

    /**
     * Check if there are any labeled item actions
     */
    public function hasLabeledItemActions(): bool
    {
        return filled($this->labeledItemActions);
    }
}

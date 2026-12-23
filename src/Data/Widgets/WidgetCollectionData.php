<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data\Widgets;

use Illuminate\Support\Collection;
use IteratorAggregate;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Traversable;

class WidgetCollectionData extends Data implements IteratorAggregate
{
    public function getIterator(): Traversable
    {
        return $this->widgets->getIterator();
    }

    /** @param DataCollection<WidgetData> $widgets */
    public function __construct(
        public DataCollection $widgets,
    ) {}

    public static function fromArray(array $widgets): self
    {
        $prepared = array_map([WidgetData::class, 'fromArray'], $widgets);

        return new self(
            widgets: WidgetData::collect($prepared, DataCollection::class)
        );
    }

    public function forPlacement(string $placement): Collection
    {
        return $this->filteredAndSorted(
            fn (WidgetData $widget): bool => $widget->placement === $placement
        );
    }

    public function active(): Collection
    {
        return $this->filteredAndSorted(
            fn (WidgetData $widget): bool => $widget->isActive
        );
    }

    private function filtered(callable $filter): Collection
    {
        return $this->widgets
            ->toCollection()
            ->filter($filter)
            ->values();
    }

    private function filteredAndSorted(callable $filter): Collection
    {
        return $this->filtered($filter)->sortBy('sortOrder', SORT_NUMERIC)->values();
    }

    public function addWidget(WidgetData $widget): self
    {
        $widgets = $this->widgets->toCollection();
        $widgets->push($widget);

        return $this->rebuildFromCollection($widgets);
    }

    public function removeWidget(string $widgetId): self
    {
        $filtered = $this->widgets
            ->toCollection()
            ->filter(fn (WidgetData $widget): bool => $widget->id !== $widgetId)
            ->values();

        return $this->rebuildFromCollection($filtered);
    }

    public function updateWidget(string $widgetId, WidgetData $updatedWidget): self
    {
        $updated = $this->widgets
            ->toCollection()
            ->map(fn (WidgetData $widget): WidgetData => $widget->id === $widgetId ? $updatedWidget : $widget);

        return $this->rebuildFromCollection($updated);
    }

    private function rebuildFromCollection(Collection $widgets): self
    {
        return new self(
            widgets: WidgetData::collect($widgets->toArray(), DataCollection::class)
        );
    }

    public function isEmpty(): bool
    {
        return $this->widgets->count() === 0;
    }

    public function count(): int
    {
        return $this->widgets->count();
    }
}

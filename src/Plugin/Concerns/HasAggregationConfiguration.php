<?php

declare(strict_types=1);

namespace Padmission\DataLens\Plugin\Concerns;

trait HasAggregationConfiguration
{
    protected ?bool $aggregateColumnsEnabled = null;

    protected ?bool $aggregateFiltersEnabled = null;

    public function aggregateColumnsEnabled(bool $enabled): static
    {
        $this->aggregateColumnsEnabled = $enabled;

        return $this;
    }

    public function aggregateFiltersEnabled(bool $enabled): static
    {
        $this->aggregateFiltersEnabled = $enabled;

        return $this;
    }

    public function getAggregateColumnsEnabled(): ?bool
    {
        return $this->aggregateColumnsEnabled;
    }

    public function getAggregateFiltersEnabled(): ?bool
    {
        return $this->aggregateFiltersEnabled;
    }
}

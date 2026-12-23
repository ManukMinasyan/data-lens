<?php

namespace Padmission\DataLens\Plugin\Concerns;

trait HasSchedulingConfiguration
{
    protected ?bool $schedulingEnabled = null;

    public function schedulingEnabled(bool $enabled = true): static
    {
        $this->schedulingEnabled = $enabled;

        return $this;
    }

    public function getSchedulingEnabled(): bool
    {
        return $this->schedulingEnabled ?? config('data-lens.scheduling.enabled', false);
    }
}

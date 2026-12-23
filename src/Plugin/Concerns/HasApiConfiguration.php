<?php

namespace Padmission\DataLens\Plugin\Concerns;

trait HasApiConfiguration
{
    protected ?bool $apiEnabled = null;

    public function apiEnabled(bool $enabled = true): static
    {
        $this->apiEnabled = $enabled;

        return $this;
    }

    public function getApiEnabled(): bool
    {
        return $this->apiEnabled ?? config('data-lens.api.enabled', false);
    }
}

<?php

declare(strict_types=1);

namespace Padmission\DataLens\Plugin\Concerns;

use Closure;

trait HasAccessControlConfiguration
{
    /** @var array<string, Closure> */
    protected array $accessControlCallbacks = [];

    public function authorizeUsing(string $ability, Closure $callback): static
    {
        $this->accessControlCallbacks[$ability] = $callback;

        return $this;
    }

    public function getAccessControlCallback(string $ability): ?Closure
    {
        return $this->accessControlCallbacks[$ability] ?? null;
    }
}

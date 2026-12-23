<?php

declare(strict_types=1);

namespace Padmission\DataLens\Concerns;

trait HasDataLensMorphTargets
{
    /**
     * Return the set of concrete target classes for each MorphTo on this model.
     *
     * Format: ['relationName' => [TargetClassA::class, TargetClassB::class]]
     */
    public static function dataLensMorphTargets(): array
    {
        return [];
    }
}

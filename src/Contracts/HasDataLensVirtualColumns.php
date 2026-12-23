<?php

declare(strict_types=1);

namespace Padmission\DataLens\Contracts;

use Padmission\DataLens\Data\VirtualColumnDefinition;

interface HasDataLensVirtualColumns
{
    /**
     * @return array<string, VirtualColumnDefinition>
     */
    public static function dataLensVirtualColumns(): array;
}

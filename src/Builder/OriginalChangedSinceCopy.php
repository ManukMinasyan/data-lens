<?php

declare(strict_types=1);

namespace Padmission\DataLens\Builder;

use RuntimeException;

class OriginalChangedSinceCopy extends RuntimeException
{
    public function __construct(string $name)
    {
        parent::__construct(__('data-lens::data-lens.builder.errors.original_changed', ['name' => $name]));
    }
}

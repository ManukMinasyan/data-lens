<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data\Filters;

use Illuminate\Support\Str;
use Spatie\LaravelData\Data;

abstract class FilterExpression extends Data
{
    public function __construct(
        public string $type,
        public ?string $id = null,
    ) {
        $this->id = $id ?? Str::uuid()->toString();
    }
}

<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data\Filters;

use Illuminate\Support\Str;
use Spatie\LaravelData\Data;

class FilterGroupData extends Data
{
    public function __construct(
        public string $type,
        public FilterGroupContentData $data,
        public ?string $id = null,
        public ?int $order = null,
    ) {
        $this->id = $id ?? Str::uuid()->toString();
    }
}

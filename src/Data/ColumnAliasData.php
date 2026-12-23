<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data;

use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapName(SnakeCaseMapper::class)]
class ColumnAliasData extends Data
{
    public function __construct(
        public ?string $alias = null,
        public bool $use_for_exports = false,
        public bool $use_for_schedules = false,
    ) {}
}

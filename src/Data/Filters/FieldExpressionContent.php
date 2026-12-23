<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data\Filters;

use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapName(SnakeCaseMapper::class)]
class FieldExpressionContent extends Data
{
    public function __construct(
        public ?string $label = null,
        public ?string $field = null,
        public ?string $operator = null,
        public mixed $value = null,
        public mixed $valueStart = null,
        public mixed $valueEnd = null,
        public mixed $dateValue = null,
        public mixed $dateValueStart = null,
        public mixed $dateValueEnd = null,
        public ?string $dateUnit = null,
        public ?string $valueSource = null,
        public ?string $valueField = null,
        public ?string $valueDynamic = null,
        public array $settings = [],
    ) {}
}

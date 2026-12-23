<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data;

use Padmission\DataLens\Enums\FallbackSourceType;
use Padmission\DataLens\Services\ModelService;
use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Casts\EnumCast;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapName(SnakeCaseMapper::class)]
class FallbackSourceData extends Data
{
    public function __construct(
        #[WithCast(EnumCast::class)]
        public FallbackSourceType $type = FallbackSourceType::COLUMN,
        public ?string $field = null,
        public ?string $relationship = null,
        public ?string $literal = null,
    ) {}

    public function isLiteral(): bool
    {
        return $this->type === FallbackSourceType::LITERAL;
    }

    public function isCustomField(): bool
    {
        if ($this->isLiteral()) {
            return false;
        }

        return $this->field !== null && ModelService::isCustomField($this->field);
    }
}

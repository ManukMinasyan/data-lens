<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data;

use Padmission\DataLens\Enums\LogicOperator;
use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Casts\EnumCast;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapName(SnakeCaseMapper::class)]
class FilterSettingsData extends Data
{
    public function __construct(
        #[WithCast(EnumCast::class)]
        public LogicOperator $globalLogicOperator = LogicOperator::OR,
    ) {}
}

<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data;

use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapName(SnakeCaseMapper::class)]
class SettingsData extends Data
{
    public function __construct(
        public FilterSettingsData $filters,
        public ?ApiSettingsData $api = null
    ) {}
}

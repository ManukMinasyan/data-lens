<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapName(SnakeCaseMapper::class)]
class FallbackDefinition extends Data
{
    /** @param DataCollection<int, FallbackSourceData> $sources */
    public function __construct(
        #[DataCollectionOf(FallbackSourceData::class)]
        public DataCollection $sources,
        public bool $treatBlankAsMissing = true,
    ) {}

    public function hasSources(): bool
    {
        return $this->sources->count() > 0;
    }
}

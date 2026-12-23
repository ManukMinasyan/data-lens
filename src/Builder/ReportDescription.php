<?php

declare(strict_types=1);

namespace Padmission\DataLens\Builder;

use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapName(SnakeCaseMapper::class)]
class ReportDescription extends Data
{
    /**
     * @param  array<string, string>  $columnLabels  column full name to label, in column order
     * @param  array<int, array<string, mixed>>  $sampleRows  keyed by column full name
     */
    public function __construct(
        public string $definitionText,
        public int $rowCount,
        public array $columnLabels,
        public array $sampleRows,
    ) {}
}

<?php

declare(strict_types=1);

namespace Padmission\DataLens\Builder;

use Padmission\DataLens\Models\CustomReport;
use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapName(SnakeCaseMapper::class)]
class ReportChangeResult extends Data
{
    /**
     * @param  array<int|string, mixed>  $changeSummary
     */
    public function __construct(
        public CustomReport $report,
        public int $revisionId,
        public array $changeSummary,
        public int $rowCount,
    ) {}
}

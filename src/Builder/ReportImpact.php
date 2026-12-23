<?php

declare(strict_types=1);

namespace Padmission\DataLens\Builder;

use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapName(SnakeCaseMapper::class)]
class ReportImpact extends Data
{
    public function __construct(
        public int $sharedUsers,
        public int $schedules,
        public int $summaries,
        public int $dashboardWidgets,
        public bool $apiEnabled,
    ) {}

    public function affectsOthers(): bool
    {
        return $this->sharedUsers > 0
            || $this->schedules > 0
            || $this->dashboardWidgets > 0
            || $this->apiEnabled;
    }
}

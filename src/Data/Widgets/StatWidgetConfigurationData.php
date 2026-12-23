<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data\Widgets;

use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapName(SnakeCaseMapper::class)]
class StatWidgetConfigurationData extends Data
{
    /** @param DataCollection<StatConfigurationData> $stats */
    public function __construct(
        #[Required]
        public DataCollection $stats,
        public string $columnSpan = '2',
        public ?int $refreshInterval = null,
        public bool $showIcons = true,
        public bool $showDescriptions = true,
        public bool $showCharts = false,
        public string $layout = 'horizontal', // horizontal, vertical, grid
        public array $customOptions = [],
        public bool $showGroupedRowsAsStats = false,
        public ?string $groupingLabelColumn = null,
        public ?string $valueAggregationId = null,
    ) {}

    public static function defaults(): self
    {
        return new self(
            stats: StatConfigurationData::collect([], DataCollection::class),
        );
    }

    public function getColumnSpanValue(): string | int
    {
        return match ($this->columnSpan) {
            '1' => 3,     // Quarter width - 3/12 columns
            '2' => 6,     // Half width - 6/12 columns
            '3' => 9,     // Three quarter width - 9/12 columns
            'full' => 12, // Full width - 12/12 columns
            default => (int) $this->columnSpan,
        };
    }

    public function hasStats(): bool
    {
        return $this->stats->count() > 0;
    }

    public function isGroupedRowsMode(): bool
    {
        return $this->showGroupedRowsAsStats
            && $this->groupingLabelColumn !== null
            && $this->valueAggregationId !== null;
    }
}

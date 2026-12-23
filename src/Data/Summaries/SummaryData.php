<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data\Summaries;

use Padmission\DataLens\Data\Widgets\WidgetCollectionData;
use Padmission\DataLens\Models\CustomReportSummary;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Data;

class SummaryData extends Data
{
    public function __construct(
        #[Required]
        public string $name,
        #[Required]
        public SummaryConfigurationData $configuration,
        public WidgetCollectionData $widgets,
        public bool $cacheEnabled = true,
        public ?string $cachedAt = null,
        public array $cachedData = [],
    ) {}

    public static function fromModel(CustomReportSummary $summary): self
    {
        return new self(
            name: $summary->name,
            configuration: SummaryConfigurationData::from($summary->configuration ?? []),
            widgets: WidgetCollectionData::fromArray($summary->widget_configurations ?? []),
            cacheEnabled: $summary->cache_enabled ?? true,
            cachedAt: $summary->cached_at?->toISOString(),
            cachedData: $summary->cached_data ?? [],
        );
    }

    public function shouldUseCache(): bool
    {
        if (! $this->cacheEnabled) {
            return false;
        }

        if (in_array($this->cachedAt, [null, '', '0'], true)) {
            return false;
        }

        $cacheTtl = $this->configuration->processingHints->cacheTtl;

        return now()->parse($this->cachedAt)->addSeconds($cacheTtl)->isFuture();
    }

    /**
     * Get configured cache TTL in seconds
     */
    public function getCacheTtl(): int
    {
        return $this->configuration->processingHints->cacheTtl;
    }

    /**
     * Get human-readable cache duration
     */
    public function getFormattedCacheDuration(): string
    {
        return $this->configuration->processingHints->getFormattedDuration();
    }

    /**
     * Check if cache has expired
     */
    public function isCacheExpired(): bool
    {
        if (in_array($this->cachedAt, [null, '', '0'], true)) {
            return true;
        }

        $cacheTtl = $this->configuration->processingHints->cacheTtl;

        return now()->parse($this->cachedAt)->addSeconds($cacheTtl)->isPast();
    }
}

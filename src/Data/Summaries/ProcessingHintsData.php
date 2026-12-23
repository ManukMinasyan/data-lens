<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data\Summaries;

use Spatie\LaravelData\Attributes\Validation\Between;
use Spatie\LaravelData\Data;

class ProcessingHintsData extends Data
{
    public function __construct(
        #[Between(60, 604800)] // 1 minute to 7 days
        public int $cacheTtl = 3600, // 1 hour default
        public bool $eagerLoadRelationships = true,
        public ?int $maxRecords = null,
        public array $optimizationHints = [],
    ) {}

    public static function defaults(): self
    {
        return new self;
    }

    /**
     * Get human-readable cache duration format
     */
    public function getFormattedDuration(): string
    {
        return match (true) {
            $this->cacheTtl < 3600 => (function (): string {
                $value = (int) floor($this->cacheTtl / 60);
                $unit = $value === 1 ? 'minute' : 'minutes';

                return "$value $unit";
            })(),
            $this->cacheTtl < 86400 => (function (): string {
                $value = (int) floor($this->cacheTtl / 3600);
                $unit = $value === 1 ? 'hour' : 'hours';

                return "$value $unit";
            })(),
            default => (function (): string {
                $value = (int) floor($this->cacheTtl / 86400);
                $unit = $value === 1 ? 'day' : 'days';

                return "$value $unit";
            })(),
        };
    }

    /**
     * Predefined cache duration options for UI
     */
    public static function getCacheDurationOptions(): array
    {
        return [
            300 => '5 minutes',
            900 => '15 minutes',
            1800 => '30 minutes',
            3600 => '1 hour',
            7200 => '2 hours',
            21600 => '6 hours',
            43200 => '12 hours',
            86400 => '1 day',
            259200 => '3 days',
            604800 => '7 days',
            'custom' => 'Custom duration',
        ];
    }

    /**
     * Smart cache duration suggestion based on query complexity
     */
    public static function suggestDuration(int $complexityScore): int
    {
        return match (true) {
            $complexityScore <= 2 => 900,    // Simple: 15 minutes
            $complexityScore <= 5 => 3600,   // Moderate: 1 hour
            $complexityScore <= 8 => 21600,  // Complex: 6 hours
            default => 86400,               // Very complex: 1 day
        };
    }

    /**
     * Convert minutes to seconds
     */
    public static function minutesToSeconds(int $minutes): int
    {
        return $minutes * 60;
    }

    /**
     * Convert seconds to minutes (rounded up)
     */
    public static function secondsToMinutes(int $seconds): int
    {
        return (int) ceil($seconds / 60);
    }

    /**
     * Validate custom duration in minutes
     */
    public static function validateCustomMinutes(int $minutes): bool
    {
        $seconds = self::minutesToSeconds($minutes);

        return $seconds >= 60 && $seconds <= 604800;
    }
}

<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data\Summaries;

use Illuminate\Support\Number;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Support\Utils;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Data;

class AggregationData extends Data
{
    public function __construct(
        #[Required]
        public string $id,
        #[Required]
        public string $sourceColumn,
        #[Required]
        public string $function,
        #[Required]
        public string $label,
        public bool $isReaggregation = false,
        public ?string $specialHandling = null,
        public ?string $sourceColumnType = null,
    ) {}

    public function detectFormat(): string
    {
        $function = strtolower($this->function);

        // Count operations always return integers regardless of source column type
        if (in_array($function, ['count', 'count_distinct'])) {
            return 'integer';
        }

        // Use sourceColumnType if available (preferred)
        if ($this->sourceColumnType !== null) {
            return match ($this->sourceColumnType) {
                ColumnType::MONEY->value => 'money',
                ColumnType::BOOLEAN->value => 'number',
                ColumnType::DATE->value, ColumnType::DATE_TIME->value => 'number',
                default => match ($function) {
                    'avg' => 'decimal',
                    default => 'number',
                },
            };
        }

        // Fallback to function-based detection
        return match ($function) {
            'avg' => 'decimal',
            default => 'number',
        };
    }

    public function getDisplayValue($value): string
    {
        if ($value === null) {
            return '-';
        }

        $format = $this->detectFormat();

        return match ($format) {
            'money' => Number::currency($value, Utils::getCurrentCurrency()),
            'percentage' => number_format((float) $value * 100, 1) . '%',
            'decimal' => number_format((float) $value, 2),
            'integer' => number_format((int) $value),
            default => is_numeric($value) ? number_format((float) $value) : (string) $value,
        };
    }
}

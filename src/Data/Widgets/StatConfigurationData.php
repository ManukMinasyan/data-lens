<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data\Widgets;

use Padmission\DataLens\Enums\ColumnType;
use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapName(SnakeCaseMapper::class)]
class StatConfigurationData extends Data
{
    public function __construct(
        #[Required]
        public string $id,
        #[Required]
        public string $label,
        #[Required]
        public string $sourceColumn,
        #[Required]
        public string $aggregationFunction,
        public ?string $icon = null,
        public ?string $description = null,
        public ?string $descriptionIcon = null,
        public ColumnType $displayType = ColumnType::NUMBER,
        public array $formatOptions = [],
        public bool $isActive = true,
        public int $sortOrder = 0,
    ) {}

    public static function defaults(): self
    {
        return new self(
            id: uniqid('stat_'),
            label: 'Custom Stat',
            sourceColumn: '',
            aggregationFunction: 'count',
        );
    }

    public function getDisplayValue($value): string
    {
        if ($value === null) {
            return __('data-lens::data-lens.widgets.no_data_placeholder');
        }

        return match ($this->displayType) {
            ColumnType::MONEY => '$' . number_format((float) $value, 2),
            ColumnType::NUMBER => number_format((float) $value),
            ColumnType::TEXT => (string) $value,
            default => is_numeric($value) ? number_format((float) $value) : (string) $value,
        };
    }

    public function getAvailableFunctions(): array
    {
        return [
            'sum' => 'Sum',
            'avg' => 'Average',
            'count' => 'Count',
            'count_distinct' => 'Count Distinct',
            'min' => 'Minimum',
            'max' => 'Maximum',
        ];
    }
}

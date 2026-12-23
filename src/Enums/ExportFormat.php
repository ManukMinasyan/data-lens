<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

use Filament\Support\Contracts\HasLabel;

enum ExportFormat: string implements HasLabel
{
    case CSV = 'csv';
    case EXCEL = 'xlsx';

    /**
     * Get the human-readable label for this format
     */
    public function getLabel(): ?string
    {
        return match ($this) {
            self::CSV => __('data-lens::data-lens.enums.export_format.csv'),
            self::EXCEL => __('data-lens::data-lens.enums.export_format.excel'),
        };
    }

    /**
     * Get all formats as an associative array for select options
     */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $format): array => [$format->value => $format->getLabel()])
            ->toArray();
    }
}

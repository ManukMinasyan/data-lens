<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

use Filament\Support\Contracts\HasLabel;

enum ColumnClassification: string implements HasLabel
{
    case SIMPLE = 'simple';
    case AGGREGATE = 'aggregate';
    case CALCULATED = 'calculated';
    case FALLBACK = 'fallback';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::SIMPLE => __('data-lens::data-lens.enums.column_classification.simple'),
            self::AGGREGATE => __('data-lens::data-lens.enums.column_classification.aggregate'),
            self::CALCULATED => __('data-lens::data-lens.enums.column_classification.calculated'),
            self::FALLBACK => __('data-lens::data-lens.enums.column_classification.fallback'),
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::SIMPLE => __('data-lens::data-lens.enums.column_classification.simple_description'),
            self::AGGREGATE => __('data-lens::data-lens.enums.column_classification.aggregate_description'),
            self::CALCULATED => __('data-lens::data-lens.enums.column_classification.calculated_description'),
            self::FALLBACK => __('data-lens::data-lens.enums.column_classification.fallback_description'),
        };
    }
}

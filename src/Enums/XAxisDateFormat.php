<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

enum XAxisDateFormat: string
{
    case AUTO = 'auto';
    case MONTH_YEAR_SHORT = 'M Y';
    case MONTH_YEAR_NUMERIC = 'm/Y';
    case YEAR_MONTH_NUMERIC = 'Y-m';
    case FULL_DATE = 'M j, Y';
    case SHORT_DATE = 'm/d/Y';
    case ISO_DATE = 'Y-m-d';
    case DAY_MONTH_SHORT = 'M j';
    case QUARTER_YEAR = 'Q Y';
    case CUSTOM = 'custom';

    public function label(): string
    {
        return match ($this) {
            self::AUTO => __('data-lens::data-lens.enums.x_axis_date_format.auto'),
            self::MONTH_YEAR_SHORT => __('data-lens::data-lens.enums.x_axis_date_format.month_year_short'),
            self::MONTH_YEAR_NUMERIC => __('data-lens::data-lens.enums.x_axis_date_format.month_year_numeric'),
            self::YEAR_MONTH_NUMERIC => __('data-lens::data-lens.enums.x_axis_date_format.year_month_numeric'),
            self::FULL_DATE => __('data-lens::data-lens.enums.x_axis_date_format.full_date'),
            self::SHORT_DATE => __('data-lens::data-lens.enums.x_axis_date_format.short_date'),
            self::ISO_DATE => __('data-lens::data-lens.enums.x_axis_date_format.iso_date'),
            self::DAY_MONTH_SHORT => __('data-lens::data-lens.enums.x_axis_date_format.day_month_short'),
            self::QUARTER_YEAR => __('data-lens::data-lens.enums.x_axis_date_format.quarter_year'),
            self::CUSTOM => __('data-lens::data-lens.enums.x_axis_date_format.custom'),
        };
    }

    public function example(): string
    {
        return match ($this) {
            self::AUTO => 'Jan 2024',
            self::MONTH_YEAR_SHORT => 'Jan 2024',
            self::MONTH_YEAR_NUMERIC => '01/2024',
            self::YEAR_MONTH_NUMERIC => '2024-01',
            self::FULL_DATE => 'Jan 15, 2024',
            self::SHORT_DATE => '01/15/2024',
            self::ISO_DATE => '2024-01-15',
            self::DAY_MONTH_SHORT => 'Jan 15',
            self::QUARTER_YEAR => 'Q1 2024',
            self::CUSTOM => 'Custom...',
        };
    }

    public function phpFormat(): ?string
    {
        return match ($this) {
            self::AUTO => null,
            self::CUSTOM => null,
            default => $this->value,
        };
    }

    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $format): array => [
            $format->value => $format->label() . ' (' . $format->example() . ')',
        ])->toArray();
    }
}

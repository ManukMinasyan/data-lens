<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

enum DateTimeUnit: string
{
    case DAYS = 'days';
    case WEEKS = 'weeks';
    case MONTHS = 'months';
    case QUARTERS = 'quarters';
    case YEARS = 'years';

    public function label(): string
    {
        return match ($this) {
            self::DAYS => __('data-lens::data-lens.filters.date_units.days'),
            self::WEEKS => __('data-lens::data-lens.filters.date_units.weeks'),
            self::MONTHS => __('data-lens::data-lens.filters.date_units.months'),
            self::QUARTERS => __('data-lens::data-lens.filters.date_units.quarters'),
            self::YEARS => __('data-lens::data-lens.filters.date_units.years'),
        };
    }

    public function singularLabel(): string
    {
        return match ($this) {
            self::DAYS => __('data-lens::data-lens.filters.date_units.day'),
            self::WEEKS => __('data-lens::data-lens.filters.date_units.week'),
            self::MONTHS => __('data-lens::data-lens.filters.date_units.month'),
            self::QUARTERS => __('data-lens::data-lens.filters.date_units.quarter'),
            self::YEARS => __('data-lens::data-lens.filters.date_units.year'),
        };
    }

    public function toSqlIntervalUnit(): string
    {
        return match ($this) {
            self::DAYS => 'DAY',
            self::WEEKS => 'WEEK',
            self::MONTHS => 'MONTH',
            self::QUARTERS => 'QUARTER',
            self::YEARS => 'YEAR',
        };
    }
}

<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

enum YAxisFormat: string
{
    case NUMBER = 'number';
    case NUMBER_THOUSANDS = 'number_thousands';
    case NUMBER_MILLIONS = 'number_millions';
    case MONEY_FULL = 'money_full';
    case MONEY_THOUSANDS = 'money_thousands';
    case MONEY_MILLIONS = 'money_millions';
    case PERCENTAGE = 'percentage';

    public function label(): string
    {
        return match ($this) {
            self::NUMBER => __('data-lens::data-lens.enums.y_axis_format.number'),
            self::NUMBER_THOUSANDS => __('data-lens::data-lens.enums.y_axis_format.number_thousands'),
            self::NUMBER_MILLIONS => __('data-lens::data-lens.enums.y_axis_format.number_millions'),
            self::MONEY_FULL => __('data-lens::data-lens.enums.y_axis_format.money_full'),
            self::MONEY_THOUSANDS => __('data-lens::data-lens.enums.y_axis_format.money_thousands'),
            self::MONEY_MILLIONS => __('data-lens::data-lens.enums.y_axis_format.money_millions'),
            self::PERCENTAGE => __('data-lens::data-lens.enums.y_axis_format.percentage'),
        };
    }

    public function example(): string
    {
        return match ($this) {
            self::NUMBER => '150,000',
            self::NUMBER_THOUSANDS => '150k',
            self::NUMBER_MILLIONS => '1.5M',
            self::MONEY_FULL => '$150,000',
            self::MONEY_THOUSANDS => '$150k',
            self::MONEY_MILLIONS => '$1.5M',
            self::PERCENTAGE => '75%',
        };
    }

    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $format): array => [
            $format->value => $format->label() . ' (' . $format->example() . ')',
        ])->toArray();
    }
}

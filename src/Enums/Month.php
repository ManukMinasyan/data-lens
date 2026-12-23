<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

use Filament\Support\Contracts\HasLabel;

enum Month: int implements HasLabel
{
    case JANUARY = 1;
    case FEBRUARY = 2;
    case MARCH = 3;
    case APRIL = 4;
    case MAY = 5;
    case JUNE = 6;
    case JULY = 7;
    case AUGUST = 8;
    case SEPTEMBER = 9;
    case OCTOBER = 10;
    case NOVEMBER = 11;
    case DECEMBER = 12;

    /**
     * Get a human-readable label for the month
     */
    public function getLabel(): ?string
    {
        return match ($this) {
            self::JANUARY => __('data-lens::data-lens.enums.month.january'),
            self::FEBRUARY => __('data-lens::data-lens.enums.month.february'),
            self::MARCH => __('data-lens::data-lens.enums.month.march'),
            self::APRIL => __('data-lens::data-lens.enums.month.april'),
            self::MAY => __('data-lens::data-lens.enums.month.may'),
            self::JUNE => __('data-lens::data-lens.enums.month.june'),
            self::JULY => __('data-lens::data-lens.enums.month.july'),
            self::AUGUST => __('data-lens::data-lens.enums.month.august'),
            self::SEPTEMBER => __('data-lens::data-lens.enums.month.september'),
            self::OCTOBER => __('data-lens::data-lens.enums.month.october'),
            self::NOVEMBER => __('data-lens::data-lens.enums.month.november'),
            self::DECEMBER => __('data-lens::data-lens.enums.month.december'),
        };
    }

    /**
     * Get all months as options for select fields
     *
     * @return array<int, string>
     */
    public static function options(): array
    {
        return [
            self::JANUARY->value => self::JANUARY->getLabel(),
            self::FEBRUARY->value => self::FEBRUARY->getLabel(),
            self::MARCH->value => self::MARCH->getLabel(),
            self::APRIL->value => self::APRIL->getLabel(),
            self::MAY->value => self::MAY->getLabel(),
            self::JUNE->value => self::JUNE->getLabel(),
            self::JULY->value => self::JULY->getLabel(),
            self::AUGUST->value => self::AUGUST->getLabel(),
            self::SEPTEMBER->value => self::SEPTEMBER->getLabel(),
            self::OCTOBER->value => self::OCTOBER->getLabel(),
            self::NOVEMBER->value => self::NOVEMBER->getLabel(),
            self::DECEMBER->value => self::DECEMBER->getLabel(),
        ];
    }
}

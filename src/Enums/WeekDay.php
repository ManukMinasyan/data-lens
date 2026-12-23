<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

use Filament\Support\Contracts\HasLabel;

enum WeekDay: string implements HasLabel
{
    case MONDAY = 'MO';
    case TUESDAY = 'TU';
    case WEDNESDAY = 'WE';
    case THURSDAY = 'TH';
    case FRIDAY = 'FR';
    case SATURDAY = 'SA';
    case SUNDAY = 'SU';

    /**
     * Get a human-readable label for the weekday
     */
    public function getLabel(): ?string
    {
        return match ($this) {
            self::MONDAY => __('data-lens::data-lens.enums.weekday.monday'),
            self::TUESDAY => __('data-lens::data-lens.enums.weekday.tuesday'),
            self::WEDNESDAY => __('data-lens::data-lens.enums.weekday.wednesday'),
            self::THURSDAY => __('data-lens::data-lens.enums.weekday.thursday'),
            self::FRIDAY => __('data-lens::data-lens.enums.weekday.friday'),
            self::SATURDAY => __('data-lens::data-lens.enums.weekday.saturday'),
            self::SUNDAY => __('data-lens::data-lens.enums.weekday.sunday'),
        };
    }

    /**
     * Get all weekdays as options for select fields
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::MONDAY->value => self::MONDAY->getLabel(),
            self::TUESDAY->value => self::TUESDAY->getLabel(),
            self::WEDNESDAY->value => self::WEDNESDAY->getLabel(),
            self::THURSDAY->value => self::THURSDAY->getLabel(),
            self::FRIDAY->value => self::FRIDAY->getLabel(),
            self::SATURDAY->value => self::SATURDAY->getLabel(),
            self::SUNDAY->value => self::SUNDAY->getLabel(),
        ];
    }

    /**
     * Get all weekdays (Monday-Friday) as an array of values
     */
    public static function weekdays(): array
    {
        return [
            self::MONDAY->value,
            self::TUESDAY->value,
            self::WEDNESDAY->value,
            self::THURSDAY->value,
            self::FRIDAY->value,
        ];
    }
}

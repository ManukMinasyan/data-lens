<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

use Filament\Support\Contracts\HasLabel;

enum RecurrenceFrequency: string implements HasLabel
{
    case DAILY = 'DAILY';
    case WEEKLY = 'WEEKLY';
    case MONTHLY = 'MONTHLY';
    case YEARLY = 'YEARLY';

    /**
     * Get a human-readable label for the frequency
     */
    public function getLabel(): ?string
    {
        return match ($this) {
            self::DAILY => __('data-lens::data-lens.enums.recurrence_frequency.daily'),
            self::WEEKLY => __('data-lens::data-lens.enums.recurrence_frequency.weekly'),
            self::MONTHLY => __('data-lens::data-lens.enums.recurrence_frequency.monthly'),
            self::YEARLY => __('data-lens::data-lens.enums.recurrence_frequency.yearly'),
        };
    }

    /**
     * Get all frequencies as options for select fields
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::DAILY->value => self::DAILY->getLabel(),
            self::WEEKLY->value => self::WEEKLY->getLabel(),
            self::MONTHLY->value => self::MONTHLY->getLabel(),
            self::YEARLY->value => self::YEARLY->getLabel(),
        ];
    }

    public function description(): string
    {
        return match ($this) {
            self::DAILY => __('data-lens::data-lens.enums.recurrence_frequency.daily_description'),
            self::WEEKLY => __('data-lens::data-lens.enums.recurrence_frequency.weekly_description'),
            self::MONTHLY => __('data-lens::data-lens.enums.recurrence_frequency.monthly_description'),
            self::YEARLY => __('data-lens::data-lens.enums.recurrence_frequency.yearly_description'),
        };
    }
}

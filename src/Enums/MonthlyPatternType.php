<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

enum MonthlyPatternType: string
{
    case DATE = 'date';
    case DAY = 'day';

    /**
     * Get the human-readable label for this pattern type
     */
    public function label(): string
    {
        return match ($this) {
            self::DATE => 'Day of month (e.g., 1st, 15th)',
            self::DAY => 'Day position (e.g., First Monday)',
        };
    }
}

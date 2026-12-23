<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

enum DayPosition: int
{
    case FIRST = 1;
    case SECOND = 2;
    case THIRD = 3;
    case FOURTH = 4;
    case LAST = -1;

    /**
     * Get the human-readable label for this position
     */
    public function label(): string
    {
        return match ($this) {
            self::FIRST => 'First',
            self::SECOND => 'Second',
            self::THIRD => 'Third',
            self::FOURTH => 'Fourth',
            self::LAST => 'Last',
        };
    }
}

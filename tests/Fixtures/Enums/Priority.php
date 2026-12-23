<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Fixtures\Enums;

use Filament\Support\Contracts\HasLabel;

enum Priority: int implements HasLabel
{
    case Low = 1;
    case Normal = 2;
    case High = 3;

    public function getLabel(): ?string
    {
        return match ($this) {
            self::Low => 'Low',
            self::Normal => 'Normal',
            self::High => 'High',
        };
    }
}

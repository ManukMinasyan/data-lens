<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

use Filament\Support\Contracts\HasLabel;

enum FallbackSourceType: string implements HasLabel
{
    case COLUMN = 'column';
    case LITERAL = 'literal';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::COLUMN => __('data-lens::data-lens.enums.fallback_source_type.column'),
            self::LITERAL => __('data-lens::data-lens.enums.fallback_source_type.literal'),
        };
    }
}

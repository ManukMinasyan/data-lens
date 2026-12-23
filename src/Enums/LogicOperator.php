<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

use Filament\Support\Contracts\HasLabel;

enum LogicOperator: string implements HasLabel
{
    case AND = 'and';
    case OR = 'or';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::AND => __('data-lens::data-lens.enums.logic_operator.and'),
            self::OR => __('data-lens::data-lens.enums.logic_operator.or'),
        };
    }
}

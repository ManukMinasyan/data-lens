<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

use Filament\Support\Contracts\HasLabel;

enum CalculatedFieldOperation: string implements HasLabel
{
    case ADD = '+';
    case SUBTRACT = '-';
    case MULTIPLY = '*';
    case DIVIDE = '/';
    case MODULO = '%';
    case DATE_ADD = 'date_add';
    case DATE_SUBTRACT = 'date_subtract';
    case DATE_DIFF = 'date_diff';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::ADD => __('data-lens::data-lens.enums.calculated_field_operation.add'),
            self::SUBTRACT => __('data-lens::data-lens.enums.calculated_field_operation.subtract'),
            self::MULTIPLY => __('data-lens::data-lens.enums.calculated_field_operation.multiply'),
            self::DIVIDE => __('data-lens::data-lens.enums.calculated_field_operation.divide'),
            self::MODULO => __('data-lens::data-lens.enums.calculated_field_operation.modulo'),
            self::DATE_ADD => __('data-lens::data-lens.enums.calculated_field_operation.date_add'),
            self::DATE_SUBTRACT => __('data-lens::data-lens.enums.calculated_field_operation.date_subtract'),
            self::DATE_DIFF => __('data-lens::data-lens.enums.calculated_field_operation.date_diff'),
        };
    }

    public function getSymbol(): string
    {
        return match ($this) {
            self::DATE_ADD => '+d',
            self::DATE_SUBTRACT => '-d',
            self::DATE_DIFF => 'Δd',
            default => $this->value,
        };
    }

    public function getPrecedence(): int
    {
        return match ($this) {
            self::MULTIPLY, self::DIVIDE, self::MODULO => 2,
            self::ADD, self::SUBTRACT => 1,
            self::DATE_ADD, self::DATE_SUBTRACT, self::DATE_DIFF => 0,
        };
    }

    public function isDateOperation(): bool
    {
        return match ($this) {
            self::DATE_ADD, self::DATE_SUBTRACT, self::DATE_DIFF => true,
            default => false,
        };
    }
}

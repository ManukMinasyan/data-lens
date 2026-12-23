<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

use Filament\Support\Contracts\HasLabel;

enum ColumnType: string implements HasLabel
{
    case TEXT = 'text';
    case BADGE = 'badge';
    case NUMBER = 'number';
    case DATE = 'date';
    case DATE_TIME = 'datetime';
    case MONEY = 'money';
    case BOOLEAN = 'boolean';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::TEXT => __('data-lens::data-lens.enums.column_type.text'),
            self::BADGE => __('data-lens::data-lens.enums.column_type.badge'),
            self::NUMBER => __('data-lens::data-lens.enums.column_type.number'),
            self::DATE => __('data-lens::data-lens.enums.column_type.date'),
            self::DATE_TIME => __('data-lens::data-lens.enums.column_type.datetime'),
            self::MONEY => __('data-lens::data-lens.enums.column_type.money'),
            self::BOOLEAN => __('data-lens::data-lens.enums.column_type.boolean'),
        };
    }
}

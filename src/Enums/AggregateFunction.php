<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

use Filament\Support\Contracts\HasLabel;

enum AggregateFunction: string implements HasLabel
{
    case SUM = 'sum';
    case AVG = 'avg';
    case MIN = 'min';
    case MAX = 'max';
    case COUNT = 'count';
    case COUNT_DISTINCT = 'count_distinct';
    case CONCATENATE = 'concatenate';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::SUM => __('data-lens::data-lens.enums.aggregate_function.sum'),
            self::AVG => __('data-lens::data-lens.enums.aggregate_function.avg'),
            self::MIN => __('data-lens::data-lens.enums.aggregate_function.min'),
            self::MAX => __('data-lens::data-lens.enums.aggregate_function.max'),
            self::COUNT => __('data-lens::data-lens.enums.aggregate_function.count'),
            self::COUNT_DISTINCT => __('data-lens::data-lens.enums.aggregate_function.count_distinct'),
            self::CONCATENATE => __('data-lens::data-lens.enums.aggregate_function.concatenate'),
        };
    }
}

<?php

declare(strict_types=1);

namespace Padmission\DataLens\Enums;

enum XAxisType: string
{
    case AUTO = 'auto';
    case CATEGORY = 'category';
    case TIME = 'time';
    case LINEAR = 'linear';

    public function label(): string
    {
        return match ($this) {
            self::AUTO => __('data-lens::data-lens.enums.x_axis_type.auto'),
            self::CATEGORY => __('data-lens::data-lens.enums.x_axis_type.category'),
            self::TIME => __('data-lens::data-lens.enums.x_axis_type.time'),
            self::LINEAR => __('data-lens::data-lens.enums.x_axis_type.linear'),
        };
    }

    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $type): array => [
            $type->value => $type->label(),
        ])->toArray();
    }
}

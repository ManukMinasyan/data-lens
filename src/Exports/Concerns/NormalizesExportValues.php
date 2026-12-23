<?php

declare(strict_types=1);

namespace Padmission\DataLens\Exports\Concerns;

use BackedEnum;
use UnitEnum;

trait NormalizesExportValues
{
    private function normalizeValue(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if (is_bool($value)) {
            return $value ? __('data-lens::data-lens.yes') : __('data-lens::data-lens.no');
        }

        return $value;
    }
}

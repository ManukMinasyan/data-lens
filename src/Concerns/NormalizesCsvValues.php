<?php

declare(strict_types=1);

namespace Padmission\DataLens\Concerns;

use BackedEnum;
use DateTimeInterface;
use UnitEnum;

trait NormalizesCsvValues
{
    protected function normalizeForCsv(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? __('data-lens::data-lens.yes') : __('data-lens::data-lens.no');
        }

        if (is_array($value)) {
            return implode(', ', array_map($this->normalizeForCsv(...), $value));
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if ($value instanceof BackedEnum) {
            if (is_int($value->value)) {
                return (string) $value->value;
            }

            return $this->sanitizeForCsvInjection($value->value);
        }

        if ($value instanceof UnitEnum) {
            return $this->sanitizeForCsvInjection($value->name);
        }

        $stringValue = (string) $value;

        return $this->sanitizeForCsvInjection($stringValue);
    }

    protected function sanitizeForCsvInjection(string $value): string
    {
        if ($value === '') {
            return $value;
        }

        // No /u flag: it makes preg_match fail on invalid UTF-8, letting a formula cell through unprefixed.
        if (preg_match('/^\s*[=+\-@\t\r\n]/', $value)) {
            return "'" . $value;
        }

        return $value;
    }
}

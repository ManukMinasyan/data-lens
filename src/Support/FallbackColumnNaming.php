<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Illuminate\Support\Str;
use Padmission\DataLens\Data\ColumnAliasData;
use Padmission\DataLens\Data\ColumnData;

/**
 * Single source of truth for a fallback column's SQL alias.
 *
 * The query modifier selects under this name and the table column reads and
 * sorts by it, so the two must never drift.
 */
class FallbackColumnNaming
{
    public static function alias(ColumnData $columnData): string
    {
        if ($columnData->alias instanceof ColumnAliasData && ! in_array($columnData->alias->alias, [null, '', '0'], true)) {
            return self::sanitize(Str::snake($columnData->alias->alias));
        }

        return self::sanitize('fallback_' . Str::snake($columnData->field));
    }

    public static function sanitize(string $alias): string
    {
        $sanitized = (string) preg_replace('/[^a-zA-Z0-9_]/', '_', $alias);

        if (preg_match('/^\d/', $sanitized)) {
            $sanitized = '_' . $sanitized;
        }

        return substr($sanitized, 0, 63);
    }
}

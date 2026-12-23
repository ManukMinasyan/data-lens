<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Filament\Tables\Columns\Column;

class ColumnStateFormatter
{
    /**
     * Format a column's state the way the table renders it.
     *
     * A to-many relationship yields a list state, and the table formats each
     * item. Handing the whole list to formatState() instead makes formatters
     * that expect one value return null (dates) or throw (divide-by).
     */
    public static function format(Column $column, mixed $state): mixed
    {
        if (! method_exists($column, 'formatState')) {
            return $state;
        }

        return is_array($state)
            ? array_map($column->formatState(...), $state)
            : $column->formatState($state);
    }
}

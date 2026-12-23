<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

class SqlLike
{
    private const string ESCAPE_CHAR = '!';

    /**
     * Escape SQL LIKE wildcard characters (%, _) and the escape character itself.
     */
    public static function escape(string $value): string
    {
        return str_replace(
            [self::ESCAPE_CHAR, '%', '_'],
            [self::ESCAPE_CHAR . self::ESCAPE_CHAR, self::ESCAPE_CHAR . '%', self::ESCAPE_CHAR . '_'],
            $value,
        );
    }

    /**
     * Apply a portable escaped LIKE / NOT LIKE predicate across SQLite, MySQL, and PostgreSQL.
     */
    public static function apply(
        Builder | QueryBuilder $query,
        string $column,
        string $pattern,
        bool $negate = false,
        string $boolean = 'and',
    ): Builder | QueryBuilder {
        $wrapped = $query->getGrammar()->wrap($column);
        $operator = $negate ? 'NOT LIKE' : 'LIKE';
        $normalizedBoolean = strtolower($boolean) === 'or' ? 'or' : 'and';

        return $query->whereRaw(
            "{$wrapped} {$operator} ? ESCAPE '" . self::ESCAPE_CHAR . "'",
            [$pattern],
            $normalizedBoolean,
        );
    }
}

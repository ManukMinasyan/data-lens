<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SafeIdentifierEscaper
{
    private static int $aliasCounter = 0;

    private static array $aliasRegistry = [];

    /**
     * Escape a column name using database-specific identifier quoting
     */
    public static function escapeColumnName(string $columnName, ?string $connectionName = null): string
    {
        if ($columnName === '' || $columnName === '0') {
            throw new InvalidArgumentException('Column name cannot be empty');
        }

        self::validateIdentifier($columnName);

        $connection = DB::connection($connectionName);
        $grammar = $connection->getQueryGrammar();

        return $grammar->wrap($columnName);
    }

    /**
     * Escape a table name using database-specific identifier quoting
     */
    public static function escapeTableName(string $tableName, ?string $connectionName = null): string
    {
        if ($tableName === '' || $tableName === '0') {
            throw new InvalidArgumentException('Table name cannot be empty');
        }

        self::validateIdentifier($tableName);

        $connection = DB::connection($connectionName);
        $grammar = $connection->getQueryGrammar();

        return $grammar->wrapTable($tableName);
    }

    /**
     * Generate a safe alias for use in SQL queries
     * Registers the mapping between safe alias and user label
     */
    public static function generateSafeAlias(string $userLabel, string $prefix = 'calc_field'): string
    {
        if (! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*\z/', $prefix)) {
            throw new InvalidArgumentException("Invalid alias prefix '{$prefix}'.");
        }

        self::$aliasCounter++;
        $counter = self::$aliasCounter;
        $safeAlias = "{$prefix}_{$counter}";

        self::$aliasRegistry[$safeAlias] = $userLabel;

        return $safeAlias;
    }

    /**
     * Get the user label for a safe alias
     */
    public static function getUserLabel(string $safeAlias): ?string
    {
        return self::$aliasRegistry[$safeAlias] ?? null;
    }

    /**
     * Map safe aliases back to user labels in query results
     *
     * @param  array<int, array<string, mixed>>  $results  Query results
     * @return array<int, array<string, mixed>> Results with user labels
     */
    public static function mapUserLabels(array $results): array
    {
        if (self::$aliasRegistry === [] || $results === []) {
            return $results;
        }

        return array_map(function ($row): array {
            $mapped = [];
            foreach ($row as $key => $value) {
                $userLabel = self::$aliasRegistry[$key] ?? $key;
                $mapped[$userLabel] = $value;
            }

            return $mapped;
        }, $results);
    }

    /**
     * Reset the alias registry and counter
     * Should be called after processing a query to avoid memory leaks
     */
    public static function reset(): void
    {
        self::$aliasCounter = 0;
        self::$aliasRegistry = [];
    }

    /**
     * Get all registered aliases
     *
     * @return array<string, string>
     */
    public static function getRegistry(): array
    {
        return self::$aliasRegistry;
    }

    /**
     * Validate that an identifier matches allowed pattern
     * Prevents SQL injection by rejecting dangerous characters
     */
    private static function validateIdentifier(string $identifier): void
    {
        // Allow letters, numbers, underscores, dots (for qualified names), double colons (for pivot),
        // and safe JSON arrow paths (e.g. meta->date or table.meta->nested->key).
        // Use \z so a trailing newline cannot match, and reject leading/trailing/consecutive dots.
        if (
            ! preg_match('/^[a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_]+)*(?:::[a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_]+)*)?(?:->[a-zA-Z0-9_]+)*\z/', $identifier)
        ) {
            throw new InvalidArgumentException(
                "Invalid identifier '{$identifier}'. Only alphanumeric characters, underscores, dots, ::, and -> JSON paths are allowed."
            );
        }
    }

    /**
     * Escape multiple column names
     *
     * @param  array<string>  $columnNames
     * @return array<string>
     */
    public static function escapeColumnNames(array $columnNames, ?string $connectionName = null): array
    {
        return array_map(
            fn (string $name): string => self::escapeColumnName($name, $connectionName),
            $columnNames
        );
    }

    /**
     * Build a safe SQL column reference with optional table prefix
     */
    public static function buildColumnReference(
        string $columnName,
        ?string $tableName = null,
        ?string $connectionName = null
    ): string {
        $escapedColumn = self::escapeColumnName($columnName, $connectionName);

        if ($tableName !== null) {
            $escapedTable = self::escapeTableName($tableName, $connectionName);

            return "{$escapedTable}.{$escapedColumn}";
        }

        return $escapedColumn;
    }
}

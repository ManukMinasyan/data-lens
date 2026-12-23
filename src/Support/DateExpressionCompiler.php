<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use InvalidArgumentException;
use Padmission\DataLens\Enums\CalculatedFieldOperation;
use Padmission\DataLens\Enums\DateTimeUnit;

class DateExpressionCompiler
{
    public const DRIVER_MYSQL = 'mysql';

    public const DRIVER_MARIADB = 'mariadb';

    public const DRIVER_PGSQL = 'pgsql';

    public const DRIVER_SQLITE = 'sqlite';

    public static function compile(
        CalculatedFieldOperation $operation,
        DateTimeUnit $unit,
        string $leftSql,
        string $rightSql,
        ?string $driver = null,
    ): string {
        $driver = self::normalizeDriver($driver);

        return match ($driver) {
            self::DRIVER_PGSQL => self::compilePostgres($operation, $unit, $leftSql, $rightSql),
            self::DRIVER_SQLITE => self::compileSqlite($operation, $unit, $leftSql, $rightSql),
            default => self::compileMySql($operation, $unit, $leftSql, $rightSql),
        };
    }

    private static function normalizeDriver(?string $driver): string
    {
        $driver = strtolower((string) $driver);

        return match ($driver) {
            self::DRIVER_PGSQL, 'postgres', 'postgresql' => self::DRIVER_PGSQL,
            self::DRIVER_SQLITE => self::DRIVER_SQLITE,
            self::DRIVER_MARIADB => self::DRIVER_MYSQL,
            default => self::DRIVER_MYSQL,
        };
    }

    private static function compileMySql(
        CalculatedFieldOperation $operation,
        DateTimeUnit $unit,
        string $leftSql,
        string $rightSql,
    ): string {
        $sqlUnit = $unit->toSqlIntervalUnit();

        return match ($operation) {
            CalculatedFieldOperation::DATE_ADD => "DATE_ADD({$leftSql}, INTERVAL {$rightSql} {$sqlUnit})",
            CalculatedFieldOperation::DATE_SUBTRACT => "DATE_SUB({$leftSql}, INTERVAL {$rightSql} {$sqlUnit})",
            CalculatedFieldOperation::DATE_DIFF => "TIMESTAMPDIFF({$sqlUnit}, {$rightSql}, {$leftSql})",
            default => throw new InvalidArgumentException("Unsupported date operation: {$operation->value}"),
        };
    }

    private static function compilePostgres(
        CalculatedFieldOperation $operation,
        DateTimeUnit $unit,
        string $leftSql,
        string $rightSql,
    ): string {
        [$intervalAmount, $intervalUnit] = self::postgresInterval($unit);

        return match ($operation) {
            CalculatedFieldOperation::DATE_ADD => "({$leftSql} + ((({$rightSql}) * {$intervalAmount}) || ' {$intervalUnit}')::interval)",
            CalculatedFieldOperation::DATE_SUBTRACT => "({$leftSql} - ((({$rightSql}) * {$intervalAmount}) || ' {$intervalUnit}')::interval)",
            CalculatedFieldOperation::DATE_DIFF => self::postgresDateDiff($unit, $leftSql, $rightSql),
            default => throw new InvalidArgumentException("Unsupported date operation: {$operation->value}"),
        };
    }

    /**
     * Postgres has no QUARTER interval, so quarters get rewritten to 3 months.
     *
     * @return array{0: int, 1: string}
     */
    private static function postgresInterval(DateTimeUnit $unit): array
    {
        return match ($unit) {
            DateTimeUnit::DAYS => [1, 'day'],
            DateTimeUnit::WEEKS => [1, 'week'],
            DateTimeUnit::MONTHS => [1, 'month'],
            DateTimeUnit::QUARTERS => [3, 'month'],
            DateTimeUnit::YEARS => [1, 'year'],
        };
    }

    private static function postgresDateDiff(DateTimeUnit $unit, string $leftSql, string $rightSql): string
    {
        return match ($unit) {
            DateTimeUnit::DAYS => "FLOOR(EXTRACT(EPOCH FROM ({$leftSql}::timestamp - {$rightSql}::timestamp)) / 86400)::int",
            DateTimeUnit::WEEKS => "FLOOR(EXTRACT(EPOCH FROM ({$leftSql}::timestamp - {$rightSql}::timestamp)) / 604800)::int",
            DateTimeUnit::MONTHS => "(EXTRACT(YEAR FROM AGE({$leftSql}::timestamp, {$rightSql}::timestamp)) * 12 + EXTRACT(MONTH FROM AGE({$leftSql}::timestamp, {$rightSql}::timestamp)))::int",
            DateTimeUnit::QUARTERS => "((EXTRACT(YEAR FROM AGE({$leftSql}::timestamp, {$rightSql}::timestamp)) * 12 + EXTRACT(MONTH FROM AGE({$leftSql}::timestamp, {$rightSql}::timestamp))) / 3)::int",
            DateTimeUnit::YEARS => "EXTRACT(YEAR FROM AGE({$leftSql}::timestamp, {$rightSql}::timestamp))::int",
        };
    }

    private static function compileSqlite(
        CalculatedFieldOperation $operation,
        DateTimeUnit $unit,
        string $leftSql,
        string $rightSql,
    ): string {
        [$intervalAmount, $intervalUnit] = self::sqliteInterval($unit);

        $sign = $operation === CalculatedFieldOperation::DATE_SUBTRACT ? '-' : '+';

        return match ($operation) {
            CalculatedFieldOperation::DATE_ADD,
            CalculatedFieldOperation::DATE_SUBTRACT => "datetime({$leftSql}, ('{$sign}' || (({$rightSql}) * {$intervalAmount}) || ' {$intervalUnit}'))",
            CalculatedFieldOperation::DATE_DIFF => self::sqliteDateDiff($unit, $leftSql, $rightSql),
            default => throw new InvalidArgumentException("Unsupported date operation: {$operation->value}"),
        };
    }

    /**
     * @return array{0: int, 1: string}
     */
    private static function sqliteInterval(DateTimeUnit $unit): array
    {
        return match ($unit) {
            DateTimeUnit::DAYS => [1, 'days'],
            DateTimeUnit::WEEKS => [7, 'days'],
            DateTimeUnit::MONTHS => [1, 'months'],
            DateTimeUnit::QUARTERS => [3, 'months'],
            DateTimeUnit::YEARS => [1, 'years'],
        };
    }

    private static function sqliteDateDiff(DateTimeUnit $unit, string $leftSql, string $rightSql): string
    {
        return match ($unit) {
            DateTimeUnit::DAYS => "CAST((julianday({$leftSql}) - julianday({$rightSql})) AS INTEGER)",
            DateTimeUnit::WEEKS => "CAST((julianday({$leftSql}) - julianday({$rightSql})) / 7 AS INTEGER)",
            DateTimeUnit::MONTHS => "(CAST(strftime('%Y', {$leftSql}) AS INTEGER) - CAST(strftime('%Y', {$rightSql}) AS INTEGER)) * 12 + (CAST(strftime('%m', {$leftSql}) AS INTEGER) - CAST(strftime('%m', {$rightSql}) AS INTEGER))",
            DateTimeUnit::QUARTERS => "((CAST(strftime('%Y', {$leftSql}) AS INTEGER) - CAST(strftime('%Y', {$rightSql}) AS INTEGER)) * 12 + (CAST(strftime('%m', {$leftSql}) AS INTEGER) - CAST(strftime('%m', {$rightSql}) AS INTEGER))) / 3",
            DateTimeUnit::YEARS => "CAST(strftime('%Y', {$leftSql}) AS INTEGER) - CAST(strftime('%Y', {$rightSql}) AS INTEGER)",
        };
    }
}

<?php

declare(strict_types=1);

use Padmission\DataLens\Enums\CalculatedFieldOperation;
use Padmission\DataLens\Enums\DateTimeUnit;
use Padmission\DataLens\Support\DateExpressionCompiler;

describe('DateExpressionCompiler', function () {
    describe('MySQL (default)', function () {
        test('emits DATE_ADD with INTERVAL unit', function () {
            $sql = DateExpressionCompiler::compile(
                CalculatedFieldOperation::DATE_ADD,
                DateTimeUnit::DAYS,
                'orders.shipped_at',
                '7',
                null,
            );

            expect($sql)->toBe('DATE_ADD(orders.shipped_at, INTERVAL 7 DAY)');
        });

        test('emits DATE_SUB with INTERVAL unit', function () {
            $sql = DateExpressionCompiler::compile(
                CalculatedFieldOperation::DATE_SUBTRACT,
                DateTimeUnit::MONTHS,
                'orders.delivered_at',
                '2',
                'mysql',
            );

            expect($sql)->toBe('DATE_SUB(orders.delivered_at, INTERVAL 2 MONTH)');
        });

        test('emits TIMESTAMPDIFF', function () {
            $sql = DateExpressionCompiler::compile(
                CalculatedFieldOperation::DATE_DIFF,
                DateTimeUnit::DAYS,
                'orders.delivered_at',
                'orders.shipped_at',
                'mysql',
            );

            expect($sql)->toBe('TIMESTAMPDIFF(DAY, orders.shipped_at, orders.delivered_at)');
        });

        test('mariadb normalizes to mysql output', function () {
            $sql = DateExpressionCompiler::compile(
                CalculatedFieldOperation::DATE_ADD,
                DateTimeUnit::DAYS,
                'col',
                '1',
                'mariadb',
            );

            expect($sql)->toBe('DATE_ADD(col, INTERVAL 1 DAY)');
        });
    });

    describe('Postgres', function () {
        test('emits date + interval for DATE_ADD', function () {
            $sql = DateExpressionCompiler::compile(
                CalculatedFieldOperation::DATE_ADD,
                DateTimeUnit::DAYS,
                'orders.shipped_at',
                '7',
                'pgsql',
            );

            expect($sql)->toBe("(orders.shipped_at + (((7) * 1) || ' day')::interval)");
        });

        test('emits date - interval for DATE_SUBTRACT', function () {
            $sql = DateExpressionCompiler::compile(
                CalculatedFieldOperation::DATE_SUBTRACT,
                DateTimeUnit::MONTHS,
                'orders.delivered_at',
                '2',
                'pgsql',
            );

            expect($sql)->toBe("(orders.delivered_at - (((2) * 1) || ' month')::interval)");
        });

        test('rewrites quarters as 3 months', function () {
            $sql = DateExpressionCompiler::compile(
                CalculatedFieldOperation::DATE_ADD,
                DateTimeUnit::QUARTERS,
                'col',
                '1',
                'pgsql',
            );

            expect($sql)->toBe("(col + (((1) * 3) || ' month')::interval)");
        });

        test('emits epoch-based DATE_DIFF for days', function () {
            $sql = DateExpressionCompiler::compile(
                CalculatedFieldOperation::DATE_DIFF,
                DateTimeUnit::DAYS,
                'd2',
                'd1',
                'pgsql',
            );

            expect($sql)->toBe('FLOOR(EXTRACT(EPOCH FROM (d2::timestamp - d1::timestamp)) / 86400)::int');
        });

        test('emits AGE-based DATE_DIFF for months', function () {
            $sql = DateExpressionCompiler::compile(
                CalculatedFieldOperation::DATE_DIFF,
                DateTimeUnit::MONTHS,
                'd2',
                'd1',
                'pgsql',
            );

            expect($sql)->toBe('(EXTRACT(YEAR FROM AGE(d2::timestamp, d1::timestamp)) * 12 + EXTRACT(MONTH FROM AGE(d2::timestamp, d1::timestamp)))::int');
        });

        test('accepts postgres/postgresql aliases', function () {
            $a = DateExpressionCompiler::compile(CalculatedFieldOperation::DATE_ADD, DateTimeUnit::DAYS, 'c', '1', 'postgres');
            $b = DateExpressionCompiler::compile(CalculatedFieldOperation::DATE_ADD, DateTimeUnit::DAYS, 'c', '1', 'postgresql');

            expect($a)->toBe($b);
            expect($a)->toContain('::interval');
        });
    });

    describe('SQLite', function () {
        test('emits datetime modifier for DATE_ADD', function () {
            $sql = DateExpressionCompiler::compile(
                CalculatedFieldOperation::DATE_ADD,
                DateTimeUnit::DAYS,
                'orders.shipped_at',
                '7',
                'sqlite',
            );

            expect($sql)->toBe("datetime(orders.shipped_at, ('+' || ((7) * 1) || ' days'))");
        });

        test('expands weeks to days * 7', function () {
            $sql = DateExpressionCompiler::compile(
                CalculatedFieldOperation::DATE_ADD,
                DateTimeUnit::WEEKS,
                'col',
                '2',
                'sqlite',
            );

            expect($sql)->toBe("datetime(col, ('+' || ((2) * 7) || ' days'))");
        });

        test('emits negative modifier for DATE_SUBTRACT', function () {
            $sql = DateExpressionCompiler::compile(
                CalculatedFieldOperation::DATE_SUBTRACT,
                DateTimeUnit::DAYS,
                'col',
                '3',
                'sqlite',
            );

            expect($sql)->toBe("datetime(col, ('-' || ((3) * 1) || ' days'))");
        });

        test('emits julianday DATE_DIFF for days', function () {
            $sql = DateExpressionCompiler::compile(
                CalculatedFieldOperation::DATE_DIFF,
                DateTimeUnit::DAYS,
                'd2',
                'd1',
                'sqlite',
            );

            expect($sql)->toBe('CAST((julianday(d2) - julianday(d1)) AS INTEGER)');
        });

        test('emits strftime DATE_DIFF for months', function () {
            $sql = DateExpressionCompiler::compile(
                CalculatedFieldOperation::DATE_DIFF,
                DateTimeUnit::MONTHS,
                'd2',
                'd1',
                'sqlite',
            );

            expect($sql)->toBe("(CAST(strftime('%Y', d2) AS INTEGER) - CAST(strftime('%Y', d1) AS INTEGER)) * 12 + (CAST(strftime('%m', d2) AS INTEGER) - CAST(strftime('%m', d1) AS INTEGER))");
        });
    });

    describe('unknown driver falls back to MySQL', function () {
        test('unknown driver name uses MySQL syntax', function () {
            $sql = DateExpressionCompiler::compile(
                CalculatedFieldOperation::DATE_ADD,
                DateTimeUnit::DAYS,
                'col',
                '1',
                'oracle',
            );

            expect($sql)->toBe('DATE_ADD(col, INTERVAL 1 DAY)');
        });
    });
});

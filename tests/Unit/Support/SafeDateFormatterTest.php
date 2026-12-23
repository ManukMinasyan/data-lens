<?php

declare(strict_types=1);

use Filament\Tables\Columns\TextColumn;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Exports\MinimalTableProvider;
use Padmission\DataLens\Support\SafeDateFormatter;

describe('SafeDateFormatter::apply', function () {
    function mountColumn(TextColumn $column): TextColumn
    {
        $table = (new MinimalTableProvider)->getTable();
        $table->columns([$column]);

        return $table->getColumns()[$column->getName()];
    }

    test('formats valid date strings using the supplied format', function () {
        $column = TextColumn::make('created_at');
        SafeDateFormatter::apply($column, ColumnType::DATE, 'Y-m-d', 'UTC');
        $column = mountColumn($column);

        expect($column->formatState('2024-06-15'))->toBe('2024-06-15');
    });

    test('formats valid datetime strings using the supplied format', function () {
        $column = TextColumn::make('created_at');
        SafeDateFormatter::apply($column, ColumnType::DATE_TIME, 'Y-m-d H:i', 'UTC');
        $column = mountColumn($column);

        expect($column->formatState('2024-06-15 10:30:00'))->toBe('2024-06-15 10:30');
    });

    test('returns the raw scalar when state cannot be parsed as a date', function () {
        $column = TextColumn::make('field');
        SafeDateFormatter::apply($column, ColumnType::DATE, 'Y-m-d', 'UTC');
        $column = mountColumn($column);

        expect($column->formatState('Jane Doe'))->toBe('Jane Doe');
    });

    test('returns null for blank state', function () {
        $column = TextColumn::make('field');
        SafeDateFormatter::apply($column, ColumnType::DATE, 'Y-m-d', 'UTC');
        $column = mountColumn($column);

        expect($column->formatState(null))->toBeNull();
        expect($column->formatState(''))->toBeNull();
    });

    test('returns null for non-scalar non-parseable state', function () {
        $column = TextColumn::make('field');
        SafeDateFormatter::apply($column, ColumnType::DATE, 'Y-m-d', 'UTC');
        $column = mountColumn($column);

        expect($column->formatState(['array', 'value']))->toBeNull();
    });

    test('falls back to default formats when none are supplied', function () {
        $column = TextColumn::make('field');
        SafeDateFormatter::apply($column, ColumnType::DATE);
        $column = mountColumn($column);

        $formatted = $column->formatState('2024-06-15');

        expect($formatted)->toContain('2024');
    });
});

describe('SafeDateFormatter::applyTime', function () {
    function mountTimeColumn(TextColumn $column): TextColumn
    {
        $table = (new MinimalTableProvider)->getTable();
        $table->columns([$column]);

        return $table->getColumns()[$column->getName()];
    }

    test('formats valid time strings', function () {
        $column = TextColumn::make('opened_at');
        SafeDateFormatter::applyTime($column, 'H:i', 'UTC');
        $column = mountTimeColumn($column);

        expect($column->formatState('2024-06-15 10:30:00'))->toBe('10:30');
    });

    test('returns the raw scalar when state cannot be parsed as a date', function () {
        $column = TextColumn::make('field');
        SafeDateFormatter::applyTime($column, 'H:i', 'UTC');
        $column = mountTimeColumn($column);

        expect($column->formatState('Jane Doe'))->toBe('Jane Doe');
    });

    test('returns null for blank state', function () {
        $column = TextColumn::make('field');
        SafeDateFormatter::applyTime($column);
        $column = mountTimeColumn($column);

        expect($column->formatState(null))->toBeNull();
        expect($column->formatState(''))->toBeNull();
    });

    test('returns null for non-scalar non-parseable state', function () {
        $column = TextColumn::make('field');
        SafeDateFormatter::applyTime($column);
        $column = mountTimeColumn($column);

        expect($column->formatState(['array', 'value']))->toBeNull();
    });
});

describe('SafeDateFormatter::applySince', function () {
    function mountSinceColumn(TextColumn $column): TextColumn
    {
        $table = (new MinimalTableProvider)->getTable();
        $table->columns([$column]);

        return $table->getColumns()[$column->getName()];
    }

    test('formats valid date strings as relative time', function () {
        $column = TextColumn::make('created_at');
        SafeDateFormatter::applySince($column, 'UTC');
        $column = mountSinceColumn($column);

        $formatted = $column->formatState(now()->subDay()->toDateTimeString());

        expect($formatted)->toContain('day');
    });

    test('returns the raw scalar when state cannot be parsed as a date', function () {
        $column = TextColumn::make('field');
        SafeDateFormatter::applySince($column);
        $column = mountSinceColumn($column);

        expect($column->formatState('Jane Doe'))->toBe('Jane Doe');
    });

    test('returns null for blank state', function () {
        $column = TextColumn::make('field');
        SafeDateFormatter::applySince($column);
        $column = mountSinceColumn($column);

        expect($column->formatState(null))->toBeNull();
        expect($column->formatState(''))->toBeNull();
    });

    test('returns null for non-scalar non-parseable state', function () {
        $column = TextColumn::make('field');
        SafeDateFormatter::applySince($column);
        $column = mountSinceColumn($column);

        expect($column->formatState(['array', 'value']))->toBeNull();
    });
});

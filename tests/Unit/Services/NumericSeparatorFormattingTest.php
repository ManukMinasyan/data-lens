<?php

declare(strict_types=1);

use Filament\Tables\Columns\TextColumn;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Exports\MinimalTableProvider;
use Padmission\DataLens\Services\ColumnFormattingService;

function mountNumericColumn(TextColumn $column): TextColumn
{
    $tableProvider = new MinimalTableProvider;
    $table = $tableProvider->getTable();
    $table->columns([$column]);

    return $table->getColumns()[$column->getName()];
}

describe('Numeric Separator Formatting', function () {
    test('applies custom thousands and decimal separator', function () {
        $service = new ColumnFormattingService;
        $column = TextColumn::make('amount');

        $formatSettings = [
            'decimal_places' => 2,
            'thousands_separator' => '.',
            'decimal_separator' => ',',
        ];

        $service->applyFormatSettings($column, $formatSettings, ColumnType::NUMBER);

        $mounted = mountNumericColumn($column);
        $mounted->record(['amount' => 1234567.89]);
        $formatted = $mounted->formatState(1234567.89);

        expect($formatted)->toBe('1.234.567,89');
    });

    test('disables thousands separator with empty string', function () {
        $service = new ColumnFormattingService;
        $column = TextColumn::make('amount');

        $formatSettings = [
            'decimal_places' => 2,
            'thousands_separator' => '',
            'decimal_separator' => ',',
        ];

        $service->applyFormatSettings($column, $formatSettings, ColumnType::NUMBER);

        $mounted = mountNumericColumn($column);
        $mounted->record(['amount' => 1234567.89]);
        $formatted = $mounted->formatState(1234567.89);

        expect($formatted)->toBe('1234567,89');
    });

    test('explicit separators override locale', function () {
        $service = new ColumnFormattingService;
        $column = TextColumn::make('amount');

        $formatSettings = [
            'locale' => 'nl_NL',
            'decimal_places' => 2,
            'thousands_separator' => '',
            'decimal_separator' => ',',
        ];

        $service->applyFormatSettings($column, $formatSettings, ColumnType::NUMBER);

        $mounted = mountNumericColumn($column);
        $mounted->record(['amount' => 1234567.89]);
        $formatted = $mounted->formatState(1234567.89);

        expect($formatted)->toBe('1234567,89');
    });

    test('applies only decimal separator without thousands override', function () {
        $service = new ColumnFormattingService;
        $column = TextColumn::make('amount');

        $formatSettings = [
            'decimal_places' => 2,
            'decimal_separator' => ',',
        ];

        $service->applyFormatSettings($column, $formatSettings, ColumnType::NUMBER);

        $mounted = mountNumericColumn($column);
        $mounted->record(['amount' => 1234.56]);
        $formatted = $mounted->formatState(1234.56);

        expect($formatted)->toContain(',');
    });

    test('does not apply separators when not configured', function () {
        $service = new ColumnFormattingService;
        $column = TextColumn::make('amount');

        $formatSettings = [
            'decimal_places' => 2,
        ];

        $service->applyFormatSettings($column, $formatSettings, ColumnType::NUMBER);

        $mounted = mountNumericColumn($column);

        expect($mounted->isNumeric())->toBeTrue();

        $mounted->record(['amount' => 1234.56]);
        $formatted = $mounted->formatState(1234.56);

        expect($formatted)->not->toBeNull();
    });
});

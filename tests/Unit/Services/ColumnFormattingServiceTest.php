<?php

declare(strict_types=1);

use Filament\Tables\Columns\TextColumn;
use Padmission\DataLens\Data\Summaries\AggregationData;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Exports\MinimalTableProvider;
use Padmission\DataLens\Services\ColumnFormattingService;

describe('ColumnFormattingService', function () {
    test('does not apply date formatting to TEXT columns with date_format setting', function () {
        $service = new ColumnFormattingService;
        $column = TextColumn::make('company_name');

        $formatSettings = [
            'date_format' => 'date',
        ];

        $service->applyFormatSettings($column, $formatSettings, ColumnType::TEXT);

        $state = 'Acme Corporation';
        $formattedState = $column->formatState($state);

        expect($formattedState)->toBe('Acme Corporation');
    });

    test('does not apply date formatting to TEXT columns with date_format_custom setting', function () {
        $service = new ColumnFormattingService;
        $column = TextColumn::make('company_name');

        $formatSettings = [
            'date_format_custom' => 'Y-m-d',
        ];

        $service->applyFormatSettings($column, $formatSettings, ColumnType::TEXT);

        $state = 'Acme Corporation';
        $formattedState = $column->formatState($state);

        expect($formattedState)->toBe('Acme Corporation');
    });

    test('applies date formatting to DATE columns with date_format setting', function () {
        $service = new ColumnFormattingService;
        $column = TextColumn::make('created_at');

        $formatSettings = [
            'date_format' => 'date',
        ];

        $service->applyFormatSettings($column, $formatSettings, ColumnType::DATE);

        $state = '2024-01-15';
        $formattedState = $column->formatState($state);

        expect($formattedState)->toContain('2024');
    });

    test('applies date formatting to DATE_TIME columns with date_format setting', function () {
        $service = new ColumnFormattingService;
        $column = TextColumn::make('created_at');

        $formatSettings = [
            'date_format' => 'datetime',
        ];

        $service->applyFormatSettings($column, $formatSettings, ColumnType::DATE_TIME);

        $state = '2024-01-15 10:30:00';
        $formattedState = $column->formatState($state);

        expect($formattedState)->toContain('2024');
    });

    test('does not apply date formatting to NUMBER columns', function () {
        $service = new ColumnFormattingService;
        $column = TextColumn::make('quantity');

        $formatSettings = [
            'date_format' => 'date',
        ];

        $service->applyFormatSettings($column, $formatSettings, ColumnType::NUMBER);

        $state = '12345';
        $formattedState = $column->formatState($state);

        expect($formattedState)->toBe('12345');
    });

    test('applies universal format settings to all column types', function () {
        $service = new ColumnFormattingService;
        $column = TextColumn::make('company_name');

        $formatSettings = [
            'prefix' => 'Company: ',
            'date_format' => 'date',
        ];

        $service->applyFormatSettings($column, $formatSettings, ColumnType::TEXT);

        $state = 'Acme Corporation';
        $formattedState = $column->formatState($state);

        expect($formattedState)->toBe('Company: Acme Corporation');
    });

    test('renders raw state when DATE column with format settings receives non-parseable text', function () {
        $service = new ColumnFormattingService;
        $column = TextColumn::make('field');

        $service->applyFormatSettings($column, ['date_format' => 'date'], ColumnType::DATE);

        $table = (new MinimalTableProvider)->getTable();
        $table->columns([$column]);
        $mounted = $table->getColumns()['field'];

        expect($mounted->formatState('Jane Doe'))->toBe('Jane Doe');
    });

    test('renders raw state when DATE_TIME column with custom format receives non-parseable text', function () {
        $service = new ColumnFormattingService;
        $column = TextColumn::make('field');

        $service->applyFormatSettings($column, ['date_format_custom' => 'Y-m-d H:i'], ColumnType::DATE_TIME);

        $table = (new MinimalTableProvider)->getTable();
        $table->columns([$column]);
        $mounted = $table->getColumns()['field'];

        expect($mounted->formatState('Jane Doe'))->toBe('Jane Doe');
    });
});

describe('divide_by functionality', function () {
    test('applies money formatting with divide_by configured', function () {
        $service = new ColumnFormattingService;
        $column = TextColumn::make('amount');

        $format = [
            'currency' => 'USD',
            'divide_by' => 100,
        ];

        // Should not throw errors - money() method is called with correct parameters
        $service->applyFormatSettings($column, $format, ColumnType::MONEY);

        expect($column->isMoney())->toBeTrue();
    });

    test('applies money formatting with divide_by and decimal_places', function () {
        $service = new ColumnFormattingService;
        $column = TextColumn::make('amount');

        $format = [
            'currency' => 'USD',
            'divide_by' => 100,
            'decimal_places' => 3,
        ];

        $service->applyFormatSettings($column, $format, ColumnType::MONEY);

        expect($column->isMoney())->toBeTrue();
    });

    test('applies money formatting with divide_by and locale', function () {
        $service = new ColumnFormattingService;
        $column = TextColumn::make('amount');

        $format = [
            'currency' => 'EUR',
            'divide_by' => 100,
            'locale' => 'de_DE',
        ];

        $service->applyFormatSettings($column, $format, ColumnType::MONEY);

        expect($column->isMoney())->toBeTrue();
    });

    test('applies money formatting without divide_by', function () {
        $service = new ColumnFormattingService;
        $column = TextColumn::make('amount');

        $format = [
            'currency' => 'USD',
        ];

        $service->applyFormatSettings($column, $format, ColumnType::MONEY);

        expect($column->isMoney())->toBeTrue();
    });

    test('applies default money formatting with divide_by for aggregates', function () {
        $service = new ColumnFormattingService;
        $column = TextColumn::make('total');

        $columnFormat = ['divide_by' => 100];

        $service->applyDefaultMoneyFormatting($column, $columnFormat);

        expect($column->isMoney())->toBeTrue();
    });

    test('applies default money formatting without divide_by for aggregates', function () {
        $service = new ColumnFormattingService;
        $column = TextColumn::make('total');

        $service->applyDefaultMoneyFormatting($column, null);

        expect($column->isMoney())->toBeTrue();
    });

    test('applies numeric formatting with divide_by configured', function () {
        $service = new ColumnFormattingService;
        $column = TextColumn::make('quantity');

        $format = [
            'divide_by' => 100,
            'decimal_places' => 2,
        ];

        // Should not throw errors - formatStateUsing and numeric() are called
        $service->applyFormatSettings($column, $format, ColumnType::NUMBER);

        expect($column->isNumeric())->toBeTrue();
    });

    test('applies default numeric formatting with divide_by for aggregates', function () {
        $service = new ColumnFormattingService;
        $column = TextColumn::make('average');

        $columnFormat = ['divide_by' => 100];

        $service->applyDefaultNumericFormatting($column, $columnFormat);

        expect($column->isNumeric())->toBeTrue();
    });

    test('applies default numeric formatting without divide_by for aggregates', function () {
        $service = new ColumnFormattingService;
        $column = TextColumn::make('average');

        $service->applyDefaultNumericFormatting($column, null);

        expect($column->isNumeric())->toBeTrue();
    });
});

describe('currency resolver integration', function () {
    beforeEach(function () {
        $reflection = new ReflectionClass(DataLens::class);
        $property = $reflection->getProperty('currencyResolver');
        $property->setAccessible(true);
        $property->setValue(null, null);
    });

    test('AggregationData uses currency from resolver for money display', function () {
        DataLens::setCurrencyResolver(fn () => 'EUR');

        $aggregation = AggregationData::from([
            'id' => 'test',
            'sourceColumn' => 'amount',
            'function' => 'sum',
            'label' => 'Total',
            'sourceColumnType' => ColumnType::MONEY->value,
        ]);

        $display = $aggregation->getDisplayValue(1234.56);

        expect($display)->toContain('€');
    });

    test('AggregationData uses config currency when no resolver is set', function () {
        config(['data-lens.currency.default' => 'GBP']);

        $aggregation = AggregationData::from([
            'id' => 'test',
            'sourceColumn' => 'amount',
            'function' => 'sum',
            'label' => 'Total',
            'sourceColumnType' => ColumnType::MONEY->value,
        ]);

        $display = $aggregation->getDisplayValue(1234.56);

        expect($display)->toContain('£');
    });

    test('AggregationData falls back to USD when resolver returns invalid currency', function () {
        DataLens::setCurrencyResolver(fn () => 'not-a-currency');
        config(['data-lens.currency.default' => 'USD']);

        $aggregation = AggregationData::from([
            'id' => 'test',
            'sourceColumn' => 'amount',
            'function' => 'sum',
            'label' => 'Total',
            'sourceColumnType' => ColumnType::MONEY->value,
        ]);

        $display = $aggregation->getDisplayValue(1234.56);

        expect($display)->toContain('$');
    });
});

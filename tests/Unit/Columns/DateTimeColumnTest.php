<?php

declare(strict_types=1);

use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Columns\Table\Aggregate\AggregateColumnFormatter;
use Padmission\DataLens\Columns\Table\CalculatedColumn;
use Padmission\DataLens\Columns\Table\DateTimeColumn;
use Padmission\DataLens\Columns\Table\VirtualColumn;
use Padmission\DataLens\Data\CalculatedFieldExpression;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\CalculatedFieldOperation;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Exports\MinimalTableProvider;
use Padmission\DataLens\Support\SafeDateFormatter;

describe('DateTimeColumn defensiveness', function () {
    function makeMountedColumn(ColumnType $type): TextColumn
    {
        $model = new class extends Model
        {
            protected $table = 'users';
        };

        $columnData = new ColumnData(
            field: 'name',
            label: 'Customer',
            type: $type,
        );

        $column = app(DateTimeColumn::class)->make($model, $columnData);

        $table = (new MinimalTableProvider)->getTable();
        $table->columns([$column]);

        return $table->getColumns()[$column->getName()];
    }

    test('renders raw state when DATE column receives non-parseable text', function () {
        $column = makeMountedColumn(ColumnType::DATE);

        $formatted = $column->formatState('Jane Doe');

        expect($formatted)->toBe('Jane Doe');
    });

    test('renders raw state when DATE_TIME column receives non-parseable text', function () {
        $column = makeMountedColumn(ColumnType::DATE_TIME);

        $formatted = $column->formatState('Giovani Heathcote');

        expect($formatted)->toBe('Giovani Heathcote');
    });

    test('still formats valid date input on DATE column', function () {
        $column = makeMountedColumn(ColumnType::DATE);

        $formatted = $column->formatState('2024-06-15');

        expect($formatted)->toContain('2024');
    });

    test('still formats valid datetime input on DATE_TIME column', function () {
        $column = makeMountedColumn(ColumnType::DATE_TIME);

        $formatted = $column->formatState('2024-06-15 10:30:00');

        expect($formatted)->toContain('2024');
    });

    test('returns null for blank state', function () {
        $column = makeMountedColumn(ColumnType::DATE);

        expect($column->formatState(null))->toBeNull();
        expect($column->formatState(''))->toBeNull();
    });
});

describe('VirtualColumn defensiveness', function () {
    test('virtual DATE column renders raw state for non-parseable text', function () {
        $model = new class extends Model
        {
            protected $table = 'users';
        };

        $columnData = new ColumnData(
            field: 'virtual_field',
            label: 'Virtual',
            type: ColumnType::DATE,
        );

        $column = app(VirtualColumn::class)->make($model, $columnData);
        $table = (new MinimalTableProvider)->getTable();
        $table->columns([$column]);
        $mounted = $table->getColumns()[$column->getName()];

        expect($mounted->formatState('Jane Doe'))->toBe('Jane Doe');
    });

    test('virtual DATE_TIME column renders raw state for non-parseable text', function () {
        $model = new class extends Model
        {
            protected $table = 'users';
        };

        $columnData = new ColumnData(
            field: 'virtual_field',
            label: 'Virtual',
            type: ColumnType::DATE_TIME,
        );

        $column = app(VirtualColumn::class)->make($model, $columnData);
        $table = (new MinimalTableProvider)->getTable();
        $table->columns([$column]);
        $mounted = $table->getColumns()[$column->getName()];

        expect($mounted->formatState('Giovani Heathcote'))->toBe('Giovani Heathcote');
    });
});

describe('CalculatedColumn defensiveness', function () {
    test('calculated DATE column renders raw state for non-parseable text', function () {
        $column = TextColumn::make('calculated_field');
        SafeDateFormatter::apply($column, ColumnType::DATE);

        $table = (new MinimalTableProvider)->getTable();
        $table->columns([$column]);
        $mounted = $table->getColumns()['calculated_field'];

        expect($mounted->formatState('Jane Doe'))->toBe('Jane Doe');
    });

    test('calculated DATE_TIME column renders raw state for non-parseable text', function () {
        $column = TextColumn::make('calculated_field_dt');
        SafeDateFormatter::apply($column, ColumnType::DATE_TIME);

        $table = (new MinimalTableProvider)->getTable();
        $table->columns([$column]);
        $mounted = $table->getColumns()['calculated_field_dt'];

        expect($mounted->formatState('Giovani Heathcote'))->toBe('Giovani Heathcote');
    });

    test('full-stack: calculated DATE column through CalculatedColumn::make handles non-parseable text', function () {
        $model = new class extends Model
        {
            protected $table = 'users';
        };

        $expression = new CalculatedFieldExpression(
            leftOperand: 'price',
            operation: CalculatedFieldOperation::ADD,
            rightOperand: 'tax',
            leftOperandType: 'column',
            rightOperandType: 'column',
            leftOperandLabel: 'Price',
            rightOperandLabel: 'Tax',
        );

        $columnData = new ColumnData(
            field: 'total',
            label: 'Total',
            type: ColumnType::DATE,
            classification: ColumnClassification::CALCULATED,
            calculatedExpression: $expression,
        );

        $column = app(CalculatedColumn::class)->make($model, $columnData);

        $table = (new MinimalTableProvider)->getTable();
        $table->columns([$column]);
        $mounted = $table->getColumns()[$column->getName()];

        expect($mounted->formatState('Jane Doe'))->toBe('Jane Doe');
    });
});

describe('AggregateColumnFormatter defensiveness', function () {
    test('aggregate MIN/MAX DATE column renders raw state for non-parseable text', function () {
        $column = TextColumn::make('agg_date');
        SafeDateFormatter::apply($column, ColumnType::DATE);

        $table = (new MinimalTableProvider)->getTable();
        $table->columns([$column]);
        $mounted = $table->getColumns()['agg_date'];

        expect($mounted->formatState('Jane Doe'))->toBe('Jane Doe');
    });

    test('aggregate MIN/MAX DATE_TIME column renders raw state for non-parseable text', function () {
        $column = TextColumn::make('agg_dt');
        SafeDateFormatter::apply($column, ColumnType::DATE_TIME);

        $table = (new MinimalTableProvider)->getTable();
        $table->columns([$column]);
        $mounted = $table->getColumns()['agg_dt'];

        expect($mounted->formatState('Giovani Heathcote'))->toBe('Giovani Heathcote');
    });

    test('full-stack: MIN aggregate DATE column through AggregateColumnFormatter::format handles non-parseable text', function () {
        $column = TextColumn::make('agg_min_date');

        $columnData = new ColumnData(
            field: 'created_at',
            label: 'Earliest',
            type: ColumnType::DATE,
            aggregateFunction: AggregateFunction::MIN,
            relationship: 'orders',
            classification: ColumnClassification::AGGREGATE,
        );

        $formatter = app(AggregateColumnFormatter::class);
        $formatter->format($column, $columnData);

        $table = (new MinimalTableProvider)->getTable();
        $table->columns([$column]);
        $mounted = $table->getColumns()['agg_min_date'];

        expect($mounted->formatState('Jane Doe'))->toBe('Jane Doe');
    });
});

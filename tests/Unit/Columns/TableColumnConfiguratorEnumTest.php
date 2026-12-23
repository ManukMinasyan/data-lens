<?php

declare(strict_types=1);

use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Padmission\DataLens\Columns\Table\FieldColumnFactory;
use Padmission\DataLens\Columns\Table\TableColumnBuilder;
use Padmission\DataLens\Columns\Table\TableColumnConfigurator;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Services\ColumnTypeResolver;
use Padmission\DataLens\Tests\Database\Factories\CustomReportFactory;
use Padmission\DataLens\Tests\Fixtures\Enums\Priority;
use Padmission\DataLens\Tests\Fixtures\Enums\Status;
use Padmission\DataLens\Tests\Fixtures\Models\Ticket;

describe('TableColumnConfigurator handles enum columns', function () {

    it('adds formatStateUsing for fields cast to enum', function () {
        $model = new class extends Model
        {
            protected $table = 'users';

            protected function casts(): array
            {
                return [
                    'status' => Status::class,
                ];
            }
        };

        $columnData = new ColumnData(
            field: 'status',
            label: 'Status',
            type: ColumnType::TEXT,
            format: ['html' => true],
        );

        $column = TextColumn::make('status');
        $configurator = app(TableColumnConfigurator::class);
        $configurator->configure($model, $column, $columnData);

        $formatClosure = (new ReflectionObject($column))
            ->getProperty('formatStateUsing')
            ->getValue($column);

        expect($formatClosure)->not->toBeNull();
        expect($formatClosure(Status::Active))->toBe('Active');
    });

    it('converts all enum cases to label strings', function () {
        $model = new class extends Model
        {
            protected $table = 'users';

            protected function casts(): array
            {
                return [
                    'status' => Status::class,
                ];
            }
        };

        $columnData = new ColumnData(
            field: 'status',
            label: 'Status',
            type: ColumnType::TEXT,
            format: ['html' => true],
        );

        $column = TextColumn::make('status');
        $configurator = app(TableColumnConfigurator::class);
        $configurator->configure($model, $column, $columnData);

        $formatClosure = (new ReflectionObject($column))
            ->getProperty('formatStateUsing')
            ->getValue($column);

        expect($formatClosure(Status::Active))->toBe('Active')
            ->and($formatClosure(Status::Inactive))->toBe('Inactive')
            ->and($formatClosure(Status::Pending))->toBe('Pending');
    });

    it('passes through non-enum values unchanged', function () {
        $model = new class extends Model
        {
            protected $table = 'users';

            protected function casts(): array
            {
                return [
                    'status' => Status::class,
                ];
            }
        };

        $columnData = new ColumnData(
            field: 'status',
            label: 'Status',
            type: ColumnType::TEXT,
            format: ['html' => true],
        );

        $column = TextColumn::make('status');
        $configurator = app(TableColumnConfigurator::class);
        $configurator->configure($model, $column, $columnData);

        $formatClosure = (new ReflectionObject($column))
            ->getProperty('formatStateUsing')
            ->getValue($column);

        expect($formatClosure('plain string'))->toBe('plain string')
            ->and($formatClosure(null))->toBeNull();
    });

    it('does not add formatStateUsing for non-enum fields', function () {
        $model = new class extends Model
        {
            protected $table = 'users';

            protected function casts(): array
            {
                return [
                    'name' => 'string',
                ];
            }
        };

        $columnData = new ColumnData(
            field: 'name',
            label: 'Name',
            type: ColumnType::TEXT,
            format: ['html' => true],
        );

        $column = TextColumn::make('name');
        $configurator = app(TableColumnConfigurator::class);
        $configurator->configure($model, $column, $columnData);

        $formatClosure = (new ReflectionObject($column))
            ->getProperty('formatStateUsing')
            ->getValue($column);

        expect($formatClosure)->toBeNull();
    });

    it('handles relationship enum fields', function () {
        $relatedModel = new class extends Model
        {
            protected $table = 'posts';

            protected function casts(): array
            {
                return [
                    'status' => Status::class,
                ];
            }
        };

        $parentModel = new class extends Model
        {
            protected $table = 'users';

            public function post(): HasOne
            {
                return $this->hasOne(get_class($this->relatedModel));
            }

            public Model $relatedModel;
        };

        $parentModel->relatedModel = $relatedModel;

        $columnData = new ColumnData(
            field: 'status',
            label: 'Post Status',
            type: ColumnType::TEXT,
            relationship: 'post',
            format: ['html' => true],
        );

        $column = TextColumn::make('post.status');
        $configurator = app(TableColumnConfigurator::class);
        $configurator->configure($parentModel, $column, $columnData);

        $formatClosure = (new ReflectionObject($column))
            ->getProperty('formatStateUsing')
            ->getValue($column);

        expect($formatClosure)->not->toBeNull();
        expect($formatClosure(Status::Active))->toBe('Active');
    });
});

describe('enum fields are never rendered as boolean icon columns', function () {

    it('resolves an enum cast on a tinyint column to text rather than boolean', function () {
        expect(ColumnTypeResolver::resolve(new Ticket, 'priority'))->toBe(ColumnType::TEXT);
    });

    it('still resolves a genuine boolean field to boolean', function () {
        expect(ColumnTypeResolver::resolve(new Ticket, 'is_open'))->toBe(ColumnType::BOOLEAN);
    });

    it('builds a formattable column for an enum field a saved report still types as boolean', function () {
        $report = (new CustomReportFactory)->createSimple([
            'data_model' => Ticket::class,
            'columns' => [
                [
                    'field' => 'priority',
                    'label' => 'Priority',
                    'type' => ColumnType::BOOLEAN->value,
                ],
            ],
        ]);

        $column = TableColumnBuilder::all($report)[0];

        expect($column)->not->toBeInstanceOf(IconColumn::class);

        $formatClosure = (new ReflectionObject($column))
            ->getProperty('formatStateUsing')
            ->getValue($column);

        expect($formatClosure)->not->toBeNull()
            ->and($formatClosure(Priority::High))->toBe('High');
    });

    it('still builds an icon column for a genuine boolean field', function () {
        $report = (new CustomReportFactory)->createSimple([
            'data_model' => Ticket::class,
            'columns' => [
                [
                    'field' => 'is_open',
                    'label' => 'Is Open',
                    'type' => ColumnType::BOOLEAN->value,
                ],
            ],
        ]);

        expect(TableColumnBuilder::all($report)[0])->toBeInstanceOf(IconColumn::class);
    });

    it('formats an enum column on a related model even when typed as boolean', function () {
        $columnData = new ColumnData(
            field: 'priority',
            label: 'Ticket Priority',
            type: ColumnType::BOOLEAN,
            relationship: 'ticket',
        );

        $parentModel = new class extends Model
        {
            protected $table = 'users';

            public function ticket(): HasOne
            {
                return $this->hasOne(Ticket::class);
            }
        };

        $column = app(FieldColumnFactory::class)->create($columnData, $parentModel);

        expect($column)->not->toBeInstanceOf(IconColumn::class);

        $formatClosure = (new ReflectionObject($column))
            ->getProperty('formatStateUsing')
            ->getValue($column);

        expect($formatClosure)->not->toBeNull()
            ->and($formatClosure(Priority::Low))->toBe('Low');
    });
});

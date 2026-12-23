<?php

declare(strict_types=1);

use Filament\Support\Contracts\TranslatableContentDriver;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Model;
use Livewire\Component;
use Padmission\DataLens\Columns\Table\TableColumnConfigurator;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Tests\Fixtures\Enums\Status;
use Padmission\DataLens\Tests\Fixtures\Models\User;

function mountColumnToTable(Column $column): Column
{
    $livewire = new class extends Component implements HasTable
    {
        use InteractsWithTable;

        public function table(Table $table): Table
        {
            return $table->query(User::query());
        }

        public function makeFilamentTranslatableContentDriver(): ?TranslatableContentDriver
        {
            return null;
        }

        public function render(): string
        {
            return '<div></div>';
        }
    };

    $table = $livewire->table(Table::make($livewire));

    (function () use ($table): void {
        $this->table = $table;
    })->call($livewire);

    return $column->table($table);
}

function arrayCastRecord(string $field, mixed $value): Model
{
    $model = new class extends Model
    {
        protected $table = 'users';

        protected function casts(): array
        {
            return [
                'phones' => 'array',
                'address' => 'array',
                'tags' => 'array',
                'flags' => 'array',
                'amounts' => 'array',
                'meta' => 'object',
                'bag' => AsArrayObject::class,
                'items' => AsCollection::class,
                'statuses' => AsEnumCollection::of(Status::class),
                'status' => Status::class,
            ];
        }
    };

    $model->setRawAttributes(['id' => 1, $field => is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR)]);

    return $model;
}

function renderConfiguredColumn(Model $record, string $field, ColumnType $type = ColumnType::TEXT, array $format = []): string
{
    $column = mountColumnToTable(TextColumn::make($field))->record($record);

    app(TableColumnConfigurator::class)->configure(
        dataModel: $record,
        column: $column,
        columnData: new ColumnData(
            field: $field,
            label: ucfirst($field),
            type: $type,
            format: $format,
        ),
    );

    return $column->toEmbeddedHtml();
}

it('renders a field cast to a list of arrays instead of crashing', function () {
    $record = arrayCastRecord('phones', [
        ['number' => '(555) 123-4567', 'type' => 'Mobile', 'extension' => null],
        ['number' => '(555) 987-6543', 'type' => 'Home', 'extension' => '12'],
    ]);

    $html = renderConfiguredColumn($record, 'phones');

    expect($html)->toContain('(555) 123-4567 — Mobile')
        ->and($html)->toContain('(555) 987-6543 — Home — 12');
});

it('renders a field cast to a single nested array', function () {
    $record = arrayCastRecord('address', [
        ['street' => '1 Main St', 'city' => 'Phoenix'],
    ]);

    expect(renderConfiguredColumn($record, 'address'))->toContain('1 Main St — Phoenix');
});

it('renders a field cast to a bare associative array', function () {
    $record = arrayCastRecord('address', ['street' => '1 Main St', 'city' => 'Phoenix']);

    // Arr::wrap() leaves an associative array alone, so Filament sees its scalar values as
    // separate list items and joins them itself — the normaliser is never reached.
    expect(renderConfiguredColumn($record, 'address'))->toContain('1 Main St, Phoenix');
});

it('leaves a flat list of scalars rendering as a list', function () {
    $record = arrayCastRecord('tags', ['alpha', 'beta']);

    // Filament's own list join, not the normaliser's ' — ' — proves each scalar stays its
    // own state item rather than being collapsed into one string.
    expect(renderConfiguredColumn($record, 'tags'))->toContain('alpha, beta')
        ->and(renderConfiguredColumn($record, 'tags'))->not->toContain('alpha — beta');
});

it('leaves scalar state untouched', function () {
    $record = arrayCastRecord('name', 'Matt Schnars');

    expect(renderConfiguredColumn($record, 'name'))->toContain('Matt Schnars');
});

it('leaves enum-cast fields to the enum label formatter', function () {
    // An enum cast implements neither CastsAttributes nor Castable, so the normaliser is
    // never registered for it and the enum branch is the only formatter in play.
    $record = arrayCastRecord('status', Status::Active->value);

    expect(renderConfiguredColumn($record, 'status'))->toContain('Active');
});

it('lets format settings win over the normaliser on an array-cast field', function () {
    $record = arrayCastRecord('amounts', [1000, 2000]);

    // divide_by installs its own formatter after the normaliser. It returns the array
    // untouched, which puts Filament's own is_array() json_encode() guard back in play —
    // the point being that it must not crash.
    $html = renderConfiguredColumn($record, 'amounts', ColumnType::NUMBER, ['divide_by' => 100]);

    expect($html)->toBeString()
        ->and($html)->not->toContain('Argument #1');
});

it('renders a field cast to a stdClass without crashing', function () {
    $record = arrayCastRecord('meta', ['street' => '1 Main St', 'city' => 'Phoenix']);

    expect(renderConfiguredColumn($record, 'meta'))->toContain('1 Main St — Phoenix');
});

it('renders framework array casts that are Castable rather than CastsAttributes', function () {
    $bag = arrayCastRecord('bag', [['label' => 'Primary', 'value' => 'A']]);
    $items = arrayCastRecord('items', [['label' => 'Secondary', 'value' => 'B']]);

    expect(renderConfiguredColumn($bag, 'bag'))->toContain('Primary — A')
        ->and(renderConfiguredColumn($items, 'items'))->toContain('Secondary — B');
});

it('renders enum labels for an AsEnumCollection cast instead of an empty cell', function () {
    // fieldCastMayProduceArray() matches AsEnumCollection via Castable, so the
    // normaliser is registered — it must map the enum instances to their labels
    // rather than dropping every non-scalar value.
    $record = arrayCastRecord('statuses', [Status::Active->value, Status::Pending->value]);

    $html = renderConfiguredColumn($record, 'statuses');

    expect($html)->toContain('Active')
        ->and($html)->toContain('Pending');
});

it('renders booleans inside a nested array as yes / no', function () {
    $record = arrayCastRecord('flags', [['enabled' => false, 'primary' => true]]);

    $html = renderConfiguredColumn($record, 'flags');

    expect($html)->toContain(__('data-lens::data-lens.no'))
        ->and($html)->toContain(__('data-lens::data-lens.yes'));
});

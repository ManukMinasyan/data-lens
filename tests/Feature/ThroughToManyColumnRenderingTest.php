<?php

declare(strict_types=1);

use Filament\Support\Contracts\TranslatableContentDriver;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Component;
use Padmission\DataLens\Columns\Table\TableColumnConfigurator;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Services\ColumnFormattingService;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

function mountThroughToManyColumnToTable(Column $column): Column
{
    $livewire = new class extends Component implements HasTable
    {
        use InteractsWithTable;

        public function table(Table $table): Table
        {
            return $table->query(Order::query());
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

it('renders a simple column whose path traverses a to-many parent', function (): void {
    $author = User::factory()->create(['name' => 'Jane Locator']);
    Post::factory()->count(2)->create(['user_id' => $author->id]);
    $order = Order::factory()->create(['user_id' => $author->id]);

    $columnData = ColumnData::from([
        'relationship' => 'user.posts.user',
        'field' => 'name',
        'label' => 'Author Name',
        'type' => 'text',
        'classification' => ColumnClassification::SIMPLE->value,
    ]);

    $configurator = new TableColumnConfigurator(app(ColumnFormattingService::class));
    $column = TextColumn::make($configurator->getFieldName($columnData));
    $configurator->configure(new Order, $column, $columnData);
    mountThroughToManyColumnToTable($column);

    $column->record(Order::query()->whereKey($order->id)->firstOrFail());

    expect(collect($column->getState())->flatten()->all())->toContain('Jane Locator');
});

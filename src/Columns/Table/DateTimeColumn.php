<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Table;

use Filament\Tables\Columns\Column as BaseColumn;
use Filament\Tables\Columns\TextColumn as BaseTextColumn;
use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Support\SafeDateFormatter;

class DateTimeColumn implements ColumnInterface
{
    public function __construct(
        private readonly TableColumnConfigurator $configurator
    ) {}

    public function make(Model $dataModel, ColumnData $columnData): BaseColumn
    {
        $column = BaseTextColumn::make($columnData->field);

        SafeDateFormatter::apply($column, $columnData->type);

        return $this->configurator->configure(
            dataModel: $dataModel,
            column: $column,
            columnData: $columnData
        );
    }
}

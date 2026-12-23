<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Table;

use Filament\Tables\Columns\Column as BaseColumn;
use Filament\Tables\Columns\TextColumn as BaseTextColumn;
use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Data\ColumnData;

class TextColumn implements ColumnInterface
{
    public function __construct(
        private readonly TableColumnConfigurator $configurator
    ) {}

    public function make(Model $dataModel, ColumnData $columnData): BaseColumn
    {
        return $this->configurator->configure(
            dataModel: $dataModel,
            column: BaseTextColumn::make($columnData->field),
            columnData: $columnData,
            isSearchable: true,
        );
    }
}

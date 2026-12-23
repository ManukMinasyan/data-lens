<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Table;

use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\IconColumn as BaseIconColumn;
use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Data\ColumnData;

class IconColumn implements ColumnInterface
{
    public function __construct(
        private readonly TableColumnConfigurator $configurator
    ) {}

    public function make(Model $dataModel, ColumnData $columnData): Column
    {
        $column = BaseIconColumn::make($columnData->field)->boolean();

        return $this->configurator->configure(
            dataModel: $dataModel,
            column: $column,
            columnData: $columnData,
        );
    }
}

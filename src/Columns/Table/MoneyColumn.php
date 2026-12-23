<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Table;

use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\TextColumn as BaseTextColumn;
use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Data\ColumnData;
use UnitEnum;

class MoneyColumn implements ColumnInterface
{
    public function __construct(
        private readonly TableColumnConfigurator $configurator
    ) {}

    public function make(Model $dataModel, ColumnData $columnData): Column
    {
        $column = BaseTextColumn::make($columnData->field)->money()
            ->getStateUsing(function ($column) {
                $state = $column->getStateFromRecord();

                return $state instanceof UnitEnum ? $state->name : $state;
            });

        return $this->configurator->configure(
            dataModel: $dataModel,
            column: $column,
            columnData: $columnData,
            isSearchable: true,
        );
    }
}

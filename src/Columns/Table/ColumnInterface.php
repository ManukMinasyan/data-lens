<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Table;

use Filament\Tables\Columns\Column;
use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Data\ColumnData;

interface ColumnInterface
{
    public function make(Model $dataModel, ColumnData $columnData): Column;
}

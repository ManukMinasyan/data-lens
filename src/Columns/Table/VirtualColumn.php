<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Table;

use Filament\Tables\Columns\Column as BaseColumn;
use Filament\Tables\Columns\IconColumn as BaseIconColumn;
use Filament\Tables\Columns\TextColumn as BaseTextColumn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Data\VirtualColumnDefinition;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Services\ColumnFormattingService;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Services\VirtualColumnQueryModifier;
use Padmission\DataLens\Support\SafeDateFormatter;

class VirtualColumn implements ColumnInterface
{
    public function __construct(
        private readonly ColumnFormattingService $columnFormattingService
    ) {}

    public function make(Model $dataModel, ColumnData $columnData): BaseColumn
    {
        $virtualKey = ModelService::getVirtualColumnKey($columnData->field);
        $alias = VirtualColumnQueryModifier::getAlias($virtualKey);

        $definitions = ModelService::getVirtualColumnDefinitions($dataModel::class);
        $definition = $definitions[$virtualKey] ?? null;

        $column = $this->createColumnByType($alias, $columnData, $definition);

        $column->label($columnData->label);

        if ($definition?->isSortable()) {
            $column->sortable(
                query: fn (Builder $query, string $direction): Builder => $query->orderBy($alias, $direction)
            );
        } else {
            $column->sortable(false);
        }

        $column->searchable(false);

        if ($columnData->format !== null && $columnData->format !== []) {
            $this->columnFormattingService->applyFormatSettings($column, $columnData->format, $columnData->type);
        }

        return $column;
    }

    private function createColumnByType(
        string $alias,
        ColumnData $columnData,
        ?VirtualColumnDefinition $definition
    ): BaseTextColumn | BaseIconColumn {
        $type = $definition?->getType() ?? $columnData->type;

        if ($type === ColumnType::DATE || $type === ColumnType::DATE_TIME) {
            $column = BaseTextColumn::make($alias);
            SafeDateFormatter::apply($column, $type);

            return $column;
        }

        return match ($type) {
            ColumnType::BOOLEAN => BaseIconColumn::make($alias)->boolean(),
            ColumnType::BADGE => BaseTextColumn::make($alias)->badge(),
            ColumnType::MONEY => BaseTextColumn::make($alias)->money(),
            default => BaseTextColumn::make($alias),
        };
    }
}

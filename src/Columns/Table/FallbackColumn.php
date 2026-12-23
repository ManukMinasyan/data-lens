<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Table;

use Filament\Tables\Columns\Column as BaseColumn;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Services\ColumnFormattingService;
use Padmission\DataLens\Support\FallbackColumnNaming;
use Padmission\DataLens\Support\SafeDateFormatter;

class FallbackColumn implements ColumnInterface
{
    public function __construct(
        private readonly ColumnFormattingService $columnFormattingService
    ) {}

    public function make(Model $dataModel, ColumnData $columnData): BaseColumn
    {
        $columnName = FallbackColumnNaming::alias($columnData);

        $column = $this->createColumnByType($columnName, $columnData);

        $column->searchable(false)
            ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy($columnName, $direction))
            ->label($columnData->label);

        if ($columnData->format !== null && $columnData->format !== []) {
            $this->columnFormattingService->applyFormatSettings($column, $columnData->format, $columnData->type);
        }

        return $column;
    }

    private function createColumnByType(string $columnName, ColumnData $columnData): TextColumn | IconColumn
    {
        $hasFormatSettings = $columnData->format !== null && $columnData->format !== [];

        return match ($columnData->type) {
            ColumnType::BOOLEAN => IconColumn::make($columnName)->boolean(),
            ColumnType::BADGE => TextColumn::make($columnName)->badge(),
            ColumnType::MONEY => $this->createMoneyColumn($columnName, $columnData, $hasFormatSettings),
            ColumnType::DATE => $this->createDateColumn($columnName, $columnData, $hasFormatSettings, ColumnType::DATE),
            ColumnType::DATE_TIME => $this->createDateColumn($columnName, $columnData, $hasFormatSettings, ColumnType::DATE_TIME),
            default => TextColumn::make($columnName),
        };
    }

    private function createMoneyColumn(string $columnName, ColumnData $columnData, bool $hasFormatSettings): TextColumn
    {
        $column = TextColumn::make($columnName);

        if (! $hasFormatSettings || empty($columnData->format['currency'] ?? null)) {
            $column->money();
        }

        return $column;
    }

    private function createDateColumn(string $columnName, ColumnData $columnData, bool $hasFormatSettings, ColumnType $defaultFormat): TextColumn
    {
        $column = TextColumn::make($columnName);

        if (! $hasFormatSettings || (empty($columnData->format['date_format'] ?? null) && empty($columnData->format['date_format_custom'] ?? null))) {
            SafeDateFormatter::apply($column, $defaultFormat);
        }

        return $column;
    }
}

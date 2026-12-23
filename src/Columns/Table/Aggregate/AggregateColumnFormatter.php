<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Table\Aggregate;

use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Number;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Services\ColumnFormattingService;
use Padmission\DataLens\Support\SafeDateFormatter;
use Padmission\DataLens\Support\Utils;

/**
 * Handles formatting for aggregate columns based on their type and function
 */
class AggregateColumnFormatter
{
    public function __construct(
        private readonly ColumnFormattingService $columnFormattingService
    ) {}

    public function format(TextColumn $column, ColumnData $columnData, ?object $customField = null): void
    {
        if (! $columnData->aggregateFunction instanceof AggregateFunction) {
            return;
        }

        $format = $columnData->format !== null && is_array($columnData->format) ? $columnData->format : [];

        // Ensure money columns have a default currency if not explicitly set
        if ($columnData->type === ColumnType::MONEY && empty($format['currency'])) {
            $format['currency'] = Utils::getCurrentCurrency();
        }

        if ($format !== []) {
            $this->columnFormattingService->applyFormatSettings($column, $format, $columnData->type);
        } else {
            match ($columnData->aggregateFunction) {
                AggregateFunction::SUM, AggregateFunction::AVG => $this->formatSumAvg($column, $columnData, $columnData->format),
                AggregateFunction::MIN, AggregateFunction::MAX => $this->formatMinMax($column, $columnData, $columnData->format),
                AggregateFunction::COUNT, AggregateFunction::COUNT_DISTINCT => $this->formatCount($column),
                AggregateFunction::CONCATENATE => $this->formatConcatenate($column),
            };
        }

        $column->placeholder(__('data-lens::data-lens.columns.aggregate_placeholder'));
    }

    /**
     * Format columns with SUM or AVG functions
     */
    private function formatSumAvg(TextColumn $column, ColumnData $columnData, ?array $columnFormat): void
    {
        if ($columnData->type === ColumnType::MONEY) {
            $this->columnFormattingService->applyDefaultMoneyFormatting($column, $columnFormat);
        } elseif ($columnData->type === ColumnType::NUMBER) {
            $this->columnFormattingService->applyDefaultNumericFormatting($column, $columnFormat);
        } else {
            $this->applyDefaultNumberFormatting($column);
        }
    }

    /**
     * Format columns with MIN or MAX functions
     */
    private function formatMinMax(TextColumn $column, ColumnData $columnData, ?array $columnFormat): void
    {
        match ($columnData->type) {
            ColumnType::DATE, ColumnType::DATE_TIME => SafeDateFormatter::apply($column, $columnData->type),
            ColumnType::MONEY => $this->columnFormattingService->applyDefaultMoneyFormatting($column, $columnFormat),
            ColumnType::NUMBER => $this->columnFormattingService->applyDefaultNumericFormatting($column, $columnFormat),
            default => $this->applyDefaultNumberFormatting($column),
        };
    }

    /**
     * Format count columns
     */
    private function formatCount(TextColumn $column): void
    {
        $column->formatStateUsing(fn ($state) => $state === null ? '0' : Number::format((int) $state, 0));
    }

    private function formatConcatenate(TextColumn $column): void
    {
        $column->formatStateUsing(fn ($state) => $state);
    }

    /**
     * Apply default number formatting
     */
    private function applyDefaultNumberFormatting(TextColumn $column): void
    {
        $column->formatStateUsing(function ($state) {
            if ($state === null) {
                return '0';
            }

            return is_numeric($state) ? Number::format((float) $state, 2) : $state;
        });
    }
}

<?php

declare(strict_types=1);

namespace Padmission\DataLens\Resources\CustomReportResource\RelationManagers;

use Archilex\AdvancedTables\Filters\AdvancedFilter;
use Filament\Tables\Table;
use Padmission\DataLens\Columns\Table\TableColumnBuilder;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnClassification;

class ResultsRelationManagerWithFilters extends ResultsRelationManager
{
    public function table(Table $table): Table
    {
        return parent::table($table)
            ->filters([
                AdvancedFilter::make()
                    ->includeColumns()
                    ->excludeColumns($this->getVirtualColumnNames()),
            ]);
    }

    /**
     * @return array<int, string>
     */
    private function getVirtualColumnNames(): array
    {
        $report = $this->getOwnerRecord();
        $builtColumns = TableColumnBuilder::all($report);

        return TableColumnBuilder::keptColumnData($report)
            ->filter(
                fn (ColumnData $column): bool => $column->aggregateFunction instanceof AggregateFunction
                || $column->classification === ColumnClassification::CALCULATED
                || $column->classification === ColumnClassification::AGGREGATE
            )
            ->keys()
            ->map(fn (int $index): string => $builtColumns[$index]->getName())
            ->values()
            ->toArray();
    }

    public function resetActiveViewsIfRequired(): void {}
}

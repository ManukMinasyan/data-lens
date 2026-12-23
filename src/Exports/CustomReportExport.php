<?php

declare(strict_types=1);

namespace Padmission\DataLens\Exports;

use Filament\Tables\Columns\Column;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\SerializesModels;
use Padmission\DataLens\Columns\Table\TableColumnBuilder;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\ReportContext;
use Padmission\DataLens\Exports\Concerns\NormalizesExportValues;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\ReportDataService;
use Padmission\DataLens\Support\ColumnStateFormatter;

class CustomReportExport
{
    use NormalizesExportValues;
    use SerializesModels;

    private ?Builder $query = null;

    private ?array $columns = null;

    private ?array $headings = null;

    public function __construct(
        protected CustomReport $report,
        protected ?string $format = null,
        protected ReportContext $context = ReportContext::EXPORT
    ) {
        //
    }

    public function getReport(): CustomReport
    {
        return $this->report;
    }

    public function query(): Builder
    {
        if (! $this->query instanceof Builder) {
            $this->buildQuery();
        }

        return $this->query;
    }

    public function headings(): array
    {
        if ($this->headings === null) {
            $this->buildHeadings();
        }

        return $this->headings;
    }

    public function map(Model | array $record): array
    {
        if ($this->columns === null) {
            $this->buildColumns();
        }

        $row = [];

        foreach ($this->columns as $column) {
            $row[] = $this->extractColumnValue($column, $record);
        }

        return $row;
    }

    private function buildQuery(): void
    {
        $reportDataService = app(ReportDataService::class);
        $this->query = $reportDataService->buildQuery($this->report);
    }

    private function buildColumns(): void
    {
        $tableProvider = new MinimalTableProvider;
        $table = $tableProvider->getTable();

        $columns = TableColumnBuilder::all($this->report);
        $table->columns($columns);

        $this->columns = array_values($table->getColumns());
    }

    private function buildHeadings(): void
    {
        $this->headings = TableColumnBuilder::keptColumnData($this->report)
            ->map($this->getColumnHeading(...))
            ->all();
    }

    private function getColumnHeading(ColumnData $columnData): string
    {
        if ($this->shouldUseAliasForExport($columnData)) {
            return $columnData->alias->alias;
        }

        return $columnData->label;
    }

    private function shouldUseAliasForExport(ColumnData $columnData): bool
    {
        if (blank($columnData->alias?->alias)) {
            return false;
        }

        return match ($this->context) {
            ReportContext::SCHEDULE => $columnData->alias->use_for_schedules,
            ReportContext::EXPORT => $columnData->alias->use_for_exports,
            default => false,
        };
    }

    private function extractColumnValue(Column $column, Model | array $record): mixed
    {
        $column->record($record);

        $state = ColumnStateFormatter::format($column, $column->getState());

        return $this->normalizeValue($state);
    }
}

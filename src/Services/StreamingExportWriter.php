<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Illuminate\Database\Eloquent\Builder;
use Padmission\DataLens\Concerns\NormalizesCsvValues;
use Padmission\DataLens\Concerns\WritesSpreadsheetRows;
use Padmission\DataLens\Exports\CustomReportExport;
use Padmission\DataLens\Support\KeyTiebreaker;
use RuntimeException;
use Spatie\SimpleExcel\SimpleExcelWriter;

class StreamingExportWriter
{
    use NormalizesCsvValues;
    use WritesSpreadsheetRows;

    private const int PAGE_SIZE = 2500;

    private const array UNSORTABLE_COLUMN_TYPES = ['json', 'xml', 'ntext', 'image', 'geometry', 'geography', 'point'];

    public function write(
        CustomReportExport $export,
        string $tempPath,
        int | string | null $fromId = null,
        int | string | null $toId = null,
        bool $includeHeaders = true,
    ): int {
        // Exports are always primary-key ordered: keyset paging needs the key as
        // the only sort, and any order a custom export class adds is dropped.
        $query = $export->query()->reorder();

        if (! KeyTiebreaker::hasUsableKey($query)) {
            // A range job that ignored its bounds would write the whole table into its part.
            if ($fromId !== null || $toId !== null) {
                throw new RuntimeException('The export key stopped being usable, so an id range cannot be written.');
            }

            return $this->writeRows($this->orderByEveryColumn($query)->lazy(self::PAGE_SIZE), $export, $tempPath, $includeHeaders);
        }

        $qualifiedKeyName = $query->getModel()->getQualifiedKeyName();

        if ($fromId !== null) {
            $query->where($qualifiedKeyName, '>=', $fromId);
        }

        if ($toId !== null) {
            $query->where($qualifiedKeyName, '<=', $toId);
        }

        return $this->writeRows(
            $query->lazyById(self::PAGE_SIZE, $qualifiedKeyName, $query->getModel()->getKeyName()),
            $export,
            $tempPath,
            $includeHeaders,
        );
    }

    /**
     * A table with no usable key can't be keyset paged. Sorting by every column
     * still makes offset pages stable, because rows that tie are identical.
     */
    private function orderByEveryColumn(Builder $query): Builder
    {
        $model = $query->getModel();
        $connection = $model->getConnection();
        $unsortableTypes = $connection->getDriverName() === 'sqlsrv'
            ? [...self::UNSORTABLE_COLUMN_TYPES, 'text']
            : self::UNSORTABLE_COLUMN_TYPES;

        foreach ($connection->getSchemaBuilder()->getColumns($model->getTable()) as $column) {
            if (! in_array(strtolower($column['type_name']), $unsortableTypes, true)) {
                $query->orderBy($model->qualifyColumn($column['name']));
            }
        }

        return $query;
    }

    private function writeRows(iterable $records, CustomReportExport $export, string $tempPath, bool $includeHeaders): int
    {
        $writer = SimpleExcelWriter::create($tempPath)->noHeaderRow();

        if ($includeHeaders) {
            $this->addSpreadsheetRow($writer, array_map($this->normalizeForCsv(...), $export->headings()));
        }

        $rows = 0;

        foreach ($records as $record) {
            $row = array_map($this->normalizeForCsv(...), $export->map($record));
            $this->addSpreadsheetRow($writer, array_values($row));
            $rows++;
        }

        $writer->close();

        return $rows;
    }
}

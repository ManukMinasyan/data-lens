<?php

declare(strict_types=1);

namespace Padmission\DataLens\Concerns;

use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Spatie\SimpleExcel\SimpleExcelWriter;

trait WritesSpreadsheetRows
{
    // Excel's per-cell limit, counted in UTF-16 units: an emoji counts as two.
    private const int XLSX_MAX_CELL_CHARACTERS = 32767;

    /** @param  array<int, string>  $row */
    protected function addSpreadsheetRow(SimpleExcelWriter $writer, array $row): void
    {
        if ($writer->getWriter() instanceof XlsxWriter) {
            $row = array_map($this->cutToExcelCellLimit(...), $row);
        }

        $writer->addRow($row);
    }

    // openspout counts code points, so it lets through emoji text that Excel then reports as a damaged file.
    private function cutToExcelCellLimit(string $value): string
    {
        if (strlen($value) <= self::XLSX_MAX_CELL_CHARACTERS) {
            return $value;
        }

        $utf16 = mb_convert_encoding($value, 'UTF-16LE', 'UTF-8');

        // mb_strcut takes bytes and never splits a surrogate pair.
        return mb_convert_encoding(mb_strcut($utf16, 0, self::XLSX_MAX_CELL_CHARACTERS * 2, 'UTF-16LE'), 'UTF-8', 'UTF-16LE');
    }
}

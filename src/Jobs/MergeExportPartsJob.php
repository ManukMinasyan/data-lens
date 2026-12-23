<?php

declare(strict_types=1);

namespace Padmission\DataLens\Jobs;

use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Padmission\DataLens\Concerns\BindsExportTenant;
use Padmission\DataLens\Concerns\NormalizesCsvValues;
use Padmission\DataLens\Concerns\StoresExportFiles;
use Padmission\DataLens\Concerns\WritesSpreadsheetRows;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\ExportFormat;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\DataLensExport;
use Padmission\DataLens\Services\ExportContext;
use Padmission\DataLens\Support\Utils;
use RuntimeException;
use Spatie\SimpleExcel\SimpleExcelWriter;
use Throwable;

class MergeExportPartsJob implements ShouldQueue
{
    use BindsExportTenant;
    use Dispatchable;
    use InteractsWithQueue;
    use NormalizesCsvValues;
    use Queueable;
    use SerializesModels;
    use StoresExportFiles;
    use WritesSpreadsheetRows;

    private const string UTF8_BOM = "\xEF\xBB\xBF";

    public int $timeout = 600;

    // Waiting for parts is a release, not an exception, so only real errors
    // count against this. The wait itself is bounded by retryUntil().
    public int $maxExceptions = 3;

    /** @var list<int> */
    public array $backoff = [10, 30, 60, 120, 300];

    public function __construct(
        public DataLensExport $export,
        public int $partsCount,
    ) {
        $this->bindExportTenant($export);
        $this->configureQueue();
    }

    protected function configureQueue(): void
    {
        $queue = config('data-lens.exports.queue');
        if (! in_array($queue, [null, '', '0'], true)) {
            $this->onQueue($queue);
        }

        $connection = config('data-lens.exports.queue_connection');
        if (filled($connection)) {
            $this->onConnection($connection);
        }
    }

    // A range job killed at its timeout comes back only after the queue's
    // visibility timeout (above 3600s), so a fixed number of tries can give up
    // on an export that is still running. The stale sweep fails it after this
    // window anyway.
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(max(1, (int) config('data-lens.exports.stale_after_minutes', 360)));
    }

    public function handle(): void
    {
        $this->applyExportTenantContext();

        if ($this->exportIsFinished()) {
            if ($this->export->status === ExportStatus::Failed) {
                self::deleteParts($this->export, $this->partsCount);
            }

            return;
        }

        // A redelivered range job can end the batch early and fire this merge
        // before the last part is written.
        if ($this->export->exists && ! $this->export->hasRecordedEveryPart($this->partsCount)) {
            $this->release($this->backoff[min($this->attempts(), count($this->backoff)) - 1]);

            return;
        }

        $report = $this->export->customReport ?? throw new RuntimeException('Export report is unavailable.');

        // Access can be revoked after the last part is written; the merged file
        // and its download link must not reach that user.
        try {
            $report = app(ExportContext::class)->run($report, $this->export->user_id, fn (CustomReport $report): CustomReport => $report);
        } catch (AuthorizationException $exception) {
            $this->fail($exception);

            return;
        }

        if ($this->export->reportChangedSince($report)) {
            $this->fail(new RuntimeException('The report was edited while it was exporting. Export it again.'));

            return;
        }

        // The request checked the cap against its own count; rows added since
        // then are only known once the parts are written.
        if ($this->exceedsXlsxCap()) {
            $this->fail(new RuntimeException('Row count exceeds the XLSX export limit'));

            return;
        }

        if (! $this->claimForMerge()) {
            return;
        }

        $filePath = $this->export->file_path;

        if ($filePath === null) {
            throw new RuntimeException('DataLensExport is missing a file_path to merge into.');
        }

        $format = ExportFormat::tryFrom(strtolower($this->export->format));

        if ($format === null) {
            throw new RuntimeException("Unsupported export format: {$this->export->format}");
        }

        $storage = Storage::disk(Utils::getStorageDisk());
        $tempPath = sys_get_temp_dir() . '/' . uniqid('export_merged_') . '.' . $format->value;
        $headings = array_map(
            $this->normalizeForCsv(...),
            DataLens::newCustomReportExport($report, $this->export->format)->headings(),
        );

        try {
            if ($format === ExportFormat::CSV) {
                $this->mergeCsv($storage, $tempPath, $headings);
            } elseif (! $this->mergeToXlsx($storage, $tempPath, $headings)) {
                $this->fail(new RuntimeException('Row count exceeds the XLSX export limit'));

                return;
            }

            $completedByThisJob = $this->storeCompletedMerge($tempPath, $filePath, $report);

            if ($completedByThisJob) {
                self::deleteParts($this->export, $this->partsCount, $storage);
                $this->notifyComplete($report);
            }
        } finally {
            if (file_exists($tempPath)) {
                unlink($tempPath);
            }
        }
    }

    private function exceedsXlsxCap(): bool
    {
        if (strtolower($this->export->format) !== 'xlsx') {
            return false;
        }

        return array_sum($this->export->processed_parts ?? []) > $this->xlsxCap();
    }

    private function xlsxCap(): int
    {
        return min((int) config('data-lens.exports.xlsx_max_rows', 250000), 1_048_575);
    }

    private function claimForMerge(): bool
    {
        if (! $this->export->exists) {
            $this->export->update(['status' => ExportStatus::Merging]);

            return true;
        }

        return $this->export->getConnection()->transaction(function (): bool {
            $export = $this->refreshExportForUpdate();

            if ($export->status->isTerminal()) {
                return false;
            }

            $export->update(['status' => ExportStatus::Merging]);
            $this->export = $export->fresh() ?? $export;

            return true;
        });
    }

    private function storeCompletedMerge(string $tempPath, string $filePath, CustomReport $report): bool
    {
        if ($this->exportIsFinished()) {
            return false;
        }

        // Uploaded before taking the row lock so a large upload never holds a
        // transaction open. The path is fixed per export, so a racing duplicate
        // only rewrites the same file; the lock below decides who completes.
        $this->storeExportFile($tempPath, $filePath, Utils::getStorageDisk());

        if (! $this->requesterCanStillView($report, $filePath)) {
            return false;
        }

        return $this->export->getConnection()->transaction(function (): bool {
            $export = $this->refreshExportForUpdate();

            if ($export->status->isTerminal()) {
                return false;
            }

            $export->update(['status' => ExportStatus::Completed]);
            $this->export = $export->fresh() ?? $export;

            return true;
        });
    }

    /** @param array<int, mixed> $headings */
    private function mergeCsv(Filesystem $storage, string $tempPath, array $headings): void
    {
        $out = fopen($tempPath, 'w');

        if ($out === false) {
            throw new RuntimeException('Failed to open merge temp file');
        }

        try {
            // Parts each carry their own UTF-8 BOM (stripped below at part
            // boundaries), so the merged file needs exactly one written here,
            // at the true start of the file, for Excel to read it correctly.
            $this->writeOrFail($out, self::UTF8_BOM);

            if (fputcsv($out, $headings, ',', '"', '') === false) {
                throw new RuntimeException('Failed to write CSV headings');
            }

            foreach ($this->partPaths() as $partPath) {
                $in = $storage->readStream($partPath);

                if ($in === null) {
                    throw new RuntimeException("Missing export part: {$partPath}");
                }

                $this->copyPartStream($in, $out);
                fclose($in);
            }
        } finally {
            fclose($out);
        }
    }

    /**
     * Each part is written independently by ExportRangeJob's CSV writer, which
     * prepends its own UTF-8 BOM. Concatenating parts raw would embed that BOM
     * mid-file, corrupting the first field of every part after the heading.
     * Only the true start of a part stream is checked, so a BOM byte sequence
     * occurring naturally within row data is left untouched.
     *
     * @param  resource  $in
     * @param  resource  $out
     */
    private function copyPartStream($in, $out): void
    {
        // fread() may return fewer than 3 bytes even when more data is
        // available (remote/S3-backed streams commonly do this), which would
        // split the BOM and leave a fragment mid-file. stream_get_contents()
        // loops internally until it fills the requested length.
        $lead = stream_get_contents($in, 3);

        if (! in_array($lead, [self::UTF8_BOM, false, ''], true)) {
            $this->writeOrFail($out, $lead);
        }

        $this->copyStreamOrFail($in, $out);
    }

    /** @param resource $stream */
    private function writeOrFail($stream, string $data): void
    {
        $offset = 0;
        $length = strlen($data);

        while ($offset < $length) {
            $written = fwrite($stream, substr($data, $offset));

            if ($written === false || $written === 0) {
                throw new RuntimeException('Failed to write export data');
            }

            $offset += $written;
        }
    }

    /**
     * @param  resource  $in
     * @param  resource  $out
     */
    private function copyStreamOrFail($in, $out): void
    {
        if (stream_copy_to_stream($in, $out) === false) {
            throw new RuntimeException('Failed to copy export part stream');
        }
    }

    // Counts rows as it writes them and stops past the XLSX cap: a redelivered
    // range job can rewrite a part with more rows than processed_parts records.
    /** @param array<int, mixed> $headings */
    private function mergeToXlsx(Filesystem $storage, string $tempPath, array $headings): bool
    {
        $writer = SimpleExcelWriter::create($tempPath)->noHeaderRow();
        $this->addSpreadsheetRow($writer, $headings);
        $rowsLeft = $this->xlsxCap();

        foreach ($this->partPaths() as $partPath) {
            $localPart = sys_get_temp_dir() . '/' . uniqid('export_part_read_') . '.csv';
            $in = $storage->readStream($partPath);

            if ($in === null) {
                throw new RuntimeException("Missing export part: {$partPath}");
            }

            $local = fopen($localPart, 'w');

            if ($local === false) {
                fclose($in);

                throw new RuntimeException('Failed to open local part temp file');
            }

            try {
                try {
                    $this->copyPartStream($in, $local);
                } finally {
                    fclose($in);
                    fclose($local);
                }

                $rowsLeft = $this->appendCsvRows($localPart, $writer, $rowsLeft);
            } finally {
                unlink($localPart);
            }

            if ($rowsLeft === null) {
                $writer->close();

                return false;
            }
        }

        $writer->close();

        return true;
    }

    // fgetcsv rather than SimpleExcelReader: before simple-excel 3.11.1 its
    // preserveEmptyRows() ignored CSV input, so a blank one-column row was dropped.
    private function appendCsvRows(string $csvPath, SimpleExcelWriter $writer, int $rowsLeft): ?int
    {
        $handle = fopen($csvPath, 'r');

        if ($handle === false) {
            throw new RuntimeException('Failed to open local part temp file');
        }

        try {
            while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
                if ($rowsLeft === 0) {
                    return null;
                }

                $this->addSpreadsheetRow($writer, array_map(fn (?string $value): string => $value ?? '', $row));
                $rowsLeft--;
            }
        } finally {
            fclose($handle);
        }

        return $rowsLeft;
    }

    /** @return list<string> */
    private function partPaths(): array
    {
        if ($this->partsCount === 0) {
            return [];
        }

        /** @var class-string<ExportRangeJob> $rangeJobClass */
        $rangeJobClass = DataLens::exportRangeJobClass();

        return array_map(
            fn (int $index): string => $rangeJobClass::partPath($this->export, $index),
            range(0, $this->partsCount - 1),
        );
    }

    private function notifyComplete(CustomReport $report): void
    {
        $user = $this->export->user;

        if ($user === null) {
            return;
        }

        $notifyJobClass = DataLens::notifyExportCompleteJobClass();

        // The merged file is stored and the export is already Completed by this
        // point. A dispatch failure here must not bubble into failed(), which
        // would flip a finished export back to Failed and strip its download state.
        try {
            // The link is bound to the tenant the rows were read under. A host's
            // ExportContext can read a report across tenants and bind none, which
            // the job's own tenant_key context would otherwise put on the link.
            app(ExportContext::class)->run($report, $this->export->user_id, function () use ($notifyJobClass, $user): void {
                // A PendingDispatch queues on destruct, so it must not outlive this context.
                dispatch(new $notifyJobClass($user, $this->export->file_path, $this->export->format));
            });
        } catch (Throwable $exception) {
            Log::error('[Export Merge] Completion notification could not be dispatched', [
                'export_id' => $this->export->getKey(),
                'error' => $exception->getMessage(),
            ]);
        }
    }

    public static function deleteParts(DataLensExport $export, ?int $partsCount, ?Filesystem $storage = null): void
    {
        $partsCount ??= 0;

        if ($partsCount <= 0) {
            return;
        }

        $storage ??= Storage::disk(Utils::getStorageDisk());

        /** @var class-string<ExportRangeJob> $rangeJobClass */
        $rangeJobClass = DataLens::exportRangeJobClass();

        foreach (range(0, $partsCount - 1) as $index) {
            try {
                $storage->delete($rangeJobClass::partPath($export, $index));
            } catch (Throwable) {
            }
        }
    }

    public function failed(Throwable $exception): void
    {
        if (! $this->export->markFailed($exception->getMessage())) {
            return;
        }

        Log::error('[Export Merge] Job failed', [
            'export_id' => $this->export->getKey(),
            'error' => $exception->getMessage(),
        ]);

        self::deleteParts($this->export, $this->partsCount);

        if ($this->export->user === null) {
            return;
        }

        $notifyJobClass = DataLens::notifyExportFailedJobClass();
        dispatch(new $notifyJobClass($this->export->user));
    }
}

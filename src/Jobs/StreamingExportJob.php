<?php

declare(strict_types=1);

namespace Padmission\DataLens\Jobs;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Padmission\DataLens\Concerns\BindsExportTenant;
use Padmission\DataLens\Concerns\StoresExportFiles;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\DataLensExport;
use Padmission\DataLens\Services\ExportContext;
use Padmission\DataLens\Services\StreamingExportWriter;
use Padmission\DataLens\Support\Utils;
use RuntimeException;
use Throwable;

class StreamingExportJob implements ShouldQueue
{
    use BindsExportTenant;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;
    use StoresExportFiles;

    public int $timeout = 3600;

    public int $tries = 3;

    public function __construct(
        public DataLensExport $export,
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

    public function handle(StreamingExportWriter $writer): void
    {
        $this->applyExportTenantContext();

        if ($this->exportIsFinished()) {
            return;
        }

        $filePath = $this->export->file_path;

        if ($filePath === null) {
            throw new RuntimeException('DataLensExport is missing a file_path to export into.');
        }

        $report = $this->export->customReport ?? throw new AuthorizationException('Export report is unavailable.');

        app(ExportContext::class)->run($report, $this->export->user_id, function (CustomReport $report) use ($writer, $filePath): void {
            $this->writeExport($writer, $report, $filePath);
        });
    }

    protected function writeExport(StreamingExportWriter $writer, CustomReport $report, string $filePath): void
    {
        $reportExport = DataLens::newCustomReportExport($report, $this->export->format);
        $extension = strtolower($this->export->format) === 'xlsx' ? 'xlsx' : 'csv';
        $tempPath = sys_get_temp_dir() . '/' . uniqid('export_') . '.' . $extension;

        try {
            $processedRows = $writer->write($reportExport, $tempPath);

            // The request checked the cap against its own count; rows added
            // since then are only known once they are written.
            if ($extension === 'xlsx' && $processedRows > min((int) config('data-lens.exports.xlsx_max_rows', 250000), 1_048_575)) {
                $this->fail(new RuntimeException('Row count exceeds the XLSX export limit'));

                return;
            }

            $completedByThisJob = $this->storeCompletedExport($tempPath, $filePath, $processedRows, $report);

            if ($completedByThisJob) {
                $this->notifyComplete();
            }
        } finally {
            if (file_exists($tempPath)) {
                unlink($tempPath);
            }
        }
    }

    private function storeCompletedExport(string $tempPath, string $filePath, int $processedRows, CustomReport $report): bool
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

        return $this->export->getConnection()->transaction(function () use ($processedRows): bool {
            $export = $this->refreshExportForUpdate();

            if ($export->status->isTerminal()) {
                return false;
            }

            $export->update(['status' => ExportStatus::Completed, 'processed_rows' => $processedRows]);
            $this->export = $export->fresh() ?? $export;

            return true;
        });
    }

    private function notifyComplete(): void
    {
        if ($this->export->user === null) {
            return;
        }

        $notifyJobClass = DataLens::notifyExportCompleteJobClass();

        // The file is stored and the export is already Completed by this point. A
        // dispatch failure here must not bubble into failed(), which would flip a
        // finished export back to Failed and strip its download state.
        try {
            dispatch(new $notifyJobClass($this->export->user, $this->export->file_path, $this->export->format));
        } catch (Throwable $exception) {
            Log::error('[Streaming Export] Completion notification could not be dispatched', [
                'export_id' => $this->export->getKey(),
                'error' => $exception->getMessage(),
            ]);
        }
    }

    public function failed(Throwable $exception): void
    {
        if (! $this->export->markFailed($exception->getMessage())) {
            return;
        }

        Log::error('[Streaming Export] Job failed', [
            'export_id' => $this->export->getKey(),
            'error' => $exception->getMessage(),
        ]);

        if ($this->export->user === null) {
            return;
        }

        $notifyJobClass = DataLens::notifyExportFailedJobClass();
        dispatch(new $notifyJobClass($this->export->user));
    }
}

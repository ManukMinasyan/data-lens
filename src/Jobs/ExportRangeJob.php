<?php

declare(strict_types=1);

namespace Padmission\DataLens\Jobs;

use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Padmission\DataLens\Concerns\BindsExportTenant;
use Padmission\DataLens\Concerns\StoresExportFiles;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\DataLensExport;
use Padmission\DataLens\Services\ExportContext;
use Padmission\DataLens\Services\StreamingExportWriter;
use Padmission\DataLens\Support\ExportPaths;
use Padmission\DataLens\Support\Utils;
use RuntimeException;

class ExportRangeJob implements ShouldQueue
{
    use Batchable;
    use BindsExportTenant;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;
    use StoresExportFiles;

    public int $timeout = 300;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [30, 120, 300];

    public function __construct(
        public DataLensExport $export,
        public int | string $fromId,
        public int | string $toId,
        public int $partIndex,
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

    public static function partPath(DataLensExport $export, int $partIndex): string
    {
        if (! $export->created_at instanceof CarbonInterface) {
            throw new RuntimeException('DataLensExport must be persisted before its part paths can be resolved.');
        }

        return ExportPaths::exportPart($export->getKey(), $export->created_at->format('Y-m-d'), $partIndex);
    }

    public function handle(StreamingExportWriter $writer): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $this->applyExportTenantContext();

        if ($this->exportIsFinished()) {
            return;
        }

        $report = $this->export->customReport ?? throw new AuthorizationException('Export report is unavailable.');

        app(ExportContext::class)->run($report, $this->export->user_id, function (CustomReport $report) use ($writer): void {
            if ($this->export->reportChangedSince($report)) {
                $this->fail(new RuntimeException('The report was edited while it was exporting. Export it again.'));

                return;
            }

            $this->writePart($writer, $report);
        });
    }

    protected function writePart(StreamingExportWriter $writer, CustomReport $report): void
    {
        $reportExport = DataLens::newCustomReportExport($report, $this->export->format);
        $tempPath = sys_get_temp_dir() . '/' . uniqid('export_part_') . '.csv';

        try {
            $rows = $writer->write($reportExport, $tempPath, $this->fromId, $this->toId, includeHeaders: false);
            $this->storeExportFile($tempPath, static::partPath($this->export, $this->partIndex), Utils::getStorageDisk());
            $this->recordProcessedRows($rows);
        } finally {
            if (file_exists($tempPath)) {
                unlink($tempPath);
            }
        }
    }

    private function recordProcessedRows(int $rows): void
    {
        $this->export->getConnection()->transaction(function () use ($rows): void {
            $export = $this->export->newQuery()->lockForUpdate()->findOrFail($this->export->getKey());

            if ($export->status === ExportStatus::Completed) {
                $this->export = $export;

                return;
            }
            $parts = $export->processed_parts ?? [];
            $previousRows = $parts[$this->partIndex] ?? 0;
            $parts[$this->partIndex] = $rows;

            $export->update([
                'processed_parts' => $parts,
                'processed_rows' => $export->processed_rows + $rows - $previousRows,
            ]);
        });
    }
}

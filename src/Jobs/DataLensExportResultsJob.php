<?php

declare(strict_types=1);

namespace Padmission\DataLens\Jobs;

use Illuminate\Bus\Batch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\DataLensExport;
use Padmission\DataLens\Services\ExportContext;
use Padmission\DataLens\Services\ExportRangePartitioner;
use Padmission\DataLens\Support\ExportPaths;
use Padmission\DataLens\Support\KeyTiebreaker;
use Padmission\DataLens\Support\Utils;
use Throwable;

class DataLensExportResultsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 600;

    public int | string | null $tenantId = null;

    public function __construct(
        public CustomReport $report,
        public string $format,
        public Model | Authenticatable $user,
        public string $fileName,
        public ?DataLensExport $export = null,
    ) {
        $this->tenantId = $report->getAttribute(Utils::getTenantKeyName());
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

    public function handle(ExportRangePartitioner $partitioner): void
    {
        app(ExportContext::class)->run($this->report, $this->user->getKey(), function (CustomReport $report, Model & Authenticatable $user) use ($partitioner): void {
            $this->report = $report;
            $this->user = $user;
            $this->dispatchExport($partitioner);
        });
    }

    protected function dispatchExport(ExportRangePartitioner $partitioner): void
    {
        $reportExport = DataLens::newCustomReportExport($this->report, $this->format);

        $this->export ??= $this->resolveActiveExport() ?? DataLensExport::create([
            'custom_report_id' => $this->report->getKey(),
            'user_type' => $this->user->getMorphClass(),
            'user_id' => $this->user->getKey(),
            'tenant_key' => Utils::isTenantEnabled() ? $this->report->getTenantKey() : null,
            'format' => $this->format,
            'status' => ExportStatus::Queued,
        ]);

        if (! $this->claimExport()) {
            return;
        }

        $stage = 'preparing';

        try {
            $this->startExport($reportExport, $partitioner, $stage);
        } catch (Throwable $exception) {
            if ($stage === 'preparing') {
                $this->export->update(['status' => ExportStatus::Queued]);

                throw $exception;
            }

            if ($stage !== 'dispatching') {
                throw $exception;
            }

            // A push can fail after some jobs were queued, so retrying could run
            // the export twice. Fail it once and tell the user instead.
            report($exception);

            if ($this->export->markFailed($exception->getMessage())) {
                $this->notifyFailed();
            }
        }
    }

    // Queues deliver at least once, so a second delivery must not split the
    // report again: only the delivery that moves the export off Queued runs.
    protected function claimExport(): bool
    {
        $claimed = $this->export->newQuery()
            ->whereKey($this->export->getKey())
            ->where('status', ExportStatus::Queued)
            ->update(['status' => ExportStatus::Exporting, 'updated_at' => now()]);

        $this->export->refresh();

        return $claimed === 1;
    }

    protected function startExport(object $reportExport, ExportRangePartitioner $partitioner, string &$stage): void
    {
        if (Utils::isTenantEnabled() && ($this->export->tenant_key === null || $this->export->tenant_key === '')) {
            $this->export->update(['tenant_key' => $this->report->getTenantKey()]);
            $this->export->refresh();
        }

        $this->tenantId = $this->export->tenant_key ?? $this->tenantId;

        $export = $this->export;

        $export->update([
            'file_path' => $export->file_path ?? ExportPaths::user(
                $this->user->getKey(),
                'export-' . $export->getKey() . '/' . $this->fileName,
            ),
            'report_fingerprint' => DataLensExport::fingerprintOf($this->report),
            'total_rows' => $export->total_rows > 0 ? $export->total_rows : $reportExport->query()->count(),
        ]);

        if ($this->exceedsXlsxCap($export)) {
            $stage = 'dispatched';

            if ($export->markFailed('Row count exceeds the XLSX export limit')) {
                $this->notifyFailed();
            }

            return;
        }

        // ID ranges need a key, so a keyless table is written by one sequential job.
        if (! KeyTiebreaker::hasUsableKey($reportExport->query())) {
            $jobClass = DataLens::streamingExportJobClass();
            $export->update(['processed_parts' => []]);
            $stage = 'dispatching';
            dispatch(new $jobClass($export));
            $stage = 'dispatched';

            return;
        }

        $ranges = $partitioner->partition($reportExport->query(), (int) config('data-lens.exports.chunk_rows', 25000));
        $rangeJobClass = DataLens::exportRangeJobClass();
        $mergeJobClass = DataLens::mergeExportPartsJobClass();
        $mergeJob = new $mergeJobClass($export, count($ranges));

        if ($ranges === []) {
            $export->update(['status' => ExportStatus::Merging, 'processed_parts' => []]);
            $stage = 'dispatching';
            dispatch($mergeJob);
            $stage = 'dispatched';

            return;
        }

        $jobs = collect($ranges)
            ->map(fn (array $range, int $index): object => new $rangeJobClass($export, $range['from'], $range['to'], $index))
            ->all();

        $user = $this->user;
        $exportRecord = $export;
        $partsCount = count($ranges);
        $notifyFailedJobClass = DataLens::notifyExportFailedJobClass();

        $pendingBatch = Bus::batch($jobs)
            ->name("data-lens-export-{$export->getKey()}")
            ->then(fn (): PendingDispatch => dispatch($mergeJob))
            ->catch(function (Batch $batch, Throwable $e) use ($exportRecord, $user, $partsCount, $notifyFailedJobClass): void {
                if (! $exportRecord->markFailed($e->getMessage())) {
                    return;
                }

                Log::error('[Export] Batch failed', ['export_id' => $exportRecord->getKey(), 'error' => $e->getMessage()]);
                DataLens::mergeExportPartsJobClass()::deleteParts($exportRecord, $partsCount);
                dispatch(new $notifyFailedJobClass($user));
            });

        if (filled($this->connection)) {
            $pendingBatch->onConnection($this->connection);
        }

        if (! in_array($this->queue, [null, '', '0'], true)) {
            $pendingBatch->onQueue($this->queue);
        }

        $export->update(['processed_parts' => []]);
        $stage = 'dispatching';
        $batch = $pendingBatch->dispatch();
        $stage = 'dispatched';

        $export->update(['batch_id' => $batch->id]);
    }

    protected function exceedsXlsxCap(DataLensExport $export): bool
    {
        if (strtolower($this->format) !== 'xlsx') {
            return false;
        }

        $cap = min((int) config('data-lens.exports.xlsx_max_rows', 250000), 1_048_575);

        return $export->total_rows > $cap;
    }

    protected function notifyFailed(): void
    {
        $notifyJobClass = DataLens::notifyExportFailedJobClass();
        dispatch(new $notifyJobClass($this->user));
    }

    public function failed(Throwable $exception): void
    {
        Log::error('[Export] Job failed', [
            'report_id' => $this->report->getKey(),
            'format' => $this->format,
            'error' => $exception->getMessage(),
        ]);

        $export = ($this->export ?? $this->resolveActiveExport())?->fresh();

        if ($export === null) {
            $this->notifyFailed();

            return;
        }

        // Past Queued the export belongs to the delivery that claimed it. A
        // duplicate delivery the worker fails before handle() must leave it alone.
        if ($export->status !== ExportStatus::Queued && ! $this->claimerDiedBeforeDispatch($export, $exception)) {
            return;
        }

        if ($export->markFailed($exception->getMessage())) {
            $this->notifyFailed();
        }
    }

    // processed_parts is set just before any job is queued. Without it, a claim
    // that timed out or outlived the job timeout (a killed worker) queued nothing.
    protected function claimerDiedBeforeDispatch(DataLensExport $export, Throwable $exception): bool
    {
        if ($export->status !== ExportStatus::Exporting || $export->batch_id !== null || $export->processed_parts !== null) {
            return false;
        }

        return $exception instanceof TimeoutExceededException
            || $export->updated_at?->lt(now()->subSeconds($this->timeout + 60)) === true;
    }

    // A legacy dispatch (no export passed in) is rebuilt from its original
    // payload on retry or redelivery, so it finds its record by identity.
    protected function resolveActiveExport(): ?DataLensExport
    {
        return DataLensExport::query()
            ->where('custom_report_id', $this->report->getKey())
            ->where('user_type', $this->user->getMorphClass())
            ->where('user_id', $this->user->getKey())
            ->where('format', $this->format)
            ->whereIn('status', ExportStatus::activeCases())
            ->latest('id')
            ->first();
    }
}

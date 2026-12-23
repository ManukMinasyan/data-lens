<?php

declare(strict_types=1);

namespace Padmission\DataLens\Jobs;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Padmission\DataLens\Concerns\StoresExportFiles;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\ReportContext;
use Padmission\DataLens\Enums\ScheduleHistoryStatus;
use Padmission\DataLens\Facades\Timezone;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Models\CustomReportScheduleHistory;
use Padmission\DataLens\Services\ExportContext;
use Padmission\DataLens\Services\StreamingExportWriter;
use Padmission\DataLens\Support\Utils;
use Throwable;

class GenerateScheduledExportJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;
    use StoresExportFiles;

    public int $timeout = 3600;

    public int $tries = 1;

    public function __construct(
        public CustomReportSchedule $schedule,
        public CustomReportScheduleHistory $history
    ) {
        $this->onQueue(config('data-lens.scheduling.queue'));
    }

    public function handle(StreamingExportWriter $writer): void
    {
        $this->schedule->refresh();
        $report = $this->schedule->customReport ?? throw new AuthorizationException('Export report is unavailable.');
        $metadata = $this->history->metadata ?? [];
        $requesterId = (! empty($metadata['manual_send']) && array_key_exists('initiated_by', $metadata))
            ? $metadata['initiated_by']
            : $this->schedule->getAttribute('creator_id');

        app(ExportContext::class)->run($report, $requesterId, function (CustomReport $report) use ($writer): void {
            $this->schedule->setRelation('customReport', $report);
            $this->writeExport($writer);
        });
    }

    protected function writeExport(StreamingExportWriter $writer): void
    {
        $this->history->update(['status' => ScheduleHistoryStatus::PROCESSING]);

        $fileName = $this->generateFileName();
        $storagePath = "custom-reports/{$this->schedule->getKey()}/{$fileName}";
        $disk = Utils::getStorageDisk();
        $format = strtolower($this->schedule->export_format);
        $tempPath = sys_get_temp_dir() . '/' . uniqid('scheduled_') . '.' . $format;

        try {
            $export = DataLens::newCustomReportExport(
                $this->schedule->customReport,
                $this->schedule->export_format,
                ReportContext::SCHEDULE
            );

            $writer->write($export, $tempPath);
            $this->storeExportFile($tempPath, $storagePath, $disk);

            $this->history->update([
                'file_size' => $this->getFileSize($storagePath, $disk),
                'status' => ScheduleHistoryStatus::GENERATED,
                'metadata' => array_merge($this->history->metadata ?? [], ['file_path' => $storagePath]),
            ]);
        } finally {
            if (file_exists($tempPath)) {
                unlink($tempPath);
            }
        }
    }

    public function failed(Throwable $exception): void
    {
        $this->history->update([
            'status' => ScheduleHistoryStatus::FAILED,
            'completed_at' => now(),
            'error_message' => $exception->getMessage(),
        ]);
    }

    protected function getFileSize(string $fileName, string $disk): int
    {
        $storage = Storage::disk($disk);

        return $this->isLocalDisk($storage)
            ? (int) filesize($storage->path($fileName))
            : (int) $storage->size($fileName);
    }

    protected function generateFileName(): string
    {
        $timezone = Timezone::getEffectiveTimezone($this->schedule);
        $now = now('UTC')->setTimezone($timezone);

        $placeholders = [
            '{report_name}' => $this->nonEmptyOr(Str::slug((string) $this->schedule->customReport->name), 'report'),
            '{date}' => $now->format('Y-m-d'),
            '{time}' => $now->format('H-i-s'),
            '{schedule_name}' => $this->nonEmptyOr(Str::slug((string) ($this->schedule->name ?? 'scheduled-report')), 'scheduled-report'),
            '{report_id}' => $this->schedule->custom_report_id,
            '{schedule_id}' => $this->schedule->getKey(),
        ];

        $template = config('data-lens.filename_templates.scheduling', 'scheduled_{report_name}_{date}');
        $baseName = str_replace(array_keys($placeholders), array_values($placeholders), $template);
        $safeBaseName = $this->nonEmptyOr(preg_replace('/[^A-Za-z0-9._-]/', '_', basename($baseName)), 'scheduled_report');
        $safeBaseName = $this->nonEmptyOr(ltrim($safeBaseName, '.'), 'scheduled_report');
        $extension = preg_replace('/[^a-z0-9]/', '', strtolower((string) $this->schedule->export_format)) ?: 'csv';

        return $safeBaseName . '.' . $extension;
    }

    private function nonEmptyOr(?string $value, string $default): string
    {
        return $value === null || $value === '' ? $default : $value;
    }
}

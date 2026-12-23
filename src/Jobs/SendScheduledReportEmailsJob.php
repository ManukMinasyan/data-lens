<?php

declare(strict_types=1);

namespace Padmission\DataLens\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Padmission\DataLens\Enums\ScheduleHistoryStatus;
use Padmission\DataLens\Enums\ScheduleStatus;
use Padmission\DataLens\Facades\Timezone;
use Padmission\DataLens\Mail\ReportEmail;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Models\CustomReportScheduleHistory;
use Padmission\DataLens\Models\CustomReportScheduleRecipient;
use Padmission\DataLens\Support\Utils;
use RuntimeException;
use Throwable;

class SendScheduledReportEmailsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $backoff = 300;

    private ?string $localFilePath = null;

    public function __construct(
        public CustomReportSchedule $schedule,
        public CustomReportScheduleHistory $history
    ) {
        $this->configureQueue();
    }

    protected function configureQueue(): void
    {
        $queue = config('data-lens.scheduling.queue');
        if (! in_array($queue, [null, '', '0'], true)) {
            $this->onQueue($queue);
        }
    }

    public function handle(): void
    {
        $startTime = microtime(true);

        $metadata = $this->history->metadata ?? [];
        $filePath = $metadata['file_path'] ?? null;
        if (! $filePath) {
            throw new RuntimeException('No file path found in history record');
        }

        if ($this->allRecipientsBlockedByAllowlist()) {
            $this->failed(new RuntimeException(__('data-lens::data-lens.service_errors.no_allowed_recipients')));

            return;
        }

        $this->history->update([
            'status' => ScheduleHistoryStatus::SENDING,
        ]);

        $attachmentSizeLimit = config('data-lens.scheduling.max_attachment_size', 1024) * 1024;
        $localFilePath = null;
        $downloadLink = null;

        if ($this->history->file_size > $attachmentSizeLimit) {
            $downloadLink = $this->createDownloadLink($filePath);
        } else {
            $localFilePath = $this->getLocalFilePath($filePath);
        }

        $emailSent = $this->sendReportsToRecipients($localFilePath, $downloadLink);

        $this->updateScheduleAfterSuccess();

        $this->history->update([
            'status' => ScheduleHistoryStatus::SUCCESS,
            'completed_at' => now(),
            'email_sent' => $emailSent,
            'processing_time' => (int) ((microtime(true) - $startTime) * 1000),
        ]);

        $this->cleanupLocalFile();
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Failed to send scheduled report emails', [
            'schedule_id' => $this->schedule->getKey(),
            'history_id' => $this->history->getKey(),
            'error' => $exception->getMessage(),
        ]);

        $this->history->update([
            'status' => ScheduleHistoryStatus::FAILED,
            'completed_at' => now(),
            'error_message' => $exception->getMessage(),
        ]);

        $this->handleScheduleFailure($exception);
        $this->cleanupLocalFile();
    }

    protected function getLocalFilePath(string $storagePath): string
    {
        $disk = Storage::disk(Utils::getStorageDisk());

        if ($this->isLocalDisk($disk)) {
            return $disk->path($storagePath);
        }

        return $this->downloadToTemp($disk, $storagePath);
    }

    protected function isLocalDisk(Filesystem $storage): bool
    {
        return $storage->getAdapter() instanceof LocalFilesystemAdapter;
    }

    protected function downloadToTemp(Filesystem $disk, string $storagePath): string
    {
        $tempPath = sys_get_temp_dir() . '/' . uniqid('report_') . '_' . basename($storagePath);

        $stream = $disk->readStream($storagePath);
        if ($stream === null) {
            throw new RuntimeException('Failed to read file from storage');
        }

        $localHandle = fopen($tempPath, 'w');
        if ($localHandle === false) {
            fclose($stream);

            throw new RuntimeException('Failed to create temp file');
        }

        stream_copy_to_stream($stream, $localHandle);
        fclose($stream);
        fclose($localHandle);

        $this->localFilePath = $tempPath;

        return $tempPath;
    }

    protected function createDownloadLink(string $storagePath): string
    {
        return URL::temporarySignedRoute(
            'data-lens.report.download',
            now()->addDays(config('data-lens.scheduling.download_link_expiry_days', 7)),
            [
                'schedule' => $this->schedule->getKey(),
                'filename' => basename($storagePath),
            ]
        );
    }

    protected function sendReportsToRecipients(?string $filePath, ?string $downloadLink): bool
    {
        $recipients = $this->prepareRecipients();

        if ($recipients->isEmpty()) {
            return false;
        }

        $successCount = 0;
        $failures = [];

        foreach ($recipients as $recipient) {
            try {
                $this->sendReportEmail($recipient, $filePath, $downloadLink);
                $successCount++;
            } catch (Throwable $e) {
                $failures[] = [
                    'recipient' => $recipient->email,
                    'error' => $e->getMessage(),
                ];

                Log::error('Failed to send email to recipient', [
                    'schedule_id' => $this->schedule->getKey(),
                    'recipient' => $recipient->email,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($successCount === 0 && $failures !== []) {
            $errorDetails = collect($failures)
                ->map(fn ($failure): string => $failure['recipient'] . ': ' . $failure['error'])
                ->join('; ');

            throw new RuntimeException(
                __('data-lens::data-lens.service_errors.email_send_failed', ['details' => $errorDetails])
            );
        }

        return $successCount > 0;
    }

    protected function prepareRecipients(): Collection
    {
        $metadata = $this->history->metadata;
        $isTestSend = $metadata && isset($metadata['manual_send']) && $metadata['manual_send'];

        $recipients = $isTestSend
            ? $this->createTestRecipient()
            : $this->schedule->recipients;

        return $recipients->filter(function (CustomReportScheduleRecipient $recipient): bool {
            if (! Utils::isAllowedRecipientEmail($recipient->email)) {
                Log::warning('Blocked scheduled report email to disallowed recipient domain', [
                    'schedule_id' => $this->schedule->getKey(),
                    'recipient' => $recipient->email,
                ]);

                return false;
            }

            return true;
        })->values();
    }

    protected function allRecipientsBlockedByAllowlist(): bool
    {
        $metadata = $this->history->metadata;
        if ($metadata && isset($metadata['manual_send']) && $metadata['manual_send']) {
            return false;
        }

        $recipients = $this->schedule->recipients;

        return $recipients->isNotEmpty()
            && $recipients->doesntContain(fn (CustomReportScheduleRecipient $recipient): bool => Utils::isAllowedRecipientEmail($recipient->email));
    }

    protected function createTestRecipient(): Collection
    {
        $metadata = $this->history->metadata;
        $testEmail = $metadata['test_email'] ?? null;
        $testName = $metadata['test_recipient_name'] ?? __('data-lens::data-lens.schedules.test_recipient_default');

        if (! $testEmail) {
            throw new RuntimeException(__('data-lens::data-lens.service_errors.test_email_missing'));
        }

        $testRecipient = new CustomReportScheduleRecipient([
            'email' => $testEmail,
            'name' => $testName,
        ]);

        return collect([$testRecipient]);
    }

    protected function sendReportEmail(
        CustomReportScheduleRecipient $recipient,
        ?string $filePath,
        ?string $downloadLink
    ): void {
        $subject = $this->parseEmailSubject();
        $body = $this->parseEmailBody();

        $downloadLinkExpiryDate = null;
        if ($downloadLink) {
            $expiryDays = config('data-lens.scheduling.download_link_expiry_days', 7);
            $scheduleTimezone = Timezone::getEffectiveTimezone($this->schedule);
            $expiryDate = now('UTC')->addDays($expiryDays)->setTimezone($scheduleTimezone);
            $downloadLinkExpiryDate = $expiryDate->format('F j, Y');
        }

        $emailData = [
            'subject' => $subject,
            'body' => $body,
            'filePath' => $filePath,
            'fileName' => $filePath ? basename($filePath) : null,
            'schedule' => $this->schedule,
            'recipient' => $recipient,
            'downloadLink' => $downloadLink,
            'downloadLinkExpiryDate' => $downloadLinkExpiryDate,
        ];

        $mailableClass = config('data-lens.mailable_classes.report_email', ReportEmail::class);
        $reportEmail = App::make($mailableClass, $emailData);

        Mail::to($recipient->email, $recipient->name)->send($reportEmail);
    }

    protected function parseEmailSubject(): string
    {
        $subject = $this->schedule->email_subject ?? 'Report: ' . $this->schedule->customReport->name;

        return $this->parseTemplate($subject);
    }

    protected function parseEmailBody(): string
    {
        $body = $this->schedule->email_body ?? '';

        return $this->parseTemplate($body);
    }

    protected function parseTemplate(string $text): string
    {
        $scheduleTimezone = Timezone::getEffectiveTimezone($this->schedule);
        $now = now('UTC')->setTimezone($scheduleTimezone);

        $replacements = [
            '{report_name}' => $this->schedule->customReport->name,
            '{date}' => $now->format('Y-m-d'),
            '{time}' => $now->format('H:i'),
            '{schedule_name}' => $this->schedule->name ?? __('data-lens::data-lens.schedules.default_schedule_name'),
        ];

        return str_replace(array_keys($replacements), array_values($replacements), $text);
    }

    protected function updateScheduleAfterSuccess(): void
    {
        $metadata = $this->history->metadata;
        $isTestSend = $metadata && isset($metadata['manual_send']) && $metadata['manual_send'];

        if ($isTestSend) {
            return;
        }

        $now = now();

        $this->schedule->update([
            'last_success_at' => $now,
            'status' => $this->schedule->status === ScheduleStatus::ERROR
                ? ScheduleStatus::ACTIVE
                : $this->schedule->status,
        ]);
    }

    protected function handleScheduleFailure(Throwable $e): void
    {
        $metadata = $this->history->metadata;
        $isTestSend = $metadata && isset($metadata['manual_send']) && $metadata['manual_send'];

        if ($isTestSend) {
            return;
        }

        $now = now();
        $lastError = Str::limit($e->getMessage(), 500);

        $failedCount = $this->schedule->history()
            ->where('status', ScheduleHistoryStatus::FAILED)
            ->where('created_at', '>', $now->copy()->subDay())
            ->count();

        $status = $failedCount >= 3
            ? ScheduleStatus::ERROR
            : $this->schedule->status;

        $this->schedule->update([
            'last_error_at' => $now,
            'last_error' => $lastError,
            'status' => $status,
        ]);
    }

    protected function cleanupLocalFile(): void
    {
        if ($this->localFilePath && file_exists($this->localFilePath)) {
            try {
                unlink($this->localFilePath);
            } catch (Throwable $e) {
                Log::warning('Failed to cleanup temp file', [
                    'path' => $this->localFilePath,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}

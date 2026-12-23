<?php

declare(strict_types=1);

namespace Padmission\DataLens\Jobs;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Padmission\DataLens\Enums\ScheduleHistoryStatus;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Models\CustomReportScheduleHistory;
use Throwable;

/**
 * Entry point job for scheduled report generation and delivery.
 *
 * This job validates the schedule and dispatches the export generation job,
 * which chains to the email sending job upon completion.
 */
class GenerateAndSendReportJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public $deleteWhenMissingModels = true;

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
        if (! $this->schedule->isActive()) {
            $this->history->delete();

            return;
        }

        $metadata = $this->history->getAttribute('metadata');
        $isTestSend = $metadata && isset($metadata['manual_send']) && $metadata['manual_send'];

        if (! $isTestSend && $this->schedule->recipients()->count() === 0) {
            $this->history->delete();

            return;
        }

        $this->schedule->refresh();
        if ($this->schedule->customReport === null) {
            throw new AuthorizationException('Export report is unavailable.');
        }
        if ($this->schedule->getAttribute('creator_id') === null) {
            throw new AuthorizationException('An export requester is required.');
        }

        GenerateScheduledExportJob::withChain([
            new SendScheduledReportEmailsJob($this->schedule, $this->history),
        ])->dispatch($this->schedule, $this->history);
    }

    public function failed(Throwable $exception): void
    {
        $this->history->update([
            'status' => ScheduleHistoryStatus::FAILED,
            'completed_at' => now(),
            'error_message' => $exception->getMessage(),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Padmission\DataLens\Commands;

use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Padmission\DataLens\Enums\ScheduleHistoryStatus;
use Padmission\DataLens\Enums\ScheduleStatus;
use Padmission\DataLens\Facades\Timezone;
use Padmission\DataLens\Jobs\GenerateAndSendReportJob;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Models\CustomReportScheduleHistory;
use Padmission\DataLens\Services\RRuleService;
use Throwable;

class CheckAndQueueScheduledReportsCommand extends Command
{
    protected $signature = 'data-lens:check-scheduled-reports
                            {--debug : Output detailed debugging information}
                            {--limit= : Limit the number of schedules to process}';

    protected $description = 'Check for due report schedules and queue them for processing';

    public function __construct(
        private readonly RRuleService $rruleService
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        // Always use UTC for database operations
        $now = now('UTC');
        $debug = $this->option('debug');
        $limit = $this->option('limit');

        $this->info("Checking for scheduled reports due at {$now->toDateTimeString()} UTC");

        $query = CustomReportSchedule::query()->due();

        if ($limit) {
            $query->limit((int) $limit);
        }

        $dueSchedules = $query->get();

        if ($dueSchedules->isEmpty()) {
            $this->info('No reports due for execution.');

            return self::SUCCESS;
        }

        $this->info("Found {$dueSchedules->count()} report(s) due for execution.");

        $failed = false;

        foreach ($dueSchedules as $schedule) {
            // One broken schedule must not stop the rest of the batch.
            try {
                $this->processSchedule($schedule, $now, $debug);
            } catch (Throwable $e) {
                $failed = true;
                $this->error("Error processing schedule {$schedule->getKey()}: {$e->getMessage()}");
                report($e);
            }
        }

        $this->info('Done processing scheduled reports.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function processSchedule(CustomReportSchedule $schedule, CarbonInterface $now, bool $debug = false): void
    {
        $scheduleTimezone = Timezone::getEffectiveTimezone($schedule);
        $displayTime = $now->copy()->setTimezone($scheduleTimezone);

        $reportName = $schedule->customReport?->name ?? 'unknown';
        $this->info("Processing schedule {$schedule->getKey()}: {$schedule->name} for report {$reportName}");

        if ($debug) {
            $this->comment("RRULE: {$schedule->rrule}");
            $this->comment("Current status: {$schedule->status->value}");
            $this->comment('Next run at: ' . ($schedule->next_run_at ? $schedule->next_run_at->setTimezone($scheduleTimezone)->toDateTimeString() . ' ' . $scheduleTimezone : 'Not set'));
            $this->comment("Current time: {$displayTime->toDateTimeString()} {$scheduleTimezone}");
        }

        try {
            DB::transaction(function () use ($schedule, $now, $debug, $scheduleTimezone): void {
                // Re-fetch and lock the schedule row inside the transaction so concurrent
                // cron executions cannot double-dispatch the same due schedule.
                $lockedSchedule = CustomReportSchedule::query()
                    ->whereKey($schedule->getKey())
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $lockedSchedule instanceof CustomReportSchedule
                    || ! $lockedSchedule->isActive()
                    || ! $lockedSchedule->next_run_at instanceof CarbonInterface
                    || $lockedSchedule->next_run_at->gt($now)
                ) {
                    return;
                }

                if ($lockedSchedule->hasExpired()) {
                    $this->info('End date has passed in the schedule timezone; completing without sending');

                    $lockedSchedule->update(['status' => ScheduleStatus::COMPLETED]);

                    return;
                }

                if ($lockedSchedule->customReport === null) {
                    $this->info('Associated report is unavailable; completing schedule without sending');

                    $lockedSchedule->update(['status' => ScheduleStatus::COMPLETED]);

                    return;
                }

                $lockedSchedule->runs_count++;

                $history = new CustomReportScheduleHistory([
                    'report_schedule_id' => $lockedSchedule->getKey(),
                    'executed_at' => $now,
                    'status' => ScheduleHistoryStatus::PENDING,
                    'recipient_count' => $lockedSchedule->recipients()->count(),
                ]);
                $history->save();

                dispatch(new GenerateAndSendReportJob($lockedSchedule, $history))->afterCommit();

                if ($debug) {
                    $this->info('Job dispatched successfully');
                }

                $nextRun = $this->rruleService->calculateNextOccurrence($lockedSchedule, $now);

                $lockedSchedule->update([
                    'next_run_at' => $nextRun,
                    'last_run_at' => $now,
                ]);

                if ($nextRun instanceof CarbonInterface) {
                    $nextRunDisplay = $nextRun->copy()->setTimezone($scheduleTimezone);
                    $this->info("Next run scheduled for {$nextRunDisplay->toDateTimeString()} {$scheduleTimezone}");
                } else {
                    $this->info('No more runs scheduled (end date reached or invalid RRULE)');

                    $lockedSchedule->update(['status' => ScheduleStatus::COMPLETED]);
                }
            });
        } catch (Throwable $e) {
            $this->error("Error processing schedule {$schedule->getKey()}: {$e->getMessage()}");

            // Written through the query builder: the model's saving hook recalculates the next
            // occurrence, which is often what just failed. A rule repaired since the rollback is kept.
            $schedule->newQuery()->whereKey($schedule->getKey())->where('rrule', $schedule->getRawOriginal('rrule'))->update([
                'status' => ScheduleStatus::ERROR->value,
                'last_error_at' => $now,
                'last_error' => mb_substr($e->getMessage(), 0, 1000),
            ]);

            report($e);
        }
    }
}

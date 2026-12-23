<?php

declare(strict_types=1);

namespace Padmission\DataLens\Commands;

use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Padmission\DataLens\Enums\ScheduleStatus;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Services\RRuleService;
use Throwable;

class RefreshSchedulesCommand extends Command
{
    protected $signature = 'data-lens:refresh-schedules';

    protected $description = 'Recalculate the next run of active report schedules that are not due yet';

    public function __construct(
        private readonly RRuleService $rruleService
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $refreshed = 0;
        $failed = 0;

        CustomReportSchedule::query()
            ->where('status', ScheduleStatus::ACTIVE->value)
            ->where('next_run_at', '>', now('UTC')->format('Y-m-d H:i:s'))
            ->eachById(function (CustomReportSchedule $schedule) use (&$refreshed, &$failed): void {
                $calculatedAt = $schedule->getAttribute($schedule->getUpdatedAtColumn());

                if (! $calculatedAt instanceof CarbonInterface) {
                    return;
                }

                try {
                    // The run the stored value stands for: the first one after it was last calculated. If that has
                    // passed, the stored run is its only chance to send, so it is kept.
                    $nextRun = $this->rruleService->calculateNextOccurrence($schedule, $calculatedAt);

                    if (! $nextRun instanceof CarbonInterface || $nextRun->lte(now('UTC'))) {
                        return;
                    }

                    $schedule->setAttribute('next_run_at', $nextRun);

                    if (! $schedule->isDirty('next_run_at')) {
                        return;
                    }

                    if (! $schedule->save()) {
                        $failed++;
                        $this->error("Could not save schedule {$schedule->getKey()}.");

                        return;
                    }

                    $refreshed++;
                } catch (Throwable $e) {
                    $failed++;
                    $this->error("Could not refresh schedule {$schedule->getKey()}: {$e->getMessage()}");
                    report($e);
                }
            });

        $this->info("Recalculated the next run of {$refreshed} schedule(s).");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}

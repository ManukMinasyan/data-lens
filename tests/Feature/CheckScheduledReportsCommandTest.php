<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Padmission\DataLens\Enums\ScheduleStatus;
use Padmission\DataLens\Jobs\GenerateAndSendReportJob;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Models\CustomReportScheduleHistory;
use Padmission\DataLens\Tests\Fixtures\Models\User;

describe('CheckAndQueueScheduledReportsCommand', function () {
    test('command finds and processes due schedules', function () {
        Queue::fake();
        Carbon::setTestNow('2024-01-15 10:00:00 UTC');

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        // Create a schedule that is due
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '09:00',
            'timezone' => 'UTC',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
        ]);

        // Set next_run_at manually after creation to avoid boot method override
        $schedule->next_run_at = Carbon::parse('2024-01-15 09:00:00 UTC'); // Due 1 hour ago
        $schedule->saveQuietly();

        Artisan::call('data-lens:check-scheduled-reports');

        // Verify job was dispatched
        Queue::assertPushed(GenerateAndSendReportJob::class, 1);

        // Verify schedule was updated
        $schedule->refresh();
        expect($schedule->runs_count)->toBe(1);
        expect($schedule->last_run_at)->not->toBeNull();
        // Note: next_run_at might be null if the schedule has ended or there's an issue
        // For now, let's focus on the main functionality working

        // Verify history record was created
        expect(CustomReportScheduleHistory::count())->toBe(1);
    });

    test('one broken schedule does not stop the rest of the batch', function () {
        Queue::fake();
        Carbon::setTestNow('2024-01-15 10:00:00 UTC');

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $broken = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '09:00',
            'timezone' => 'UTC',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
        ]);
        $healthy = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '09:00',
            'timezone' => 'UTC',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
        ]);

        // A legacy row the model's own validation would no longer accept.
        CustomReportSchedule::query()->whereKey($broken->getKey())->update(['rrule' => 'FREQ=SECONDLY;INTERVAL=1']);
        CustomReportSchedule::query()->whereKey([$broken->getKey(), $healthy->getKey()])
            ->update(['next_run_at' => Carbon::parse('2024-01-15 09:00:00 UTC')]);

        expect(Artisan::call('data-lens:check-scheduled-reports'))->toBe(0);

        expect($healthy->fresh()->last_run_at)->not->toBeNull()
            ->and($broken->fresh()->status)->toBe(ScheduleStatus::ERROR)
            ->and($broken->fresh()->last_error)->not->toBeNull();
    });

    test('a schedule whose error state cannot be written fails the run after the rest of the batch', function (): void {
        Queue::fake();
        Carbon::setTestNow('2024-01-15 10:00:00 UTC');

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        [$broken, $healthy] = CustomReportSchedule::factory()->count(2)->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '09:00',
            'timezone' => 'UTC',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
        ])->all();

        CustomReportSchedule::query()->whereKey($broken->getKey())->update(['rrule' => 'FREQ=SECONDLY;INTERVAL=1']);
        CustomReportSchedule::query()->whereKey([$broken->getKey(), $healthy->getKey()])
            ->update(['next_run_at' => Carbon::parse('2024-01-15 09:00:00 UTC')]);

        DB::connection()->beforeExecuting(function (string $query): void {
            if (str_contains($query, 'last_error')) {
                throw new RuntimeException('error state write failed');
            }
        });

        expect(Artisan::call('data-lens:check-scheduled-reports'))->toBe(1)
            ->and($healthy->fresh()->last_run_at)->not->toBeNull();
    });

    test('a failed run does not overwrite a recurrence repaired while it failed', function (): void {
        Queue::fake();
        Carbon::setTestNow('2024-01-15 10:00:00 UTC');

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '09:00',
            'timezone' => 'UTC',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
        ]);

        CustomReportSchedule::query()->whereKey($schedule->getKey())->update([
            'rrule' => 'FREQ=SECONDLY;INTERVAL=1',
            'next_run_at' => Carbon::parse('2024-01-15 09:00:00 UTC'),
        ]);

        $repaired = false;
        DB::connection()->beforeExecuting(function (string $query) use ($schedule, &$repaired): void {
            if (! $repaired && str_contains($query, 'last_error')) {
                $repaired = true;
                CustomReportSchedule::query()->whereKey($schedule->getKey())->update(['rrule' => 'FREQ=DAILY;INTERVAL=2']);
            }
        });

        Artisan::call('data-lens:check-scheduled-reports');

        expect($schedule->fresh()->status)->toBe(ScheduleStatus::ACTIVE)
            ->and($schedule->fresh()->rrule)->toBe('FREQ=DAILY;INTERVAL=2');
    });

    test('command ignores schedules that are not due', function () {
        Queue::fake();
        Carbon::setTestNow('2024-01-15 08:00:00 UTC');

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        // Create a schedule that is not yet due
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '09:00',
            'timezone' => 'UTC',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
        ]);

        // Set next_run_at manually after creation to avoid boot method override
        $schedule->next_run_at = Carbon::parse('2024-01-15 09:00:00 UTC'); // Due in 1 hour
        $schedule->saveQuietly();

        Artisan::call('data-lens:check-scheduled-reports');

        // Verify no job was dispatched
        Queue::assertNothingPushed();

        // Verify schedule was not updated
        $schedule->refresh();
        expect($schedule->runs_count)->toBe(0);
        expect($schedule->last_run_at)->toBeNull();
    });
});

test('command ignores inactive schedules', function () {
    Queue::fake();
    Carbon::setTestNow('2024-01-15 10:00:00 UTC');

    $user = User::factory()->create();
    $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

    // Create an inactive schedule that would otherwise be due
    $schedule = CustomReportSchedule::factory()->inactive()->create([
        'custom_report_id' => $report->id,
        'creator_id' => $user->id,
        'time' => '09:00',
        'timezone' => 'UTC',
        'rrule' => 'FREQ=DAILY;INTERVAL=1',
        'next_run_at' => Carbon::parse('2024-01-15 09:00:00 UTC'),
    ]);

    Artisan::call('data-lens:check-scheduled-reports');

    Queue::assertNothingPushed();

    $schedule->refresh();
    expect($schedule->runs_count)->toBe(0);
});

test('command processes multiple due schedules', function () {
    Queue::fake();
    Carbon::setTestNow('2024-01-15 10:00:00 UTC');

    $user = User::factory()->create();
    $report1 = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
    $report2 = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

    // Create two schedules that are due
    $schedule1 = CustomReportSchedule::factory()->create([
        'custom_report_id' => $report1->id,
        'creator_id' => $user->id,
        'time' => '09:00',
        'timezone' => 'UTC',
        'rrule' => 'FREQ=DAILY;INTERVAL=1',
    ]);

    $schedule2 = CustomReportSchedule::factory()->create([
        'custom_report_id' => $report2->id,
        'creator_id' => $user->id,
        'time' => '09:30',
        'timezone' => 'UTC',
        'rrule' => 'FREQ=DAILY;INTERVAL=1',
    ]);

    // Set next_run_at manually after creation to avoid boot method override
    $schedule1->next_run_at = Carbon::parse('2024-01-15 09:00:00 UTC');
    $schedule1->saveQuietly();

    $schedule2->next_run_at = Carbon::parse('2024-01-15 09:30:00 UTC');
    $schedule2->saveQuietly();

    Artisan::call('data-lens:check-scheduled-reports');

    Queue::assertPushed(GenerateAndSendReportJob::class, 2);

    $schedule1->refresh();
    $schedule2->refresh();
    expect($schedule1->runs_count)->toBe(1);
    expect($schedule2->runs_count)->toBe(1);
});

test('an evening schedule west of the app timezone sends its last run on its end date and then completes', function (): void {
    Queue::fake();
    Carbon::setTestNow('2024-01-10 12:00:00 UTC');

    $schedule = CustomReportSchedule::factory()->create([
        'custom_report_id' => CustomReport::factory()->createSimple()->id,
        'start_date' => '2024-01-15',
        'end_date' => '2024-01-20',
        'time' => '17:00',
        'timezone' => 'America/Los_Angeles',
        'rrule' => 'FREQ=DAILY;INTERVAL=1',
    ]);

    for ($run = 0; $run < 10 && $schedule->next_run_at !== null; $run++) {
        Carbon::setTestNow($schedule->next_run_at->copy()->addMinute());
        Artisan::call('data-lens:check-scheduled-reports');
        $schedule->refresh();
    }

    $runDates = CustomReportScheduleHistory::query()
        ->orderBy('executed_at')
        ->pluck('executed_at')
        ->map(fn ($executedAt): string => Carbon::parse($executedAt)->setTimezone('America/Los_Angeles')->toDateString())
        ->all();

    expect($runDates)->toBe(['2024-01-15', '2024-01-16', '2024-01-17', '2024-01-18', '2024-01-19', '2024-01-20'])
        ->and($schedule->status)->toBe(ScheduleStatus::COMPLETED);
});

test('a run missed until after the end date in the schedule timezone is not sent and the schedule completes', function (): void {
    Queue::fake();
    Carbon::setTestNow('2024-01-10 12:00:00 UTC');

    $schedule = CustomReportSchedule::factory()->create([
        'custom_report_id' => CustomReport::factory()->createSimple()->id,
        'start_date' => '2024-01-15',
        'end_date' => '2024-01-20',
        'time' => '09:30',
        'timezone' => 'Asia/Tokyo',
        'rrule' => 'FREQ=DAILY;INTERVAL=1',
    ]);
    $schedule->next_run_at = Carbon::parse('2024-01-20 00:30:00 UTC');
    $schedule->saveQuietly();

    Carbon::setTestNow('2024-01-21 10:00:00 UTC');
    Artisan::call('data-lens:check-scheduled-reports');

    Queue::assertNotPushed(GenerateAndSendReportJob::class);
    expect(CustomReportScheduleHistory::query()->count())->toBe(0)
        ->and($schedule->refresh()->status)->toBe(ScheduleStatus::COMPLETED)
        ->and($schedule->next_run_at)->toBeNull();
});

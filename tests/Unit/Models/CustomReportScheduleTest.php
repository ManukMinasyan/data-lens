<?php

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Padmission\DataLens\Enums\ScheduleStatus;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

describe('CustomReportSchedule Model', function () {
    test('model uses correct table name from config', function () {
        $schedule = new CustomReportSchedule;
        expect($schedule->getTable())->toBe(config('data-lens.table_names.custom_report_schedules'));
    });

    test('model automatically sets creator_id on creation when user is authenticated', function () {
        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        Auth::login($user);

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'name' => 'Test Schedule',
        ]);

        expect($schedule->creator_id)->toBe($user->id);

        Auth::logout();
    });

    test('model calculates next_run_at on creation', function () {
        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '14:30',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
        ]);

        expect($schedule->next_run_at)->not->toBeNull();
        expect($schedule->next_run_at)->toBeInstanceOf(Carbon::class);
    });

    test('model recalculates next_run_at on save', function () {
        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '14:30',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
        ]);

        $originalNextRun = $schedule->next_run_at;

        // Update the schedule
        $schedule->update(['time' => '16:00']);

        expect($schedule->next_run_at)->not->toBe($originalNextRun);
        expect($schedule->next_run_at->format('H:i'))->toBe('16:00');
    });

    test('isDue returns true when schedule is due', function () {
        Carbon::setTestNow('2024-01-15 10:00:00 UTC');

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'status' => ScheduleStatus::ACTIVE,
        ]);

        // Manually set next_run_at to past time
        $schedule->next_run_at = Carbon::parse('2024-01-15 09:00:00 UTC');
        $schedule->saveQuietly();

        expect($schedule->isDue())->toBeTrue();
    });

    test('isDue returns false when schedule is not due', function () {
        Carbon::setTestNow('2024-01-15 10:00:00 UTC');

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'status' => ScheduleStatus::ACTIVE,
            'next_run_at' => Carbon::parse('2024-01-15 11:00:00 UTC'),
        ]);

        expect($schedule->isDue())->toBeFalse();
    });

    test('isDue returns false when schedule is inactive', function () {
        Carbon::setTestNow('2024-01-15 10:00:00 UTC');

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->inactive()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'next_run_at' => Carbon::parse('2024-01-15 09:00:00 UTC'),
        ]);

        expect($schedule->isDue())->toBeFalse();
    });

    test('isDue returns false when end date has passed', function () {
        Carbon::setTestNow('2024-01-15 10:00:00 UTC');

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'status' => ScheduleStatus::ACTIVE,
            'end_date' => '2024-01-14', // Yesterday
            'next_run_at' => Carbon::parse('2024-01-15 09:00:00 UTC'),
        ]);

        expect($schedule->isDue())->toBeFalse();
    });

    test('isDue keeps a schedule due until its end date is over in its own timezone', function (): void {
        Carbon::setTestNow('2024-01-10 12:00:00 UTC');

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => CustomReport::factory()->createSimple()->id,
            'status' => ScheduleStatus::ACTIVE,
            'start_date' => '2024-01-15',
            'end_date' => '2024-01-20',
            'time' => '17:00',
            'timezone' => 'America/Los_Angeles',
        ]);
        $schedule->next_run_at = Carbon::parse('2024-01-21 01:00:00 UTC');
        $schedule->saveQuietly();

        Carbon::setTestNow('2024-01-21 01:00:30 UTC');
        expect($schedule->isDue())->toBeTrue();

        Carbon::setTestNow('2024-01-21 08:30:00 UTC');
        expect($schedule->isDue())->toBeFalse();
    });

    test('isActive returns correct status', function () {
        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $activeSchedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'status' => ScheduleStatus::ACTIVE,
        ]);

        $inactiveSchedule = CustomReportSchedule::factory()->inactive()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
        ]);

        expect($activeSchedule->isActive())->toBeTrue();
        expect($inactiveSchedule->isActive())->toBeFalse();
    });

    test('recurrence description returns human readable description', function () {
        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
        ]);

        $description = $schedule->recurrence_description;
        expect($description)->toBeString();
        expect($description)->not->toBe('No recurrence pattern defined');
    });

    test('recurrence description handles empty rrule', function () {
        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'rrule' => '',
        ]);

        expect($schedule->recurrence_description)->toBe('No recurrence pattern defined');
    });

    test('recurrence description reports a stored rule the parser rejects instead of throwing', function (string $rrule) {
        $schedule = (new CustomReportSchedule)->forceFill(['rrule' => $rrule]);

        expect($schedule->recurrence_description)->toBe('Invalid recurrence pattern');
    })->with([
        'hourly' => ['FREQ=HOURLY'],
        'count above the limit' => ['FREQ=DAILY;COUNT=20000'],
        'start before 1970' => ["DTSTART:19690101T000000Z\nRRULE:FREQ=WEEKLY;BYDAY=MO"],
    ]);
});

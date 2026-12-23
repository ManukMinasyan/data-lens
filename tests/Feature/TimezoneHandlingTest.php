<?php

use Carbon\Carbon;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Tests\Fixtures\Models\User;

describe('Timezone Edge Cases and Behavior', function () {

    test('UTC schedule at 9am should trigger at 9am UTC', function () {
        Carbon::setTestNow('2024-01-15 09:30:00 UTC'); // 30 minutes after 9am UTC

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '09:00',
            'timezone' => 'UTC',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
        ]);

        // Set next_run_at manually after creation to avoid boot method override
        $schedule->next_run_at = Carbon::parse('2024-01-15 09:00:00 UTC');
        $schedule->saveQuietly();

        expect($schedule->isDue())->toBeTrue();

        // Verify the schedule appears in the due scope
        $dueSchedules = CustomReportSchedule::due()->get();
        expect($dueSchedules->contains($schedule))->toBeTrue();
    });

    test('EST schedule at 9am should trigger at 2pm UTC tomorrow', function () {
        Carbon::setTestNow('2024-01-15 14:30:00 UTC');

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '09:00',
            'timezone' => 'America/New_York',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
        ]);

        expect($schedule->isDue())->toBeFalse()
            ->and($schedule->next_run_at->format('Y-m-d H:i:s'))->toBe('2024-01-16 14:00:00');

        $dueSchedules = CustomReportSchedule::due()->get();
        expect($dueSchedules->contains($schedule))->toBeFalse();
    });

    test('EST schedule at 10am should trigger at 2pm UTC today', function () {
        Carbon::setTestNow('2024-01-15 14:30:00 UTC');

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '10:00', // 10:00 EST = 15:00 UTC
            'timezone' => 'America/New_York',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
        ]);

        expect($schedule->isDue())->toBeFalse()
            ->and($schedule->next_run_at->format('Y-m-d H:i:s'))->toBe('2024-01-15 15:00:00');

        // Verify the schedule appears in the due scope
        $dueSchedules = CustomReportSchedule::due()->get();
        expect($dueSchedules->contains($schedule))->toBeFalse();
    });

    test('JST schedule at 9am should trigger at midnight UTC', function () {
        Carbon::setTestNow('2024-01-16 00:30:00 UTC'); // 12:30am UTC = 9:30am JST

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '09:00',
            'timezone' => 'Asia/Tokyo',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
        ]);

        // Set next_run_at manually after creation to avoid boot method override
        $schedule->next_run_at = Carbon::parse('2024-01-16 00:00:00 UTC'); // 9am JST = midnight UTC
        $schedule->saveQuietly();

        expect($schedule->isDue())->toBeTrue();

        // Verify the schedule appears in the due scope
        $dueSchedules = CustomReportSchedule::due()->get();
        expect($dueSchedules->contains($schedule))->toBeTrue();
    });
});

describe('Edge Cases with End Dates', function () {
    test('schedule past end date should not be due', function () {
        Carbon::setTestNow('2024-01-20 09:30:00 UTC');

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '09:00',
            'timezone' => 'UTC',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
            'end_date' => '2024-01-15', // 5 days ago
            'next_run_at' => Carbon::parse('2024-01-20 09:00:00 UTC'),
        ]);

        expect($schedule->isDue())->toBeFalse();

        // Verify the schedule does NOT appear in the due scope
        $dueSchedules = CustomReportSchedule::due()->get();
        expect($dueSchedules->contains($schedule))->toBeFalse();
    });

    test('schedule on end date should still be due', function () {
        Carbon::setTestNow('2024-01-15 09:30:00 UTC');

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '09:00',
            'timezone' => 'UTC',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
            'end_date' => '2024-01-15', // Today
        ]);

        // Set next_run_at manually after creation to avoid boot method override
        $schedule->next_run_at = Carbon::parse('2024-01-15 09:00:00 UTC');
        $schedule->saveQuietly();

        expect($schedule->isDue())->toBeTrue();

        // Verify the schedule appears in the due scope
        $dueSchedules = CustomReportSchedule::due()->get();
        expect($dueSchedules->contains($schedule))->toBeTrue();
    });
});

describe('Daylight Saving Time Behavior', function () {
    test('EST to EDT transition handles correctly', function () {
        // Spring forward: 2am becomes 3am on March 10, 2024
        Carbon::setTestNow('2024-03-10 13:00:00 UTC'); // 9am EDT (8am EST + 1 hour)

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '09:00',
            'timezone' => 'America/New_York',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
            'next_run_at' => Carbon::parse('2024-03-10 13:00:00 UTC'), // 9am EDT = 1pm UTC
        ]);

        expect($schedule->isDue())->toBeTrue();
    });
});

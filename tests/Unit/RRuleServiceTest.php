<?php

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Padmission\DataLens\Data\RRuleConfigData;
use Padmission\DataLens\Enums\RecurrenceFrequency;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Services\OccurrenceService;
use Padmission\DataLens\Services\RRuleService;
use Padmission\DataLens\Tests\Fixtures\Models\User;

describe('RRuleService', function () {
    beforeEach(function () {
        $this->rruleService = app(RRuleService::class);
    });

    test('calculateNextOccurrence works for daily schedule in UTC', function () {
        Carbon::setTestNow('2024-01-15 10:00:00 UTC');

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->make([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '14:30',
            'timezone' => 'UTC',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
        ]);

        $nextOccurrence = $this->rruleService->calculateNextOccurrence($schedule);

        expect($nextOccurrence)->not->toBeNull();
        expect($nextOccurrence->format('H:i'))->toBe('14:30');

        // Should be today since 10:00 < 14:30 (we haven't passed the schedule time yet)
        expect($nextOccurrence->toDateString())->toBe('2024-01-15');
    });

    test('calculateNextOccurrence works for weekly schedule', function () {
        Carbon::setTestNow('2024-01-15 10:00:00 UTC'); // Monday

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->make([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '09:00',
            'timezone' => 'UTC',
            'rrule' => 'FREQ=WEEKLY;INTERVAL=1;BYDAY=WE', // Every Wednesday
        ]);

        $nextOccurrence = $this->rruleService->calculateNextOccurrence($schedule);

        expect($nextOccurrence)->not->toBeNull();
        expect($nextOccurrence->format('H:i'))->toBe('09:00');
        expect($nextOccurrence->format('l'))->toBe('Wednesday'); // Day name
    });

    test('calculateNextOccurrence respects timezone conversion', function () {
        Carbon::setTestNow('2024-01-15 12:00:00 UTC'); // 7am EST

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->make([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '09:00', // 9am local time
            'timezone' => 'America/New_York',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
        ]);

        $nextOccurrence = $this->rruleService->calculateNextOccurrence($schedule);

        expect($nextOccurrence)->not->toBeNull();

        // The result should be in UTC (for database storage)
        // 9am EST = 2pm UTC (assuming EST is UTC-5)
        expect($nextOccurrence->format('H:i'))->toBe('14:00');
    });

    test('calculateNextOccurrence handles end dates correctly', function () {
        Carbon::setTestNow('2024-01-15 10:00:00 UTC');

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->make([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '09:00',
            'timezone' => 'UTC',
            'rrule' => 'FREQ=DAILY;INTERVAL=1;UNTIL=20240110T090000Z', // Ended 5 days ago
            'start_date' => '2024-01-05', // Start before the end date
        ]);

        $nextOccurrence = $this->rruleService->calculateNextOccurrence($schedule);

        expect($nextOccurrence)->toBeNull();
    });

    test('calculateNextOccurrence returns null for inactive schedules', function () {
        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->inactive()->make([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '09:00',
            'timezone' => 'UTC',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
        ]);

        $nextOccurrence = $this->rruleService->calculateNextOccurrence($schedule);

        expect($nextOccurrence)->toBeNull();
    });

    test('getNextOccurrence works with basic RRULE', function () {
        Carbon::setTestNow('2024-01-15 10:00:00 UTC');

        $rrule = 'FREQ=DAILY;INTERVAL=1';
        $after = Carbon::parse('2024-01-15 12:00:00 UTC');

        $nextOccurrence = $this->rruleService->getNextOccurrence($rrule, $after);

        expect($nextOccurrence)->not->toBeNull();
        expect($nextOccurrence)->toBeInstanceOf(Carbon::class);
        expect($nextOccurrence->toDateString())->toBe('2024-01-16'); // Next day
    });

    test('getNextOccurrence preserves timezone from after parameter', function () {
        Carbon::setTestNow('2024-01-15 10:00:00 UTC');

        $rrule = 'FREQ=DAILY;INTERVAL=1';
        $after = Carbon::parse('2024-01-15 12:00:00 America/New_York');

        $nextOccurrence = $this->rruleService->getNextOccurrence($rrule, $after);

        expect($nextOccurrence)->not->toBeNull();
        expect($nextOccurrence->getTimezone()->getName())->toBe('America/New_York');
    });

    test('monthly schedule calculates correctly', function () {
        Carbon::setTestNow('2024-01-15 10:00:00 UTC');

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->make([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '09:00',
            'timezone' => 'UTC',
            'rrule' => 'FREQ=MONTHLY;INTERVAL=1;BYMONTHDAY=1', // First of every month
        ]);

        $nextOccurrence = $this->rruleService->calculateNextOccurrence($schedule);

        expect($nextOccurrence)->not->toBeNull();
        expect($nextOccurrence->format('H:i'))->toBe('09:00');
        expect($nextOccurrence->day)->toBe(1); // First day of month
        expect($nextOccurrence->month)->toBe(2); // February (next month)
    });
});

describe('schedule start and end dates', function () {
    afterEach(function (): void {
        Date::use(Carbon::class);
        Carbon::setTestNow();
    });

    test('a schedule runs from its start date through its end date in its own timezone', function (string $timezone, string $firstRunUtc, string $dateClass): void {
        Date::use($dateClass);
        Carbon::setTestNow('2024-01-10 12:00:00 UTC');

        $schedule = CustomReportSchedule::factory()->make([
            'custom_report_id' => CustomReport::factory()->createSimple()->id,
            'start_date' => '2024-01-15',
            'end_date' => '2024-01-20',
            'time' => '09:30',
            'timezone' => $timezone,
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
        ]);

        $service = app(RRuleService::class);
        $occurrences = array_map(
            fn ($occurrence): string => $occurrence->format('Y-m-d H:i'),
            $service->getScheduleOccurrences($schedule, 10),
        );

        expect($occurrences)->toBe([
            '2024-01-15 09:30',
            '2024-01-16 09:30',
            '2024-01-17 09:30',
            '2024-01-18 09:30',
            '2024-01-19 09:30',
            '2024-01-20 09:30',
        ])->and($service->calculateNextOccurrence($schedule)->format('Y-m-d H:i e'))->toBe($firstRunUtc);
    })->with([
        'west of the app timezone' => ['America/New_York', '2024-01-15 14:30 UTC'],
        'east of the app timezone' => ['Europe/Berlin', '2024-01-15 08:30 UTC'],
        'the app timezone' => ['UTC', '2024-01-15 09:30 UTC'],
    ])->with([
        'mutable dates' => [Carbon::class],
        'immutable dates' => [CarbonImmutable::class],
    ]);

    test('the form preview shows the dates the schedule runs on', function (): void {
        Carbon::setTestNow('2024-01-10 12:00:00 UTC');

        $rrule = app(RRuleService::class)->buildRRule(new RRuleConfigData(
            frequency: RecurrenceFrequency::DAILY,
            startDate: now()->parse('2024-01-15'),
            endDate: now()->parse('2024-01-20'),
        ));

        $preview = app(OccurrenceService::class)->getOccurrencesPreview('09:30', $rrule, 10, 'America/New_York');

        expect(array_column($preview, 'formatted_date'))->toBe([
            'Mon, Jan 15, 2024',
            'Tue, Jan 16, 2024',
            'Wed, Jan 17, 2024',
            'Thu, Jan 18, 2024',
            'Fri, Jan 19, 2024',
            'Sat, Jan 20, 2024',
        ])->and(array_unique(array_column($preview, 'formatted_time')))->toBe(['9:30 AM']);
    });

    test('the form preview shows the set time after a DST-gap start date', function (): void {
        Carbon::setTestNow('2024-03-01 12:00:00 UTC');

        $rrule = app(RRuleService::class)->buildRRule(new RRuleConfigData(
            frequency: RecurrenceFrequency::DAILY,
            startDate: now()->parse('2024-03-10'),
        ));

        $preview = app(OccurrenceService::class)->getOccurrencesPreview('02:30', $rrule, 3, 'America/New_York');

        expect(array_column($preview, 'formatted_date'))->toBe(['Sun, Mar 10, 2024', 'Mon, Mar 11, 2024', 'Tue, Mar 12, 2024'])
            ->and(array_column($preview, 'formatted_time'))->toBe(['3:30 AM', '2:30 AM', '2:30 AM']);
    });

    test('the form preview keeps the end date of a rule without a start date', function (): void {
        Carbon::setTestNow('2024-01-15 12:00:00 UTC');

        $preview = app(OccurrenceService::class)->getOccurrencesPreview('09:30', 'FREQ=DAILY;UNTIL=20240120T000000Z', 10, 'America/New_York');

        expect(array_column($preview, 'formatted_date'))->toBe([
            'Mon, Jan 15, 2024',
            'Tue, Jan 16, 2024',
            'Wed, Jan 17, 2024',
            'Thu, Jan 18, 2024',
            'Fri, Jan 19, 2024',
            'Sat, Jan 20, 2024',
        ]);
    });

    test('the form preview of a rule with a count lists that many runs', function (): void {
        Carbon::setTestNow('2024-01-10 12:00:00 UTC');

        $preview = app(OccurrenceService::class)->getOccurrencesPreview('09:30', 'DTSTART:20240115T000000Z' . "\n" . 'RRULE:FREQ=DAILY;COUNT=3', 10, 'America/New_York');

        expect(array_column($preview, 'formatted_date'))->toBe(['Mon, Jan 15, 2024', 'Tue, Jan 16, 2024', 'Wed, Jan 17, 2024']);
    });

    test('a schedule whose time falls in a DST gap on its start date runs at its set time from the next day and logs the adjustment', function (): void {
        Carbon::setTestNow('2024-03-01 12:00:00 UTC');
        Log::spy();

        $schedule = CustomReportSchedule::factory()->make([
            'custom_report_id' => CustomReport::factory()->createSimple()->id,
            'start_date' => '2024-03-10',
            'time' => '02:30',
            'timezone' => 'America/New_York',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
        ]);

        $occurrences = array_map(
            fn ($occurrence): string => $occurrence->format('Y-m-d H:i'),
            app(RRuleService::class)->getScheduleOccurrences($schedule, 3),
        );

        expect($occurrences)->toBe(['2024-03-10 03:30', '2024-03-11 02:30', '2024-03-12 02:30']);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => $message === 'Schedule time adjusted due to DST transition');
    });
});

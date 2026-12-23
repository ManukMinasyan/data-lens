<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Padmission\DataLens\Data\ApiSettingsData;
use Padmission\DataLens\Data\RRuleConfigData;
use Padmission\DataLens\Enums\RecurrenceFrequency;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Services\RRuleService;

beforeEach(function () {
    // Configure Laravel to use CarbonImmutable
    Date::use(CarbonImmutable::class);
});

afterEach(function () {
    // Reset to default Carbon
    Date::use(Carbon::class);
    Carbon::setTestNow();
});

test('data lens works correctly with CarbonImmutable', function () {
    // Test 1: Basic date operations return CarbonImmutable
    $today = today();
    $now = now();

    expect($today)->toBeInstanceOf(CarbonImmutable::class);
    expect($now)->toBeInstanceOf(CarbonImmutable::class);

    // Test 2: Date operations preserve immutability
    $originalDate = now();
    $originalString = $originalDate->toDateTimeString();

    $modifiedDate = $originalDate->addDay();

    expect($modifiedDate)->toBeInstanceOf(CarbonImmutable::class);
    expect($originalDate->toDateTimeString())->toBe($originalString);
    expect($modifiedDate->toDateTimeString())->not->toBe($originalString);

    // Test 3: CustomReportSchedule model works with CarbonImmutable
    $report = CustomReport::factory()->create();
    $schedule = CustomReportSchedule::factory()->create([
        'custom_report_id' => $report->id,
        'rrule' => 'FREQ=DAILY;INTERVAL=1',
        'time' => '09:00',
        'timezone' => 'America/New_York',
    ]);

    $nextRunLocal = $schedule->next_run_in_local_timezone;
    expect($nextRunLocal)->toBeInstanceOf(CarbonImmutable::class)
        ->and($nextRunLocal->timezone->getName())->toBe('America/New_York');

    // Test 4: RRuleService works with CarbonImmutable
    $service = app(RRuleService::class);
    $config = new RRuleConfigData(
        frequency: RecurrenceFrequency::DAILY,
        interval: 1,
        startDate: now(),
        endDate: now()->addMonth(),
    );

    expect($config->startDate)->toBeInstanceOf(CarbonImmutable::class);
    expect($config->endDate)->toBeInstanceOf(CarbonImmutable::class);

    $rrule = $service->buildRRule($config);
    expect($rrule)->toContain('FREQ=DAILY');

    $nextOccurrence = $service->getNextOccurrence($rrule, now());
    expect($nextOccurrence)->toBeInstanceOf(CarbonImmutable::class);

    // Test 5: ApiSettingsData works with CarbonImmutable
    $expiresAt = now()->addDays(30);
    $settings = new ApiSettingsData(
        enabled: true,
        apiKeyExpiresAt: $expiresAt
    );

    expect($settings->apiKeyExpiresAt)->toBeInstanceOf(CarbonImmutable::class)
        ->and($settings->apiKeyExpiresAt->equalTo($expiresAt))->toBeTrue();

    // Test 6: Date parsing returns CarbonImmutable
    $parsed = now()->parse('2024-01-15 10:00:00');
    expect($parsed)->toBeInstanceOf(CarbonImmutable::class)
        ->and($parsed->format('Y-m-d H:i:s'))->toBe('2024-01-15 10:00:00');

    // Test 7: Timezone operations preserve immutability
    $utcDate = now('UTC');
    $nyDate = $utcDate->setTimezone('America/New_York');

    expect($nyDate)->toBeInstanceOf(CarbonImmutable::class)
        ->and($utcDate)->not->toBe($nyDate)
        ->and($utcDate->timezone->getName())->toBe('UTC')
        ->and($nyDate->timezone->getName())->toBe('America/New_York');
});

test('a schedule keeps its start time in its own timezone with CarbonImmutable', function (): void {
    Carbon::setTestNow('2024-01-14 22:00:00 UTC');
    Log::spy();

    $schedule = CustomReportSchedule::factory()->make([
        'custom_report_id' => CustomReport::factory()->create()->id,
        'start_date' => '2024-01-15',
        'time' => '09:30',
        'timezone' => 'Asia/Tokyo',
        'rrule' => 'FREQ=DAILY;INTERVAL=1',
    ]);

    $service = app(RRuleService::class);
    $nextOccurrence = $service->calculateNextOccurrence($schedule);

    expect($nextOccurrence->timezone->getName())->toBe('UTC')
        ->and($nextOccurrence->toDateTimeString())->toBe('2024-01-15 00:30:00');

    $occurrences = $service->getScheduleOccurrences($schedule, 3);

    expect(array_map(fn (CarbonInterface $occurrence): string => $occurrence->format('Y-m-d H:i e'), $occurrences))
        ->toBe([
            '2024-01-15 09:30 Asia/Tokyo',
            '2024-01-16 09:30 Asia/Tokyo',
            '2024-01-17 09:30 Asia/Tokyo',
        ]);

    Log::shouldNotHaveReceived('warning');
});

test('a saved schedule stores its next run in UTC with CarbonImmutable', function (): void {
    Carbon::setTestNow('2024-01-15 10:00:00 UTC');

    $schedule = CustomReportSchedule::factory()->create([
        'start_date' => '2024-01-15',
        'time' => '09:30',
        'timezone' => 'America/New_York',
        'rrule' => 'FREQ=DAILY;INTERVAL=1',
    ]);

    expect($schedule->refresh()->next_run_at->toDateTimeString())->toBe('2024-01-15 14:30:00')
        ->and($schedule->next_run_in_local_timezone->format('Y-m-d H:i'))->toBe('2024-01-15 09:30');
});

test('refreshing schedules corrects a next run stored before the immutable fix', function (): void {
    Carbon::setTestNow('2024-01-15 10:00:00 UTC');

    $schedule = CustomReportSchedule::factory()->create([
        'start_date' => '2024-01-15',
        'time' => '09:30',
        'timezone' => 'America/New_York',
        'rrule' => 'FREQ=DAILY;INTERVAL=1',
    ]);
    CustomReportSchedule::query()->whereKey($schedule->getKey())->update(['next_run_at' => '2024-01-15 19:00:00']);

    expect($schedule->refresh()->next_run_at->toDateTimeString())->toBe('2024-01-15 19:00:00');

    Artisan::call('data-lens:refresh-schedules');

    expect($schedule->refresh()->next_run_at->toDateTimeString())->toBe('2024-01-15 14:30:00');
});

test('refreshing schedules leaves a due run for the scheduler', function (): void {
    Carbon::setTestNow('2024-01-15 10:00:00 UTC');

    $schedule = CustomReportSchedule::factory()->create([
        'start_date' => '2024-01-15',
        'time' => '09:30',
        'timezone' => 'America/New_York',
        'rrule' => 'FREQ=DAILY;INTERVAL=1',
    ]);
    CustomReportSchedule::query()->whereKey($schedule->getKey())->update(['next_run_at' => '2024-01-15 09:55:00']);

    Artisan::call('data-lens:refresh-schedules');

    expect($schedule->refresh()->next_run_at->toDateTimeString())->toBe('2024-01-15 09:55:00');
});

test('refreshing schedules continues past a schedule that fails to recalculate', function (): void {
    Carbon::setTestNow('2024-01-15 10:00:00 UTC');

    $attributes = [
        'start_date' => '2024-01-15',
        'time' => '09:30',
        'timezone' => 'America/New_York',
        'rrule' => 'FREQ=DAILY;INTERVAL=1',
    ];
    $broken = CustomReportSchedule::factory()->create($attributes);
    $healthy = CustomReportSchedule::factory()->create($attributes);
    CustomReportSchedule::query()->whereKey($broken->getKey())->update(['rrule' => 'FREQ=HOURLY']);
    CustomReportSchedule::query()->update(['next_run_at' => '2024-01-15 19:00:00']);

    $exitCode = Artisan::call('data-lens:refresh-schedules');

    expect($exitCode)->toBe(1)
        ->and($broken->refresh()->next_run_at->toDateTimeString())->toBe('2024-01-15 19:00:00')
        ->and($healthy->refresh()->next_run_at->toDateTimeString())->toBe('2024-01-15 14:30:00');
});

test('refreshing schedules keeps a stale run when the corrected run for that day has passed', function (): void {
    Carbon::setTestNow('2024-01-14 19:00:00 UTC');

    $schedule = CustomReportSchedule::factory()->create([
        'start_date' => '2024-01-10',
        'time' => '09:30',
        'timezone' => 'America/New_York',
        'rrule' => 'FREQ=DAILY;INTERVAL=1',
    ]);
    CustomReportSchedule::query()->whereKey($schedule->getKey())->update(['next_run_at' => '2024-01-15 19:00:00']);

    Carbon::setTestNow('2024-01-15 15:00:00 UTC');

    Artisan::call('data-lens:refresh-schedules');

    expect($schedule->refresh()->next_run_at->toDateTimeString())->toBe('2024-01-15 19:00:00');
});

test('refreshing schedules keeps the stored run of a schedule with no updated time', function (): void {
    Carbon::setTestNow('2024-01-15 10:00:00 UTC');

    $schedule = CustomReportSchedule::factory()->create([
        'start_date' => '2024-01-10',
        'time' => '09:30',
        'timezone' => 'America/New_York',
        'rrule' => 'FREQ=DAILY;INTERVAL=1',
    ]);
    CustomReportSchedule::query()->whereKey($schedule->getKey())->update(['next_run_at' => '2024-01-15 19:00:00', 'updated_at' => null]);

    Carbon::setTestNow('2024-01-15 15:00:00 UTC');

    Artisan::call('data-lens:refresh-schedules');

    expect($schedule->refresh()->next_run_at->toDateTimeString())->toBe('2024-01-15 19:00:00');
});

test('refreshing schedules continues past a schedule that fails to save', function (string $failure): void {
    Carbon::setTestNow('2024-01-15 10:00:00 UTC');

    $attributes = [
        'start_date' => '2024-01-15',
        'time' => '09:30',
        'timezone' => 'America/New_York',
        'rrule' => 'FREQ=DAILY;INTERVAL=1',
    ];
    $broken = CustomReportSchedule::factory()->create($attributes);
    $healthy = CustomReportSchedule::factory()->create($attributes);
    CustomReportSchedule::query()->update(['next_run_at' => '2024-01-15 19:00:00']);

    CustomReportSchedule::saving(function (CustomReportSchedule $schedule) use ($broken, $failure): ?bool {
        if (! $schedule->is($broken)) {
            return null;
        }

        if ($failure === 'throws') {
            throw new RuntimeException('Save failed');
        }

        return false;
    });

    $exitCode = Artisan::call('data-lens:refresh-schedules');

    expect($exitCode)->toBe(1)
        ->and($broken->refresh()->next_run_at->toDateTimeString())->toBe('2024-01-15 19:00:00')
        ->and($healthy->refresh()->next_run_at->toDateTimeString())->toBe('2024-01-15 14:30:00');
})->with(['throws', 'refuses']);

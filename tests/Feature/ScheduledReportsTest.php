<?php

use Carbon\Carbon;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Padmission\DataLens\Enums\DayPosition;
use Padmission\DataLens\Enums\MonthlyPatternType;
use Padmission\DataLens\Enums\RecurrenceFrequency;
use Padmission\DataLens\Enums\ScheduleStatus;
use Padmission\DataLens\Enums\WeekDay;
use Padmission\DataLens\Jobs\GenerateAndSendReportJob;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Models\CustomReportScheduleRecipient;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ManageCustomReportSchedules;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\SchedulesRelationManager;
use Padmission\DataLens\Tests\Fixtures\Models\User;

describe('Schedule Creation and Basic Functionality', function () {
    test('can create a basic schedule', function () {
        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'name' => 'Daily Report',
            'time' => '09:00',
            'timezone' => 'UTC',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
        ]);

        expect($schedule->name)->toBe('Daily Report')
            ->and($schedule->time)->toBe('09:00')
            ->and($schedule->timezone)->toBe('UTC')
            ->and($schedule->rrule)->toBe('FREQ=DAILY;INTERVAL=1')
            ->and($schedule->status)->toBe(ScheduleStatus::ACTIVE)
            ->and($schedule->isActive())->toBeTrue();
    });

    test('schedule automatically calculates next run time on creation', function () {
        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '14:30',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
        ]);

        expect($schedule->next_run_at)->not->toBeNull()
            ->and($schedule->next_run_at)->toBeInstanceOf(Carbon::class);

        // The Next run should be today at 14:30 or tomorrow if past that time
        $expectedTime = Carbon::today('UTC')->setTime(14, 30);
        if ($expectedTime->isPast()) {
            $expectedTime->addDay();
        }

        expect($schedule->next_run_at->format('H:i'))->toBe('14:30');
    });

    test('can add recipients to a schedule', function () {
        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
        ]);

        $recipient = CustomReportScheduleRecipient::factory()->create([
            'report_schedule_id' => $schedule->id,
            'email' => 'test@example.com',
            'name' => 'Test User',
        ]);

        expect($schedule->recipients()->count())->toBe(1)
            ->and($schedule->recipients->first()->email)->toBe('test@example.com')
            ->and($schedule->recipients->first()->name)->toBe('Test User');
    });
});

describe('Schedule Due Detection', function () {
    test('isDue() returns true when schedule is due in UTC', function () {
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

        // Manually set next_run_at to a time in the past (after model is saved)
        $schedule->next_run_at = Carbon::parse('2024-01-15 09:00:00 UTC');
        $schedule->saveQuietly(); // Use saveQuietly to bypass the boot method

        expect($schedule->isDue())->toBeTrue();
    });

    test('isDue() returns false when schedule is not yet due', function () {
        Carbon::setTestNow('2024-01-15 08:00:00');

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '09:00',
            'timezone' => 'UTC',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
            'next_run_at' => Carbon::parse('2024-01-15 09:00:00 UTC'),
        ]);

        expect($schedule->isDue())->toBeFalse();
    });

    test('isDue() returns false for inactive schedules', function () {
        Carbon::setTestNow('2024-01-15 10:00:00');

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->inactive()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '09:00',
            'timezone' => 'UTC',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
            'next_run_at' => Carbon::parse('2024-01-15 09:00:00 UTC'),
        ]);

        expect($schedule->isDue())->toBeFalse();
    });
});

describe('Timezone Handling', function () {
    test('schedule with New York timezone calculates next run correctly', function () {
        Carbon::setTestNow('2024-01-15 12:00:00 UTC'); // 7am EST

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '09:00', // 9am local time
            'timezone' => 'America/New_York',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
        ]);

        // FIXED: RRuleService now respects Carbon test time by setting DTSTART
        // Test time is January 15 (EST), so 9am EST = 2pm UTC = 14:00

        expect($schedule->next_run_at)->not->toBeNull()
            ->and($schedule->next_run_at->format('H:i'))->toBe('14:00');
    });

    test('schedule with Tokyo timezone calculates next run correctly', function () {
        Carbon::setTestNow('2024-01-15 12:00:00 UTC'); // 9pm JST

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'time' => '09:00', // 9am local time
            'timezone' => 'Asia/Tokyo',
            'rrule' => 'FREQ=DAILY;INTERVAL=1',
        ]);

        // Next run should be at 9am JST = 12am UTC (assuming JST is UTC+9)
        expect($schedule->next_run_at)->not->toBeNull();

        // The time should be stored in UTC in the database
        // 9am JST = 12am UTC (midnight UTC)
        $expectedUtcTime = Carbon::parse('2024-01-16 00:00:00 UTC'); // Next day at midnight UTC

        expect($schedule->next_run_at->format('H:i'))->toBe('00:00');
    });
});

describe('Schedules page', function () {
    test('lists a schedule that runs on a weekday position of the month', function (DayPosition $position) {
        $descriptions = [
            DayPosition::FIRST->value => 'Every month on the first Monday',
            DayPosition::SECOND->value => 'Every month on the second Monday',
            DayPosition::THIRD->value => 'Every month on the third Monday',
            DayPosition::FOURTH->value => 'Every month on the fourth Monday',
            DayPosition::LAST->value => 'Every month on the last Monday',
        ];

        expect($descriptions)->toHaveKey($position->value);

        config()->set('data-lens.scheduling.enabled', true);
        $user = User::factory()->create();
        $this->actingAs($user);
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'rrule' => "FREQ=MONTHLY;INTERVAL=1;BYDAY=MO;BYSETPOS={$position->value}",
        ]);

        Livewire::test(ManageCustomReportSchedules::class, ['record' => $report->getKey()])
            ->assertCanSeeTableRecords([$schedule])
            ->assertSee($descriptions[$position->value]);
    })->with(DayPosition::cases());

    test('creates a schedule that runs on a weekday position of the month', function () {
        config()->set('data-lens.scheduling.enabled', true);

        $user = User::factory()->create();
        $this->actingAs($user);
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        Livewire::test(ManageCustomReportSchedules::class, ['record' => $report->getKey()])
            ->mountAction(TestAction::make(CreateAction::class)->table())
            ->fillForm([
                'name' => 'Second Tuesday',
                'recurrence_frequency' => RecurrenceFrequency::MONTHLY->value,
                'recurrence_monthly_type' => MonthlyPatternType::DAY->value,
                'recurrence_monthly_position' => DayPosition::SECOND->value,
                'recurrence_monthly_day' => WeekDay::TUESDAY->value,
                'recipients' => [['email' => 'reports@example.com']],
            ])
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertSee('Every month on the second Tuesday');

        expect(CustomReportSchedule::query()->sole()->rrule)->toContain('FREQ=MONTHLY;BYDAY=TU;BYSETPOS=2');
    });

    test('keeps the stored recurrence when an edit leaves it untouched', function (string $component, string $rrule) {
        config()->set('data-lens.scheduling.enabled', true);

        $user = User::factory()->create();
        $this->actingAs($user);
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'rrule' => $rrule,
        ]);
        CustomReportScheduleRecipient::create(['report_schedule_id' => $schedule->id, 'email' => 'reports@example.com']);

        $parameters = match ($component) {
            ManageCustomReportSchedules::class => ['record' => $report->getKey()],
            SchedulesRelationManager::class => ['ownerRecord' => $report, 'pageClass' => ViewCustomReport::class],
        };

        Livewire::test($component, $parameters)
            ->mountAction(TestAction::make(EditAction::class)->table($schedule))
            ->fillForm(['name' => 'Renamed'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        expect($schedule->refresh())
            ->name->toBe('Renamed')
            ->rrule->toBe($rrule);
    })->with([
        'schedules page' => [ManageCustomReportSchedules::class],
        'report schedules tab' => [SchedulesRelationManager::class],
    ])->with([
        'second Tuesday, 12 times' => ['FREQ=MONTHLY;INTERVAL=1;BYDAY=2TU;COUNT=12'],
        'every other Monday and Wednesday, 30 times' => ['FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,WE;COUNT=30'],
    ]);

    test('rebuilds a recurrence the browser rewrote on an otherwise untouched edit', function (string $component) {
        config()->set('data-lens.scheduling.enabled', true);

        $user = User::factory()->create();
        $this->actingAs($user);
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'rrule' => 'FREQ=WEEKLY;INTERVAL=1;BYDAY=MO',
        ]);
        CustomReportScheduleRecipient::create(['report_schedule_id' => $schedule->id, 'email' => 'reports@example.com']);

        $parameters = match ($component) {
            ManageCustomReportSchedules::class => ['record' => $report->getKey()],
            SchedulesRelationManager::class => ['ownerRecord' => $report, 'pageClass' => ViewCustomReport::class],
        };

        Livewire::test($component, $parameters)
            ->mountAction(TestAction::make(EditAction::class)->table($schedule))
            ->fillForm(['rrule' => 'FREQ=SECONDLY;INTERVAL=1'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        expect($schedule->refresh()->rrule)
            ->toContain('FREQ=WEEKLY')
            ->toContain('BYDAY=MO')
            ->not->toContain('SECONDLY');
    })->with([
        'schedules page' => [ManageCustomReportSchedules::class],
        'report schedules tab' => [SchedulesRelationManager::class],
    ]);

    test('does not silently replace a stored recurrence the form cannot show', function (string $component) {
        config()->set('data-lens.scheduling.enabled', true);

        $user = User::factory()->create();
        $this->actingAs($user);
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'rrule' => 'FREQ=WEEKLY;INTERVAL=1;BYDAY=MO',
        ]);
        CustomReportScheduleRecipient::create(['report_schedule_id' => $schedule->id, 'email' => 'reports@example.com']);
        // A legacy rule above today's interval cap.
        CustomReportSchedule::query()->whereKey($schedule->getKey())->update(['rrule' => 'FREQ=WEEKLY;INTERVAL=1001;BYDAY=MO']);

        $parameters = match ($component) {
            ManageCustomReportSchedules::class => ['record' => $report->getKey()],
            SchedulesRelationManager::class => ['ownerRecord' => $report, 'pageClass' => ViewCustomReport::class],
        };

        Livewire::test($component, $parameters)
            ->mountAction(TestAction::make(EditAction::class)->table($schedule))
            ->callMountedAction()
            ->assertHasFormErrors(['start_date' => 'required']);

        expect($schedule->refresh()->rrule)->toBe('FREQ=WEEKLY;INTERVAL=1001;BYDAY=MO');
    })->with([
        'schedules page' => [ManageCustomReportSchedules::class],
        'report schedules tab' => [SchedulesRelationManager::class],
    ]);

    test('rebuilds the recurrence when an edit changes it', function (string $component) {
        config()->set('data-lens.scheduling.enabled', true);

        $user = User::factory()->create();
        $this->actingAs($user);
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'rrule' => 'FREQ=WEEKLY;INTERVAL=1;BYDAY=MO;COUNT=12',
        ]);
        CustomReportScheduleRecipient::create(['report_schedule_id' => $schedule->id, 'email' => 'reports@example.com']);

        $parameters = match ($component) {
            ManageCustomReportSchedules::class => ['record' => $report->getKey()],
            SchedulesRelationManager::class => ['ownerRecord' => $report, 'pageClass' => ViewCustomReport::class],
        };

        Livewire::test($component, $parameters)
            ->mountAction(TestAction::make(EditAction::class)->table($schedule))
            ->fillForm(['recurrence_interval' => 3])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        expect($schedule->refresh()->rrule)
            ->toContain('FREQ=WEEKLY;INTERVAL=3;BYDAY=MO')
            ->not->toContain('COUNT');
    })->with([
        'schedules page' => [ManageCustomReportSchedules::class],
        'report schedules tab' => [SchedulesRelationManager::class],
    ]);

    test('opens a schedule that starts before 1970 with its rule and asks for a new start date', function (string $component, string $rrule) {
        config()->set('data-lens.scheduling.enabled', true);

        $user = User::factory()->create();
        $this->actingAs($user);
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->createQuietly([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
            'start_date' => '1969-06-02',
            'rrule' => $rrule,
        ]);
        CustomReportScheduleRecipient::create(['report_schedule_id' => $schedule->id, 'email' => 'reports@example.com']);

        $parameters = match ($component) {
            ManageCustomReportSchedules::class => ['record' => $report->getKey()],
            SchedulesRelationManager::class => ['ownerRecord' => $report, 'pageClass' => ViewCustomReport::class],
        };

        $form = Livewire::test($component, $parameters)
            ->mountAction(TestAction::make(EditAction::class)->table($schedule))
            ->assertSchemaStateSet([
                'start_date' => null,
                'recurrence_frequency' => RecurrenceFrequency::MONTHLY->value,
                'recurrence_interval' => 2,
                'recurrence_monthly_type' => MonthlyPatternType::DAY->value,
                'recurrence_monthly_position' => DayPosition::SECOND->value,
                'recurrence_monthly_day' => WeekDay::TUESDAY->value,
            ], 'mountedActionSchema0');

        $form->callMountedAction()->assertHasFormErrors(['start_date' => 'required']);

        $form->fillForm(['start_date' => '2027-01-12'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        expect($schedule->refresh())
            ->start_date->toDateString()->toBe('2027-01-12')
            ->rrule->toContain('INTERVAL=2;BYDAY=TU;BYSETPOS=2')
            ->rrule->not->toContain('1969');
    })->with([
        'schedules page' => [ManageCustomReportSchedules::class],
        'report schedules tab' => [SchedulesRelationManager::class],
    ])->with([
        'start in the rule' => ["DTSTART:19690602T090000Z\nRRULE:FREQ=MONTHLY;INTERVAL=2;BYDAY=TU;BYSETPOS=2"],
        'start only on the schedule' => ['FREQ=MONTHLY;INTERVAL=2;BYDAY=TU;BYSETPOS=2'],
    ]);

    test('stops queueing manual sends after five a minute', function (string $component) {
        Queue::fake();
        config()->set('data-lens.scheduling.enabled', true);

        $user = User::factory()->create();
        $this->actingAs($user);
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
        ]);

        $parameters = match ($component) {
            ManageCustomReportSchedules::class => ['record' => $report->getKey()],
            SchedulesRelationManager::class => ['ownerRecord' => $report, 'pageClass' => ViewCustomReport::class],
        };

        $page = Livewire::test($component, $parameters);
        foreach (range(1, 6) as $attempt) {
            $page->callAction(TestAction::make('send_now')->table($schedule), ['test_email' => 'reports@example.com']);
        }

        Queue::assertPushed(GenerateAndSendReportJob::class, 5);
        expect($schedule->history()->count())->toBe(5);
    })->with([
        'schedules page' => [ManageCustomReportSchedules::class],
        'report schedules tab' => [SchedulesRelationManager::class],
    ]);

    test('refuses a manual send when a concurrent request already used the last slot', function (string $component) {
        Queue::fake();
        config()->set('data-lens.scheduling.enabled', true);

        $user = User::factory()->create();
        $this->actingAs($user);
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
        ]);

        $staleReadLimiter = new class(app('cache')->store()) extends Illuminate\Cache\RateLimiter
        {
            public function attempts($key)
            {
                return 4;
            }
        };
        RateLimiter::swap($staleReadLimiter);
        foreach (range(1, 5) as $sent) {
            $staleReadLimiter->hit('data-lens:send-now:' . $user->id . ':' . $schedule->getKey(), 60);
        }

        $parameters = match ($component) {
            ManageCustomReportSchedules::class => ['record' => $report->getKey()],
            SchedulesRelationManager::class => ['ownerRecord' => $report, 'pageClass' => ViewCustomReport::class],
        };

        Livewire::test($component, $parameters)
            ->callAction(TestAction::make('send_now')->table($schedule), ['test_email' => 'reports@example.com']);

        Queue::assertNotPushed(GenerateAndSendReportJob::class);
    })->with([
        'schedules page' => [ManageCustomReportSchedules::class],
        'report schedules tab' => [SchedulesRelationManager::class],
    ]);

    test('labels the weekday field of a weekday position pattern', function (string $component) {
        config()->set('data-lens.scheduling.enabled', true);

        $user = User::factory()->create();
        $this->actingAs($user);
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);

        $parameters = match ($component) {
            ManageCustomReportSchedules::class => ['record' => $report->getKey()],
            SchedulesRelationManager::class => ['ownerRecord' => $report, 'pageClass' => ViewCustomReport::class],
        };

        Livewire::test($component, $parameters)
            ->mountAction(TestAction::make(CreateAction::class)->table())
            ->fillForm([
                'recurrence_frequency' => RecurrenceFrequency::MONTHLY->value,
                'recurrence_monthly_type' => MonthlyPatternType::DAY->value,
            ])
            ->assertFormFieldExists(
                'recurrence_monthly_day',
                checkFieldUsing: fn (Select $field): bool => $field->getLabel() === 'Day',
            );
    })->with([
        'schedules page' => [ManageCustomReportSchedules::class],
        'report schedules tab' => [SchedulesRelationManager::class],
    ]);
});

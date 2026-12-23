<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Padmission\DataLens\Enums\ScheduleHistoryStatus;
use Padmission\DataLens\Jobs\GenerateAndSendReportJob;
use Padmission\DataLens\Jobs\GenerateScheduledExportJob;
use Padmission\DataLens\Jobs\SendScheduledReportEmailsJob;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Models\CustomReportScheduleHistory;
use Padmission\DataLens\Models\CustomReportScheduleRecipient;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

describe('GenerateAndSendReportJob', function (): void {
    beforeEach(function (): void {
        Queue::fake();
        Bus::fake();
    });

    test('job is configured with correct properties', function (): void {
        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
        ]);
        $history = CustomReportScheduleHistory::factory()->create([
            'report_schedule_id' => $schedule->id,
        ]);

        $job = new GenerateAndSendReportJob($schedule, $history);

        expect($job->deleteWhenMissingModels)->toBeTrue();
    });

    test('job deletes history when schedule is inactive', function (): void {
        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->inactive()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
        ]);
        $history = CustomReportScheduleHistory::factory()->create([
            'report_schedule_id' => $schedule->id,
        ]);

        $job = new GenerateAndSendReportJob($schedule, $history);
        $job->handle();

        expect(CustomReportScheduleHistory::find($history->id))->toBeNull();

        Bus::assertNotDispatched(GenerateScheduledExportJob::class);
    });

    test('job deletes history when no recipients exist', function (): void {
        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
        ]);
        $history = CustomReportScheduleHistory::factory()->create([
            'report_schedule_id' => $schedule->id,
        ]);

        expect($schedule->recipients()->count())->toBe(0);

        $job = new GenerateAndSendReportJob($schedule, $history);
        $job->handle();

        expect(CustomReportScheduleHistory::find($history->id))->toBeNull();

        Bus::assertNotDispatched(GenerateScheduledExportJob::class);
    });

    test('job dispatches export job chain when valid', function (): void {
        $user = User::factory()->create();
        $this->actingAs($user);
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
        ]);

        CustomReportScheduleRecipient::factory()->create([
            'report_schedule_id' => $schedule->id,
            'email' => 'test@example.com',
        ]);

        $history = CustomReportScheduleHistory::factory()->create([
            'report_schedule_id' => $schedule->id,
            'status' => ScheduleHistoryStatus::PENDING,
        ]);

        $job = new GenerateAndSendReportJob($schedule, $history);
        $job->handle();

        Bus::assertChained([
            GenerateScheduledExportJob::class,
            SendScheduledReportEmailsJob::class,
        ]);
    });

    test('job respects queue configuration', function (): void {
        config(['data-lens.scheduling.queue' => 'reports']);

        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
        ]);
        $history = CustomReportScheduleHistory::factory()->create([
            'report_schedule_id' => $schedule->id,
        ]);

        $job = new GenerateAndSendReportJob($schedule, $history);

        expect($job->queue)->toBe('reports');
    });

    test('job serializes models correctly', function (): void {
        $user = User::factory()->create();
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
        ]);
        $history = CustomReportScheduleHistory::factory()->create([
            'report_schedule_id' => $schedule->id,
        ]);

        $job = new GenerateAndSendReportJob($schedule, $history);

        $serialized = serialize($job);
        $unserialized = unserialize($serialized);

        expect($unserialized->schedule->id)->toBe($schedule->id)
            ->and($unserialized->history->id)->toBe($history->id);
    });

    test('job allows manual send without recipients', function (): void {
        $user = User::factory()->create();
        $this->actingAs($user);
        $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $report->id,
            'creator_id' => $user->id,
        ]);

        expect($schedule->recipients()->count())->toBe(0);

        $history = CustomReportScheduleHistory::factory()->create([
            'report_schedule_id' => $schedule->id,
            'metadata' => ['manual_send' => true],
        ]);

        $job = new GenerateAndSendReportJob($schedule, $history);
        $job->handle();

        expect(CustomReportScheduleHistory::find($history->id))->not->toBeNull();

        Bus::assertChained([
            GenerateScheduledExportJob::class,
            SendScheduledReportEmailsJob::class,
        ]);
    });
});

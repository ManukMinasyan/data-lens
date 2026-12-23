<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Padmission\DataLens\Enums\ColumnType;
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

describe('Scheduled Report End-to-End Integration', function (): void {
    beforeEach(function (): void {
        $this->reportUsers = User::factory()->count(5)->create();

        $this->creator = User::factory()->create([
            'name' => 'Report Creator',
            'email' => 'creator@example.com',
        ]);
        $this->actingAs($this->creator);

        $this->customReport = CustomReport::factory()->createSimple([
            'creator_id' => $this->creator->id,
            'name' => 'User List Report',
            'data_model' => User::class,
            'columns' => [
                [
                    'field' => 'name',
                    'label' => 'Name',
                    'type' => ColumnType::TEXT->value,
                ],
                [
                    'field' => 'email',
                    'label' => 'Email',
                    'type' => ColumnType::TEXT->value,
                ],
                [
                    'field' => 'created_at',
                    'label' => 'Created',
                    'type' => ColumnType::DATE_TIME->value,
                ],
            ],
            'filters' => [],
        ]);

        Storage::fake('local');
    });

    test('generate scheduled export job handles failure correctly', function (): void {
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $this->customReport->id,
            'creator_id' => $this->creator->id,
        ]);

        CustomReportScheduleRecipient::factory()->create([
            'report_schedule_id' => $schedule->id,
            'email' => 'recipient@example.com',
        ]);

        $history = CustomReportScheduleHistory::factory()->create([
            'report_schedule_id' => $schedule->id,
            'status' => ScheduleHistoryStatus::PENDING,
        ]);

        Mail::fake();

        $job = new GenerateScheduledExportJob($schedule, $history);
        $exception = new Exception('Export failed');

        $job->failed($exception);

        $history->refresh();
        expect($history->status)->toBe(ScheduleHistoryStatus::FAILED)
            ->and($history->error_message)->toBe('Export failed')
            ->and($history->completed_at)->not->toBeNull();

        Mail::assertNothingSent();
    });

    test('inactive schedule is skipped correctly', function (): void {
        $schedule = CustomReportSchedule::factory()->inactive()->create([
            'custom_report_id' => $this->customReport->id,
            'creator_id' => $this->creator->id,
        ]);

        $history = CustomReportScheduleHistory::factory()->create([
            'report_schedule_id' => $schedule->id,
            'status' => ScheduleHistoryStatus::PENDING,
        ]);

        Mail::fake();
        Bus::fake();

        $job = new GenerateAndSendReportJob($schedule, $history);
        $job->handle();

        expect(CustomReportScheduleHistory::find($history->id))->toBeNull();

        Bus::assertNotDispatched(GenerateScheduledExportJob::class);

        Mail::assertNothingSent();
    });

    test('schedule with no recipients is skipped correctly', function (): void {
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $this->customReport->id,
            'creator_id' => $this->creator->id,
        ]);

        $history = CustomReportScheduleHistory::factory()->create([
            'report_schedule_id' => $schedule->id,
            'status' => ScheduleHistoryStatus::PENDING,
        ]);

        Mail::fake();
        Bus::fake();

        $job = new GenerateAndSendReportJob($schedule, $history);
        $job->handle();

        expect(CustomReportScheduleHistory::find($history->id))->toBeNull();

        Bus::assertNotDispatched(GenerateScheduledExportJob::class);

        Mail::assertNothingSent();
    });

    test('valid schedule dispatches job chain', function (): void {
        $schedule = CustomReportSchedule::factory()->create([
            'custom_report_id' => $this->customReport->id,
            'creator_id' => $this->creator->id,
        ]);

        CustomReportScheduleRecipient::factory()->create([
            'report_schedule_id' => $schedule->id,
            'email' => 'recipient@example.com',
        ]);

        $history = CustomReportScheduleHistory::factory()->create([
            'report_schedule_id' => $schedule->id,
            'status' => ScheduleHistoryStatus::PENDING,
        ]);

        Bus::fake();

        $job = new GenerateAndSendReportJob($schedule, $history);
        $job->handle();

        Bus::assertChained([
            GenerateScheduledExportJob::class,
            SendScheduledReportEmailsJob::class,
        ]);
    });
});

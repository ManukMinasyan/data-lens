<?php

use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Jobs\ExportRangeJob;
use Padmission\DataLens\Models\DataLensExport;
use Padmission\DataLens\Support\Utils;

afterEach(function (): void {
    Carbon::setTestNow();
});

it('prunes terminal exports past the retention window and keeps active or recent ones', function (): void {
    [$report] = seedReportWithRows(1);

    Carbon::setTestNow('2026-01-01 00:00:00 UTC');

    $retentionDays = config('data-lens.exports.prune_after_days');

    $make = fn (ExportStatus $status, Carbon $createdAt): DataLensExport => DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => $status,
        'total_rows' => 1,
        'created_at' => $createdAt,
    ]);

    $staleCompleted = $make(ExportStatus::Completed, now()->subDays($retentionDays + 10));
    $staleFailed = $make(ExportStatus::Failed, now()->subDays($retentionDays + 10));
    $exactlyAtRetentionAge = $make(ExportStatus::Completed, now()->subDays($retentionDays));
    $activeButOld = $make(ExportStatus::Exporting, now()->subDays($retentionDays + 10));
    $recentCompleted = $make(ExportStatus::Completed, now()->subDays($retentionDays - 5));

    $this->artisan('data-lens:prune-exports')->assertSuccessful();

    expect(DataLensExport::query()->pluck('id')->all())
        ->toEqualCanonicalizing([
            $exactlyAtRetentionAge->id,
            $activeButOld->id,
            $recentCompleted->id,
        ]);

    expect(DataLensExport::query()->find($staleCompleted->id))->toBeNull()
        ->and(DataLensExport::query()->find($staleFailed->id))->toBeNull();
});

it('deletes the export file and its leftover parts with the record', function (): void {
    Storage::fake('local');
    [$report] = seedReportWithRows(1);
    Carbon::setTestNow('2026-01-01 00:00:00 UTC');
    $export = DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Failed,
        'total_rows' => 1,
        'file_path' => 'data-lens/exports/1/2025-11/export-1/report.csv',
        'created_at' => now()->subDays(config('data-lens.exports.prune_after_days') + 1),
    ]);
    $kept = DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Completed,
        'total_rows' => 1,
        'file_path' => 'data-lens/exports/1/2025-12/export-2/report.csv',
    ]);
    $disk = Storage::disk(Utils::getStorageDisk());
    $disk->put($export->file_path, 'old');
    $disk->put(ExportRangeJob::partPath($export, 0), 'part');
    $disk->put(ExportRangeJob::partPath($export, 7), 'orphaned part');
    $disk->put($kept->file_path, 'recent');

    $this->artisan('data-lens:prune-exports')->assertSuccessful();

    expect($disk->exists($export->file_path))->toBeFalse()
        ->and($disk->exists(ExportRangeJob::partPath($export, 0)))->toBeFalse()
        ->and($disk->exists(ExportRangeJob::partPath($export, 7)))->toBeFalse()
        ->and($disk->exists($kept->file_path))->toBeTrue()
        ->and(DataLensExport::query()->find($export->id))->toBeNull();
});

it('marks an active export with no recent progress as failed', function (): void {
    [$report] = seedReportWithRows(1);
    Carbon::setTestNow('2026-01-01 12:00:00 UTC');
    $stuck = DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 1,
    ]);
    Carbon::setTestNow(now()->addMinutes(config('data-lens.exports.stale_after_minutes') + 1));
    $progressing = DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 1,
    ]);

    $this->artisan('data-lens:prune-exports')->assertSuccessful();

    expect($stuck->fresh()->status)->toBe(ExportStatus::Failed)
        ->and($progressing->fresh()->status)->toBe(ExportStatus::Exporting);
});

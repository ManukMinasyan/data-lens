<?php

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Storage;
use Padmission\DataLens\Builder\InvalidReportDefinition;
use Padmission\DataLens\Data\ApiSettingsData;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Enums\LogicOperator;
use Padmission\DataLens\Exports\CustomReportExport;
use Padmission\DataLens\Jobs\ExportRangeJob;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\DataLensExport;
use Padmission\DataLens\Services\StreamingExportWriter;
use Padmission\DataLens\Support\Utils;
use Padmission\DataLens\Tests\Fixtures\Models\Contact;
use Padmission\DataLens\Tests\Fixtures\Models\Order;

beforeEach(function (): void {
    Storage::fake('local');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('writes its id range as a csv part and increments progress', function (): void {
    [$report, $ids] = seedReportWithRows(6);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 6,
    ]);

    (new ExportRangeJob($export, $ids[0], $ids[2], 0))->handle(app(StreamingExportWriter::class));

    $disk = Storage::disk(Utils::getStorageDisk());
    expect($disk->exists(ExportRangeJob::partPath($export, 0)))->toBeTrue()
        ->and($export->fresh()->processed_rows)->toBe(3);
});

it('writes nothing when its batch was cancelled', function (): void {
    [$report, $ids] = seedReportWithRows(2);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 2,
    ]);
    [$job, $batch] = (new ExportRangeJob($export, $ids[0], $ids[1], 0))->withFakeBatch();
    $batch->cancel();

    $job->handle(app(StreamingExportWriter::class));

    expect(Storage::disk(Utils::getStorageDisk())->exists(ExportRangeJob::partPath($export, 0)))->toBeFalse()
        ->and($export->fresh()->processed_rows)->toBe(0)
        ->and($export->fresh()->status)->toBe(ExportStatus::Exporting);
});

it('refuses to write a part once the report was moved onto a Data Lens model', function (): void {
    [$report, $ids] = seedReportWithRows(2);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 2,
    ]);
    $report->update(['data_model' => CustomReport::class]);

    expect(fn () => (new ExportRangeJob($export, $ids[0], $ids[1], 0))->handle(app(StreamingExportWriter::class)))
        ->toThrow(InvalidReportDefinition::class);

    expect(Storage::disk(Utils::getStorageDisk())->exists(ExportRangeJob::partPath($export, 0)))->toBeFalse();
});

it('overwrites its own part on retry without double rows', function (): void {
    [$report, $ids] = seedReportWithRows(4);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 4,
    ]);

    $job = new ExportRangeJob($export, $ids[0], $ids[3], 0);
    $job->handle(app(StreamingExportWriter::class));
    $job->handle(app(StreamingExportWriter::class));

    $disk = Storage::disk(Utils::getStorageDisk());
    $lines = explode("\n", trim($disk->get(ExportRangeJob::partPath($export, 0))));
    expect($lines)->toHaveCount(4)
        ->and($export->fresh()->processed_rows)->toBe(4);
});

it('resolves the same part path regardless of the current date', function (): void {
    [$report] = seedReportWithRows(1);

    Carbon::setTestNow('2024-01-15 23:50:00');
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 1,
    ]);

    $pathBeforeMidnight = ExportRangeJob::partPath($export, 0);

    Carbon::setTestNow('2024-01-16 00:10:00');
    $pathAfterMidnight = ExportRangeJob::partPath($export, 0);

    expect($pathAfterMidnight)->toBe($pathBeforeMidnight)
        ->and($pathBeforeMidnight)->toBe("data-lens/temp-exports/2024-01-15/export-{$export->getKey()}/part-0.csv");
});

it('throws instead of guessing a part path for an unpersisted export', function (): void {
    [$report] = seedReportWithRows(1);

    $export = new DataLensExport([
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 1,
    ]);

    expect(fn (): string => ExportRangeJob::partPath($export, 0))
        ->toThrow(RuntimeException::class, 'DataLensExport must be persisted before its part paths can be resolved.');
});

it('resolves the part path for a persisted export when the app uses CarbonImmutable', function (): void {
    [$report] = seedReportWithRows(1);

    Date::use(CarbonImmutable::class);

    try {
        $export = DataLensExport::create([
            'user_type' => auth()->user()->getMorphClass(),
            'user_id' => auth()->id(),
            'custom_report_id' => $report->getKey(),
            'format' => 'csv',
            'status' => ExportStatus::Exporting,
            'total_rows' => 1,
        ]);

        expect($export->created_at)->toBeInstanceOf(CarbonImmutable::class);

        $path = ExportRangeJob::partPath($export, 0);

        expect($path)->toBe("data-lens/temp-exports/{$export->created_at->format('Y-m-d')}/export-{$export->getKey()}/part-0.csv");
    } finally {
        Date::useDefault();
    }
});

it('still throws for an unpersisted export when the app uses CarbonImmutable', function (): void {
    [$report] = seedReportWithRows(1);

    Date::use(CarbonImmutable::class);

    try {
        $export = new DataLensExport([
            'custom_report_id' => $report->getKey(),
            'format' => 'csv',
            'status' => ExportStatus::Exporting,
            'total_rows' => 1,
        ]);

        expect(fn (): string => ExportRangeJob::partPath($export, 0))
            ->toThrow(RuntimeException::class, 'DataLensExport must be persisted before its part paths can be resolved.');
    } finally {
        Date::useDefault();
    }
});

it('writes the part file without a heading row', function (): void {
    [$report, $ids] = seedReportWithRows(3);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 3,
    ]);

    (new ExportRangeJob($export, $ids[0], $ids[2], 0))->handle(app(StreamingExportWriter::class));

    $disk = Storage::disk(Utils::getStorageDisk());
    $lines = explode("\n", trim($disk->get(ExportRangeJob::partPath($export, 0))));
    expect($lines)->toHaveCount(3)
        ->and($lines[0])->not->toContain('Status');
});

it('removes its temp file even when the writer throws', function (): void {
    [$report, $ids] = seedReportWithRows(2);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 2,
    ]);

    $job = new ExportRangeJob($export, $ids[0], $ids[1], 0);

    // Track this job's own temp file: parallel test workers share sys_get_temp_dir().
    $failingWriter = new class extends StreamingExportWriter
    {
        public ?string $tempPath = null;

        public function write(
            CustomReportExport $export,
            string $tempPath,
            int | string | null $fromId = null,
            int | string | null $toId = null,
            bool $includeHeaders = true,
        ): int {
            $this->tempPath = $tempPath;
            touch($tempPath);

            throw new RuntimeException('boom');
        }
    };

    expect(fn () => $job->handle($failingWriter))->toThrow(RuntimeException::class);

    expect($failingWriter->tempPath)->not->toBeNull()
        ->and(file_exists($failingWriter->tempPath))->toBeFalse();
});

it('copies tenant_key onto tenantId for host tenant middleware', function (): void {
    [$report] = seedReportWithRows(1);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 1,
        'tenant_key' => '42',
    ]);

    expect((new ExportRangeJob($export, 1, 1, 0))->tenantId)->toBe('42');
});

it('fails closed when tenant awareness is on and tenant_key is missing', function (): void {
    config()->set('data-lens.tenant_aware', true);
    [$report, $ids] = seedReportWithRows(2);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 2,
    ]);

    expect(fn () => (new ExportRangeJob($export, $ids[0], $ids[1], 0))->handle(app(StreamingExportWriter::class)))
        ->toThrow(RuntimeException::class, 'DataLensExport is missing a tenant_key while tenant awareness is enabled.');
});

it('skips rewriting a part after the export is completed', function (): void {
    [$report, $ids] = seedReportWithRows(3);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 3,
    ]);

    $job = new ExportRangeJob($export, $ids[0], $ids[2], 0);
    $job->handle(app(StreamingExportWriter::class));
    $export->update(['status' => ExportStatus::Completed]);
    $processedRows = $export->fresh()->processed_rows;
    $disk = Storage::disk(Utils::getStorageDisk());
    $contents = $disk->get(ExportRangeJob::partPath($export, 0));
    Order::query()->whereKey($ids[2])->delete();
    Order::query()->whereKey($ids[0])->update(['status' => 'changed after completion']);

    $job->handle(app(StreamingExportWriter::class));

    expect($export->fresh()->processed_rows)->toBe($processedRows)
        ->and($disk->get(ExportRangeJob::partPath($export, 0)))->toBe($contents);
});

it('fails without writing a part when the report changed after the export was split', function (array $changes): void {
    [$report, $ids] = seedReportWithRows(2);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 2,
        'report_fingerprint' => DataLensExport::fingerprintOf($report->fresh()),
    ]);
    $report->update($changes);

    $job = (new ExportRangeJob($export, $ids[0], $ids[1], 0))->withFakeQueueInteractions();
    $job->handle(app(StreamingExportWriter::class));

    $job->assertFailedWith(RuntimeException::class, 'The report was edited while it was exporting. Export it again.');
    expect(Storage::disk(Utils::getStorageDisk())->exists(ExportRangeJob::partPath($export, 0)))->toBeFalse()
        ->and($export->fresh()->processed_rows)->toBe(0);
})->with([
    'columns' => [['columns' => [
        ['field' => 'status', 'label' => 'Status', 'type' => ColumnType::TEXT->value],
        ['field' => 'id', 'label' => 'Id', 'type' => ColumnType::TEXT->value],
    ]]],
    'filter logic' => [['settings' => ['filters' => ['global_logic_operator' => LogicOperator::AND->value]]]],
    'data model' => [['data_model' => Contact::class]],
]);

it('keeps writing a part when only the report api settings changed after the export was split', function (): void {
    [$report, $ids] = seedReportWithRows(2);
    $report->update(['settings' => null]);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 2,
        'report_fingerprint' => DataLensExport::fingerprintOf($report->fresh()),
    ]);
    $report->fresh()->updateApiSettings(new ApiSettingsData(enabled: true));

    $job = (new ExportRangeJob($export, $ids[0], $ids[1], 0))->withFakeQueueInteractions();
    $job->handle(app(StreamingExportWriter::class));

    $job->assertNotFailed();
    expect(Storage::disk(Utils::getStorageDisk())->exists(ExportRangeJob::partPath($export, 0)))->toBeTrue()
        ->and($export->fresh()->processed_rows)->toBe(2);
});

it('skips writing a part once the export has failed', function (): void {
    [$report, $ids] = seedReportWithRows(2);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Failed,
        'total_rows' => 2,
    ]);

    (new ExportRangeJob($export, $ids[0], $ids[1], 0))->handle(app(StreamingExportWriter::class));

    expect(Storage::disk(Utils::getStorageDisk())->exists(ExportRangeJob::partPath($export, 0)))->toBeFalse()
        ->and($export->fresh()->processed_rows)->toBe(0);
});

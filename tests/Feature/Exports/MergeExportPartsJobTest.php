<?php

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Jobs\ExportRangeJob;
use Padmission\DataLens\Jobs\MergeExportPartsJob;
use Padmission\DataLens\Jobs\NotifyExportCompleteJob;
use Padmission\DataLens\Jobs\NotifyExportFailedJob;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\DataLensExport;
use Padmission\DataLens\Services\StreamingExportWriter;
use Padmission\DataLens\Support\Utils;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Spatie\SimpleExcel\SimpleExcelReader;

class PrefixedPartPathExportRangeJob extends ExportRangeJob
{
    public static function partPath(DataLensExport $export, int $partIndex): string
    {
        return 'custom-range-job/' . parent::partPath($export, $partIndex);
    }
}

class ShortReadStreamWrapper
{
    public static string $data = '';

    private int $position = 0;

    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->position = 0;

        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr(self::$data, $this->position, 1);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$data);
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return [];
    }
}

class FailingReadStreamWrapper
{
    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_read(int $count): false
    {
        return false;
    }

    public function stream_eof(): bool
    {
        return false;
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return [];
    }
}

beforeEach(function (): void {
    Storage::fake('local');
});

afterEach(function (): void {
    DataLens::useExportRangeJobClass(ExportRangeJob::class);
});

it('merges csv parts in order with headings exactly once and cleans up', function (): void {
    [$report, $ids] = seedReportWithRows(6);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 6,
        'file_path' => 'exports/test-final.csv',
    ]);

    $writer = app(StreamingExportWriter::class);
    (new ExportRangeJob($export, $ids[0], $ids[2], 0))->handle($writer);
    (new ExportRangeJob($export, $ids[3], $ids[5], 1))->handle($writer);

    (new MergeExportPartsJob($export, 2))->handle();

    $disk = Storage::disk(Utils::getStorageDisk());
    $contents = $disk->get('exports/test-final.csv');
    $lines = explode("\n", trim($contents));

    expect($lines)->toHaveCount(7) // 1 heading + 6 rows
        ->and($lines[0])->toContain('Status')
        ->and(array_slice($lines, 1))->each->not->toContain('Status')
        ->and(substr_count($contents, "\xEF\xBB\xBF"))->toBe(1) // exactly one BOM in the whole file
        ->and(str_starts_with($contents, "\xEF\xBB\xBF"))->toBeTrue() // and it's at offset 0
        ->and($export->fresh()->status)->toBe(ExportStatus::Completed)
        ->and($disk->exists(ExportRangeJob::partPath($export, 0)))->toBeFalse()
        ->and($disk->exists(ExportRangeJob::partPath($export, 1)))->toBeFalse();
});

it('produces a valid xlsx below the cap', function (): void {
    [$report, $ids] = seedReportWithRows(3);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'xlsx',
        'status' => ExportStatus::Exporting,
        'total_rows' => 3,
        'file_path' => 'exports/test-final.xlsx',
    ]);

    (new ExportRangeJob($export, $ids[0], $ids[2], 0))
        ->handle(app(StreamingExportWriter::class));
    (new MergeExportPartsJob($export, 1))->handle();

    $disk = Storage::disk(Utils::getStorageDisk());
    $local = sys_get_temp_dir() . '/verify.xlsx';
    file_put_contents($local, $disk->get('exports/test-final.xlsx'));

    $rows = iterator_to_array(SimpleExcelReader::create($local)->getRows());
    expect($rows)->toHaveCount(3)
        ->and($export->fresh()->status)->toBe(ExportStatus::Completed);
    unlink($local);
});

it('completes with a headings-only file when partsCount is zero', function (): void {
    [$report] = seedReportWithRows(0);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 0,
        'file_path' => 'exports/test-empty.csv',
    ]);

    (new MergeExportPartsJob($export, 0))->handle();

    $disk = Storage::disk(Utils::getStorageDisk());
    $lines = explode("\n", trim($disk->get('exports/test-empty.csv')));

    expect($lines)->toHaveCount(1)
        ->and($lines[0])->toContain('Status')
        ->and($export->fresh()->status)->toBe(ExportStatus::Completed);
});

it('completes with a headings-only xlsx when partsCount is zero', function (): void {
    [$report] = seedReportWithRows(0);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'xlsx',
        'status' => ExportStatus::Exporting,
        'total_rows' => 0,
        'file_path' => 'exports/test-empty.xlsx',
    ]);

    (new MergeExportPartsJob($export, 0))->handle();

    $disk = Storage::disk(Utils::getStorageDisk());
    $local = sys_get_temp_dir() . '/verify-empty.xlsx';
    file_put_contents($local, $disk->get('exports/test-empty.xlsx'));

    $rows = iterator_to_array(SimpleExcelReader::create($local)->getRows());
    expect($rows)->toHaveCount(0)
        ->and($export->fresh()->status)->toBe(ExportStatus::Completed);
    unlink($local);
});

it('appends parts in ascending part index order regardless of dispatch order', function (): void {
    $report = CustomReport::factory()->createSimple([
        'data_model' => Order::class,
        'columns' => [
            ['field' => 'total', 'label' => 'Total', 'type' => ColumnType::NUMBER->value],
        ],
    ]);

    $ids = collect(range(1, 6))
        ->map(fn (int $total): int | string => Order::factory()->create(['total' => $total])->getKey())
        ->all();
    sort($ids);

    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 6,
        'file_path' => 'exports/test-order.csv',
    ]);

    $writer = app(StreamingExportWriter::class);
    (new ExportRangeJob($export, $ids[3], $ids[5], 1))->handle($writer);
    (new ExportRangeJob($export, $ids[0], $ids[2], 0))->handle($writer);

    (new MergeExportPartsJob($export, 2))->handle();

    $disk = Storage::disk(Utils::getStorageDisk());
    $lines = explode("\n", trim($disk->get('exports/test-order.csv')));
    $totals = array_map(fn (string $line): float => (float) str_getcsv($line)[0], array_slice($lines, 1));

    expect($totals)->toBe([1.0, 2.0, 3.0, 4.0, 5.0, 6.0]);
});

it('throws instead of silently producing a short file when a part is genuinely missing', function (): void {
    [$report, $ids] = seedReportWithRows(6);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 6,
        'file_path' => 'exports/test-missing.csv',
    ]);

    (new ExportRangeJob($export, $ids[0], $ids[2], 0))->handle(app(StreamingExportWriter::class));
    $export->update(['processed_parts' => [0 => 3, 1 => 3]]);

    expect(fn () => (new MergeExportPartsJob($export, 2))->handle())
        ->toThrow(RuntimeException::class, 'Missing export part');

    $disk = Storage::disk(Utils::getStorageDisk());
    expect($disk->exists('exports/test-missing.csv'))->toBeFalse()
        ->and($disk->exists(ExportRangeJob::partPath($export, 0)))->toBeTrue(); // survives for a retry once part 1 shows up
});

it('dispatches the completion notification when the export has a user', function (): void {
    Queue::fake();

    [$report, $ids] = seedReportWithRows(2);
    $user = auth()->user();
    $export = DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 2,
        'file_path' => 'exports/test-notify.csv',
        'user_id' => $user->getKey(),
        'user_type' => $user->getMorphClass(),
    ]);

    (new ExportRangeJob($export, $ids[0], $ids[1], 0))->handle(app(StreamingExportWriter::class));
    (new MergeExportPartsJob($export, 1))->handle();

    Queue::assertPushed(NotifyExportCompleteJob::class);
});

it('marks the export failed with a truncated error and notifies on failure', function (): void {
    Queue::fake();

    [$report] = seedReportWithRows(1);
    $user = auth()->user();
    $export = DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 1,
        'file_path' => 'exports/test-fail.csv',
        'user_id' => $user->getKey(),
        'user_type' => $user->getMorphClass(),
    ]);

    $job = new MergeExportPartsJob($export, 1);
    $longMessage = str_repeat('x', 600);
    $job->failed(new RuntimeException($longMessage));

    $fresh = $export->fresh();
    expect($fresh->status)->toBe(ExportStatus::Failed)
        ->and(mb_strlen($fresh->error))->toBe(500);

    Queue::assertPushed(NotifyExportFailedJob::class);
});

it('deletes temp parts when the merge job fails terminally', function (): void {
    [$report, $ids] = seedReportWithRows(2);
    $user = auth()->user();
    $export = DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 2,
        'file_path' => 'exports/test-fail-cleanup.csv',
        'user_id' => $user->getKey(),
        'user_type' => $user->getMorphClass(),
    ]);

    (new ExportRangeJob($export, $ids[0], $ids[1], 0))->handle(app(StreamingExportWriter::class));

    $disk = Storage::disk(Utils::getStorageDisk());
    $partPath = ExportRangeJob::partPath($export, 0);
    expect($disk->exists($partPath))->toBeTrue();

    (new MergeExportPartsJob($export, 1))->failed(new RuntimeException('merge boom'));

    expect($disk->exists($partPath))->toBeFalse();
});

it('rejects an unsupported format instead of using it as a path extension', function (): void {
    [$report] = seedReportWithRows(1);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => '../evil',
        'status' => ExportStatus::Exporting,
        'total_rows' => 1,
        'file_path' => 'exports/test-bad-format.csv',
    ]);

    expect(fn () => (new MergeExportPartsJob($export, 0))->handle())
        ->toThrow(RuntimeException::class, 'Unsupported export format');
});

it('resolves part paths through the configured export range job class instead of the base class', function (): void {
    DataLens::useExportRangeJobClass(PrefixedPartPathExportRangeJob::class);

    [$report, $ids] = seedReportWithRows(3);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 3,
        'file_path' => 'exports/test-custom-range-job.csv',
    ]);

    $rangeJobClass = DataLens::exportRangeJobClass();
    (new $rangeJobClass($export, $ids[0], $ids[2], 0))->handle(app(StreamingExportWriter::class));

    $disk = Storage::disk(Utils::getStorageDisk());
    expect($disk->exists('custom-range-job/' . ExportRangeJob::partPath($export, 0)))->toBeTrue() // written under the overridden path, not the base one
        ->and($disk->exists(ExportRangeJob::partPath($export, 0)))->toBeFalse();

    // Without resolving partPath() through the configured class, the merge
    // would look in the base ExportRangeJob location and fail with "Missing
    // export part" even though the part exists under the overridden path.
    (new MergeExportPartsJob($export, 1))->handle();

    expect($disk->exists($export->file_path))->toBeTrue()
        ->and($export->fresh()->status)->toBe(ExportStatus::Completed);
});

it('leaves a completed export download intact when merge is retried after parts were deleted', function (): void {
    [$report, $ids] = seedReportWithRows(2);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 2,
        'file_path' => 'exports/test-completed-retry.csv',
    ]);

    (new ExportRangeJob($export, $ids[0], $ids[1], 0))->handle(app(StreamingExportWriter::class));
    $job = new MergeExportPartsJob($export, 1);
    $job->handle();

    $disk = Storage::disk(Utils::getStorageDisk());
    $contents = $disk->get('exports/test-completed-retry.csv');

    expect($export->fresh()->status)->toBe(ExportStatus::Completed)
        ->and($disk->exists(ExportRangeJob::partPath($export, 0)))->toBeFalse();

    $job->handle();

    expect($export->fresh()->status)->toBe(ExportStatus::Completed)
        ->and($disk->get('exports/test-completed-retry.csv'))->toBe($contents);
});

it('does not flip a completed export to failed when merge failed() runs after success', function (): void {
    Queue::fake();

    [$report, $ids] = seedReportWithRows(2);
    $user = auth()->user();
    $export = DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 2,
        'file_path' => 'exports/test-completed-failed-callback.csv',
        'user_id' => $user->getKey(),
        'user_type' => $user->getMorphClass(),
    ]);

    (new ExportRangeJob($export, $ids[0], $ids[1], 0))->handle(app(StreamingExportWriter::class));
    $job = new MergeExportPartsJob($export, 1);
    $job->handle();

    $disk = Storage::disk(Utils::getStorageDisk());
    $contents = $disk->get('exports/test-completed-failed-callback.csv');

    $job->failed(new RuntimeException('late retry after success'));

    $fresh = $export->fresh();
    expect($fresh->status)->toBe(ExportStatus::Completed)
        ->and($fresh->error)->toBeNull()
        ->and($disk->get('exports/test-completed-failed-callback.csv'))->toBe($contents);

    Queue::assertNotPushed(NotifyExportFailedJob::class);
});

it('does not split the BOM across reads when the source stream returns fewer bytes than requested', function (): void {
    if (! in_array('shortread', stream_get_wrappers(), true)) {
        stream_wrapper_register('shortread', ShortReadStreamWrapper::class);
    }

    ShortReadStreamWrapper::$data = "\xEF\xBB\xBFhello,world\n";

    $in = fopen('shortread://part', 'r');
    $out = fopen('php://memory', 'w+');

    $job = new MergeExportPartsJob(DataLensExport::make(), 0);
    $copyPartStream = new ReflectionMethod($job, 'copyPartStream');
    $copyPartStream->invoke($job, $in, $out);

    fclose($in);
    rewind($out);
    $result = stream_get_contents($out);
    fclose($out);

    expect($result)->toBe("hello,world\n")
        ->and($result)->not->toContain("\xEF\xBB\xBF");
});

class ShortWriteStreamWrapper
{
    public static string $written = '';

    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        $byte = substr($data, 0, 1);
        self::$written .= $byte;

        return strlen($byte);
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return [];
    }
}

it('retries short fwrite until the full buffer is written', function (): void {
    if (! in_array('shortwrite', stream_get_wrappers(), true)) {
        stream_wrapper_register('shortwrite', ShortWriteStreamWrapper::class);
    }

    ShortWriteStreamWrapper::$written = '';
    $out = fopen('shortwrite://part', 'w');

    $job = new MergeExportPartsJob(DataLensExport::make(), 0);
    $writeOrFail = new ReflectionMethod($job, 'writeOrFail');
    $writeOrFail->invoke($job, $out, 'hello');
    fclose($out);

    expect(ShortWriteStreamWrapper::$written)->toBe('hello');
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
        'file_path' => 'exports/merge-tenant.csv',
        'tenant_key' => '9',
    ]);

    expect((new MergeExportPartsJob($export, 0))->tenantId)->toBe('9');
});

it('refuses to merge a tenant-aware export that has no tenant_key', function (): void {
    config()->set('data-lens.tenant_aware', true);
    [$report] = seedReportWithRows(1);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 1,
        'file_path' => 'exports/merge-no-tenant.csv',
    ]);

    expect(fn () => (new MergeExportPartsJob($export, 0))->handle())
        ->toThrow(RuntimeException::class, 'DataLensExport is missing a tenant_key while tenant awareness is enabled.');

    expect(Storage::disk(Utils::getStorageDisk())->exists('exports/merge-no-tenant.csv'))->toBeFalse();
});

it('removes the local part copy when reading a part for an xlsx merge fails', function (): void {
    if (! in_array('failread', stream_get_wrappers(), true)) {
        stream_wrapper_register('failread', FailingReadStreamWrapper::class);
    }

    [$report] = seedReportWithRows(1);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'xlsx',
        'status' => ExportStatus::Exporting,
        'total_rows' => 1,
        'file_path' => 'exports/test-read-failure.xlsx',
        'processed_parts' => [0 => 1],
    ]);

    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('readStream')->andReturnUsing(fn () => fopen('failread://part', 'r'));
    Storage::set(Utils::getStorageDisk(), $disk);
    $localPartsBefore = glob(sys_get_temp_dir() . '/export_part_read_*');

    expect(fn () => (new MergeExportPartsJob($export, 1))->handle())
        ->toThrow(RuntimeException::class, 'Failed to copy export part stream');

    expect(glob(sys_get_temp_dir() . '/export_part_read_*'))->toBe($localPartsBefore);
});

function mergeTestExport(CustomReport $report, string $format, array $attributes = []): DataLensExport
{
    return DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => $format,
        'status' => ExportStatus::Exporting,
        'total_rows' => 0,
        'file_path' => "exports/merge-test.{$format}",
        ...$attributes,
    ]);
}

function readMergedXlsxRows(string $path): array
{
    $local = tempnam(sys_get_temp_dir(), 'verify') . '.xlsx';
    file_put_contents($local, Storage::disk(Utils::getStorageDisk())->get($path));

    try {
        return iterator_to_array(SimpleExcelReader::create($local)->noHeaderRow()->preserveEmptyRows()->getRows());
    } finally {
        unlink($local);
    }
}

it('waits for every part with a backoff instead of failing when the merge starts early', function (): void {
    [$report, $ids] = seedReportWithRows(4);
    $export = mergeTestExport($report, 'csv');
    (new ExportRangeJob($export, $ids[0], $ids[1], 0))->handle(app(StreamingExportWriter::class));

    $job = (new MergeExportPartsJob($export, 2))->withFakeQueueInteractions();
    $job->handle();

    $job->assertReleased(delay: 10);
    $disk = Storage::disk(Utils::getStorageDisk());
    expect($export->fresh()->status)->toBe(ExportStatus::Exporting)
        ->and($disk->exists($export->file_path))->toBeFalse()
        ->and($disk->exists(ExportRangeJob::partPath($export, 0)))->toBeTrue();
});

it('stops without merging or notifying once the export has failed', function (): void {
    Queue::fake();
    [$report, $ids] = seedReportWithRows(2);
    $export = mergeTestExport($report, 'csv');
    (new ExportRangeJob($export, $ids[0], $ids[1], 0))->handle(app(StreamingExportWriter::class));
    $export->update(['status' => ExportStatus::Failed]);

    (new MergeExportPartsJob($export, 1))->handle();

    expect($export->fresh()->status)->toBe(ExportStatus::Failed)
        ->and(Storage::disk(Utils::getStorageDisk())->exists($export->file_path))->toBeFalse()
        ->and(Storage::disk(Utils::getStorageDisk())->exists(ExportRangeJob::partPath($export, 0)))->toBeFalse();
    Queue::assertNothingPushed();
});

it('keeps waiting for parts for the stale window instead of a fixed number of tries', function (): void {
    $this->freezeTime();
    config()->set('data-lens.exports.stale_after_minutes', 90);
    [$report] = seedReportWithRows(1);
    $job = new MergeExportPartsJob(mergeTestExport($report, 'csv'), 2);

    expect($job->retryUntil()->getTimestamp())->toBe(now()->addMinutes(90)->getTimestamp())
        ->and($job->tries ?? null)->toBeNull()
        ->and($job->maxExceptions)->toBe(3);
});

it('fails without merging when the report changed after the export was split', function (): void {
    [$report, $ids] = seedReportWithRows(2);
    $export = mergeTestExport($report, 'csv', ['report_fingerprint' => DataLensExport::fingerprintOf($report->fresh())]);
    (new ExportRangeJob($export, $ids[0], $ids[1], 0))->handle(app(StreamingExportWriter::class));
    $report->update(['columns' => [['field' => 'id', 'label' => 'Id', 'type' => ColumnType::TEXT->value]]]);

    $job = (new MergeExportPartsJob($export, 1))->withFakeQueueInteractions();
    $job->handle();

    $job->assertFailedWith(RuntimeException::class);
    expect(Storage::disk(Utils::getStorageDisk())->exists($export->file_path))->toBeFalse();
});

it('escapes a formula in a column label in the merged heading row', function (string $format): void {
    [$report, $ids] = seedReportWithRows(1);
    $label = '=HYPERLINK("http://x","y")';
    $report->update(['columns' => [['field' => 'status', 'label' => $label, 'type' => ColumnType::TEXT->value]]]);
    $export = mergeTestExport($report, $format);
    (new ExportRangeJob($export, $ids[0], $ids[0], 0))->handle(app(StreamingExportWriter::class));

    (new MergeExportPartsJob($export, 1))->handle();

    $heading = $format === 'csv'
        ? str_getcsv(explode("\n", substr(Storage::disk(Utils::getStorageDisk())->get($export->file_path), 3))[0], escape: '\\')[0]
        : readMergedXlsxRows($export->file_path)[0][0];
    expect($heading)->toBe("'" . $label);
})->with(['csv', 'xlsx']);

it('quotes the merged csv heading row the way the part rows are quoted', function (): void {
    [$report, $ids] = seedReportWithRows(1);
    $label = 'Path C:\"x\"';
    $report->update(['columns' => [['field' => 'status', 'label' => $label, 'type' => ColumnType::TEXT->value]]]);
    $export = mergeTestExport($report, 'csv');
    (new ExportRangeJob($export, $ids[0], $ids[0], 0))->handle(app(StreamingExportWriter::class));

    (new MergeExportPartsJob($export, 1))->handle();

    $headingLine = explode("\n", substr(Storage::disk(Utils::getStorageDisk())->get($export->file_path), 3))[0];
    expect(str_getcsv($headingLine, escape: ''))->toBe([$label]);
});

it('keeps a blank row when merging a one-column report to xlsx', function (): void {
    [$report, $ids] = seedReportWithRows(3);
    Order::query()->whereKey($ids[1])->update(['status' => '']);
    $export = mergeTestExport($report, 'xlsx');
    (new ExportRangeJob($export, $ids[0], $ids[2], 0))->handle(app(StreamingExportWriter::class));

    (new MergeExportPartsJob($export, 1))->handle();

    expect(readMergedXlsxRows($export->file_path))->toHaveCount(4);
});

it('cuts a cell to the 32,767 characters excel allows when merging parts to xlsx', function (): void {
    $post = Post::factory()->create(['content' => str_repeat('a', 32760) . str_repeat('é', 20), 'tenant_id' => null]);
    $report = CustomReport::factory()->createSimple([
        'data_model' => Post::class,
        'columns' => [
            ['field' => 'content', 'label' => 'Content', 'type' => ColumnType::TEXT->value],
        ],
    ]);
    $export = mergeTestExport($report, 'xlsx');
    (new ExportRangeJob($export, $post->getKey(), $post->getKey(), 0))->handle(app(StreamingExportWriter::class));

    (new MergeExportPartsJob($export, 1))->handle();

    expect($export->fresh()->status)->toBe(ExportStatus::Completed)
        ->and(readMergedXlsxRows($export->file_path)[1][0])->toBe(str_repeat('a', 32760) . str_repeat('é', 7));
});

it('does not complete an export that failed while it was merging', function (): void {
    Queue::fake();
    [$report, $ids] = seedReportWithRows(2);
    $export = mergeTestExport($report, 'csv');
    (new ExportRangeJob($export, $ids[0], $ids[1], 0))->handle(app(StreamingExportWriter::class));
    DataLensExport::updated(function (DataLensExport $updated): void {
        if ($updated->status === ExportStatus::Merging) {
            DataLensExport::query()->whereKey($updated->getKey())->update(['status' => ExportStatus::Failed]);
        }
    });

    (new MergeExportPartsJob($export, 1))->handle();

    expect($export->fresh()->status)->toBe(ExportStatus::Failed);
    Queue::assertNotPushed(NotifyExportCompleteJob::class);
});

it('sends no second failure notice when the export has already failed', function () {
    Queue::fake();
    [$report] = seedReportWithRows(1);
    $export = mergeTestExport($report, 'csv', ['status' => ExportStatus::Failed, 'error' => 'first failure']);

    (new MergeExportPartsJob($export, 0))->failed(new RuntimeException('late failure'));

    expect($export->fresh()->error)->toBe('first failure');
    Queue::assertNotPushed(NotifyExportFailedJob::class);
});

<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Exports\CustomReportExport;
use Padmission\DataLens\Jobs\NotifyExportCompleteJob;
use Padmission\DataLens\Jobs\NotifyExportFailedJob;
use Padmission\DataLens\Jobs\StreamingExportJob;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\DataLensExport;
use Padmission\DataLens\Services\StreamingExportWriter;
use Padmission\DataLens\Support\Utils;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Spatie\SimpleExcel\SimpleExcelReader;

class DescendingOrderIdCustomReportExport extends CustomReportExport
{
    public function query(): Builder
    {
        return parent::query()->orderBy('orders.id', 'desc');
    }
}

class FailsExportWhileWritingWriter extends StreamingExportWriter
{
    public function write(CustomReportExport $export, string $tempPath, int | string | null $fromId = null, int | string | null $toId = null, bool $includeHeaders = true): int
    {
        $rows = parent::write($export, $tempPath, $fromId, $toId, $includeHeaders);
        DataLensExport::query()->update(['status' => ExportStatus::Failed]);

        return $rows;
    }
}

beforeEach(function () {
    Storage::fake('local');
});

afterEach(function () {
    DataLens::useCustomReportExportClass(CustomReportExport::class);
});

it('writes the whole export and completes the record', function () {
    [$report] = seedReportWithRows(5);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 5,
        'file_path' => 'exports/sequential.csv',
    ]);

    (new StreamingExportJob($export))->handle(app(StreamingExportWriter::class));

    $disk = Storage::disk(Utils::getStorageDisk());
    expect(explode("\n", trim($disk->get('exports/sequential.csv'))))->toHaveCount(6)
        ->and($export->fresh()->status)->toBe(ExportStatus::Completed)
        ->and($export->fresh()->processed_rows)->toBe(5);
});

it('ignores an explicit order and writes rows in primary key order', function () {
    $report = CustomReport::factory()->createSimple([
        'data_model' => Order::class,
        'columns' => [
            ['field' => 'id', 'label' => 'Id', 'type' => ColumnType::NUMBER->value],
        ],
    ]);

    $ids = Order::factory()
        ->count(5)
        ->create()
        ->sortBy('id')
        ->values()
        ->pluck('id')
        ->all();

    DataLens::useCustomReportExportClass(DescendingOrderIdCustomReportExport::class);

    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 5,
        'file_path' => 'exports/sorted.csv',
    ]);

    (new StreamingExportJob($export))->handle(app(StreamingExportWriter::class));

    $disk = Storage::disk(Utils::getStorageDisk());
    $contents = ltrim($disk->get('exports/sorted.csv'), "\xEF\xBB\xBF");
    $lines = array_map('trim', explode("\n", trim($contents)));
    $expected = array_merge(['Id'], array_map(strval(...), $ids));

    expect($lines)->toBe($expected)
        ->and($export->fresh()->status)->toBe(ExportStatus::Completed)
        ->and($export->fresh()->processed_rows)->toBe(5);
});

it('produces a valid xlsx file at the correct temp extension', function () {
    [$report] = seedReportWithRows(3);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'xlsx',
        'status' => ExportStatus::Exporting,
        'total_rows' => 3,
        'file_path' => 'exports/sequential.xlsx',
    ]);

    (new StreamingExportJob($export))->handle(app(StreamingExportWriter::class));

    $disk = Storage::disk(Utils::getStorageDisk());
    $local = sys_get_temp_dir() . '/verify-sequential.xlsx';
    file_put_contents($local, $disk->get('exports/sequential.xlsx'));

    $rows = iterator_to_array(SimpleExcelReader::create($local)->getRows());
    expect($rows)->toHaveCount(3)
        ->and($export->fresh()->status)->toBe(ExportStatus::Completed);
    unlink($local);
});

it('dispatches the completion notification when the export has a user', function () {
    Queue::fake();

    [$report] = seedReportWithRows(2);
    $user = auth()->user();
    $export = DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 2,
        'file_path' => 'exports/notify.csv',
        'user_id' => $user->getKey(),
        'user_type' => $user->getMorphClass(),
    ]);

    (new StreamingExportJob($export))->handle(app(StreamingExportWriter::class));

    Queue::assertPushed(NotifyExportCompleteJob::class);
});

it('refuses an export without a requester before writing or notifying', function () {
    Queue::fake();

    [$report] = seedReportWithRows(1);
    $export = DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 1,
        'file_path' => 'exports/no-user.csv',
    ]);

    expect(fn () => (new StreamingExportJob($export))->handle(app(StreamingExportWriter::class)))
        ->toThrow(AuthorizationException::class, 'An export requester is required.');

    Storage::disk(Utils::getStorageDisk())->assertMissing('exports/no-user.csv');
    Queue::assertNotPushed(NotifyExportCompleteJob::class);
});

it('removes its temp file even when the writer throws', function () {
    [$report] = seedReportWithRows(2);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 2,
        'file_path' => 'exports/throws.csv',
    ]);

    $job = new StreamingExportJob($export);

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
        ->and(file_exists($failingWriter->tempPath))->toBeFalse()
        ->and($export->fresh()->status)->toBe(ExportStatus::Exporting);
});

it('leaves a completed export download intact when the streaming job is retried', function () {
    [$report] = seedReportWithRows(3);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 3,
        'file_path' => 'exports/completed-retry.csv',
    ]);

    $job = new StreamingExportJob($export);
    $job->handle(app(StreamingExportWriter::class));

    $disk = Storage::disk(Utils::getStorageDisk());
    $contents = $disk->get('exports/completed-retry.csv');
    $processedRows = $export->fresh()->processed_rows;

    $rewritingWriter = new class extends StreamingExportWriter
    {
        public function write(
            CustomReportExport $export,
            string $tempPath,
            int | string | null $fromId = null,
            int | string | null $toId = null,
            bool $includeHeaders = true,
        ): int {
            throw new RuntimeException('retry must not rewrite a completed export');
        }
    };

    $job->handle($rewritingWriter);

    expect($export->fresh()->status)->toBe(ExportStatus::Completed)
        ->and($export->fresh()->processed_rows)->toBe($processedRows)
        ->and($disk->get('exports/completed-retry.csv'))->toBe($contents);
});

it('does not flip a completed export to failed when streaming failed() runs after success', function () {
    Queue::fake();

    [$report] = seedReportWithRows(2);
    $user = auth()->user();
    $export = DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 2,
        'file_path' => 'exports/completed-failed-callback.csv',
        'user_id' => $user->getKey(),
        'user_type' => $user->getMorphClass(),
    ]);

    $job = new StreamingExportJob($export);
    $job->handle(app(StreamingExportWriter::class));
    $job->failed(new RuntimeException('late retry after success'));

    $fresh = $export->fresh();
    expect($fresh->status)->toBe(ExportStatus::Completed)
        ->and($fresh->error)->toBeNull();

    Queue::assertNotPushed(NotifyExportFailedJob::class);
});

it('copies tenant_key onto tenantId for host tenant middleware', function () {
    [$report] = seedReportWithRows(1);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 1,
        'file_path' => 'exports/tenant.csv',
        'tenant_key' => '7',
    ]);

    expect((new StreamingExportJob($export))->tenantId)->toBe('7');
});

it('fails closed when tenant awareness is on and tenant_key is missing', function () {
    config()->set('data-lens.tenant_aware', true);
    [$report] = seedReportWithRows(1);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 1,
        'file_path' => 'exports/no-tenant.csv',
    ]);

    expect(fn () => (new StreamingExportJob($export))->handle(app(StreamingExportWriter::class)))
        ->toThrow(RuntimeException::class, 'DataLensExport is missing a tenant_key while tenant awareness is enabled.');
});

it('marks the export failed with a truncated error and notifies on failure', function () {
    Queue::fake();

    [$report] = seedReportWithRows(1);
    $user = auth()->user();
    $export = DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 1,
        'file_path' => 'exports/fail.csv',
        'user_id' => $user->getKey(),
        'user_type' => $user->getMorphClass(),
    ]);

    $job = new StreamingExportJob($export);
    $longMessage = str_repeat('x', 600);
    $job->failed(new RuntimeException($longMessage));

    $fresh = $export->fresh();
    expect($fresh->status)->toBe(ExportStatus::Failed)
        ->and(mb_strlen($fresh->error))->toBe(500);

    Queue::assertPushed(NotifyExportFailedJob::class);
});

it('does not complete an export that failed while it was being written', function (): void {
    Queue::fake();
    [$report] = seedReportWithRows(2);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 2,
        'file_path' => 'exports/failed-while-writing.csv',
    ]);

    (new StreamingExportJob($export))->handle(new FailsExportWhileWritingWriter);

    expect($export->fresh()->status)->toBe(ExportStatus::Failed);
    Queue::assertNotPushed(NotifyExportCompleteJob::class);
});

it('skips writing once the export has failed', function () {
    Queue::fake();
    [$report] = seedReportWithRows(2);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Failed,
        'total_rows' => 2,
        'file_path' => 'exports/already-failed.csv',
    ]);

    (new StreamingExportJob($export))->handle(app(StreamingExportWriter::class));
    (new StreamingExportJob($export))->failed(new RuntimeException('late failure'));

    expect(Storage::disk(Utils::getStorageDisk())->exists('exports/already-failed.csv'))->toBeFalse();
    Queue::assertNotPushed(NotifyExportFailedJob::class);
});

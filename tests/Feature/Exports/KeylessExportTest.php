<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Exports\CustomReportExport;
use Padmission\DataLens\Jobs\DataLensExportResultsJob;
use Padmission\DataLens\Jobs\NotifyExportCompleteJob;
use Padmission\DataLens\Jobs\NotifyExportFailedJob;
use Padmission\DataLens\Jobs\StreamingExportJob;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\DataLensExport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\ResultsRelationManager;
use Padmission\DataLens\Services\ExportRangePartitioner;
use Padmission\DataLens\Services\StreamingExportWriter;
use Padmission\DataLens\Support\Utils;
use Spatie\SimpleExcel\SimpleExcelReader;
use Symfony\Component\HttpFoundation\StreamedResponse;

class NullKeyExportRow extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'keyless_export_rows';

    protected $primaryKey = null;
}

class MissingKeyColumnExportRow extends Model
{
    public $timestamps = false;

    protected $table = 'keyless_export_rows';
}

class RepeatingKeyExportRow extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'keyless_export_rows';

    protected $primaryKey = 'label';

    protected $keyType = 'string';
}

function keylessExportReport(string $model): CustomReport
{
    return CustomReport::factory()->createSimple([
        'creator_id' => auth()->id(),
        'data_model' => $model,
        'columns' => [['field' => 'label', 'label' => 'Label', 'type' => ColumnType::TEXT->value]],
    ]);
}

beforeEach(function (): void {
    Storage::fake('local');

    Schema::create('keyless_export_rows', function (Blueprint $table): void {
        $table->string('label');
    });

    DB::table('keyless_export_rows')->insert([
        ['label' => 'c'],
        ['label' => 'a'],
        ['label' => 'b'],
        ['label' => 'a'],
    ]);
});

afterEach(function (): void {
    Schema::dropIfExists('keyless_export_rows');
});

dataset('keyless models', [
    'no primary key' => [NullKeyExportRow::class],
    'no key column' => [MissingKeyColumnExportRow::class],
    'key column that repeats' => [RepeatingKeyExportRow::class],
]);

it('exports a keyless table through one sequential job', function (string $model): void {
    $report = keylessExportReport($model);
    Bus::fake();

    (new DataLensExportResultsJob($report, 'csv', auth()->user(), 'out.csv'))
        ->handle(app(ExportRangePartitioner::class));

    Bus::assertNothingBatched();
    Bus::assertDispatched(StreamingExportJob::class);

    $export = DataLensExport::query()->firstOrFail();
    expect($export->status)->toBe(ExportStatus::Exporting);

    Bus::dispatched(StreamingExportJob::class)->first()->handle(app(StreamingExportWriter::class));

    $contents = ltrim(Storage::disk(Utils::getStorageDisk())->get($export->fresh()->file_path), "\xEF\xBB\xBF");

    expect(array_map('trim', explode("\n", trim($contents))))->toBe(['Label', 'a', 'a', 'b', 'c'])
        ->and($export->fresh()->status)->toBe(ExportStatus::Completed)
        ->and($export->fresh()->processed_rows)->toBe(4);
})->with('keyless models');

it('leaves a keyless export alone when a duplicate delivery fails after its streaming job was queued', function (Throwable $exception): void {
    $report = keylessExportReport(NullKeyExportRow::class);
    Bus::fake();
    $payload = serialize(new DataLensExportResultsJob($report, 'csv', auth()->user(), 'out.csv'));
    unserialize($payload)->handle(app(ExportRangePartitioner::class));
    $this->travel(700)->seconds();

    unserialize($payload)->failed($exception);

    expect(DataLensExport::query()->firstOrFail()->status)->toBe(ExportStatus::Exporting);
    Bus::assertNotDispatched(NotifyExportFailedJob::class);
})->with([
    'duplicate delivery' => [new MaxAttemptsExceededException('has been attempted too many times.')],
    'timeout after dispatch' => [new TimeoutExceededException('has timed out.')],
]);

it('refuses to write an id range once the key is no longer usable', function (): void {
    $report = keylessExportReport(RepeatingKeyExportRow::class);
    $path = tempnam(sys_get_temp_dir(), 'keyless');

    try {
        expect(fn () => app(StreamingExportWriter::class)->write(new CustomReportExport($report, 'csv'), $path, 'a', 'b'))
            ->toThrow(RuntimeException::class);
    } finally {
        @unlink($path);
    }
});

it('exports a keyless table to xlsx through one sequential job', function (string $model): void {
    $report = keylessExportReport($model);
    Bus::fake();

    (new DataLensExportResultsJob($report, 'xlsx', auth()->user(), 'out.xlsx'))
        ->handle(app(ExportRangePartitioner::class));

    Bus::assertNothingBatched();
    Bus::dispatched(StreamingExportJob::class)->sole()->handle(app(StreamingExportWriter::class));

    $export = DataLensExport::query()->sole();
    $local = tempnam(sys_get_temp_dir(), 'keyless') . '.xlsx';
    file_put_contents($local, Storage::disk(Utils::getStorageDisk())->get($export->file_path));

    try {
        $rows = array_map(fn (array $row): string => (string) $row[0], iterator_to_array(SimpleExcelReader::create($local)->noHeaderRow()->getRows(), false));
    } finally {
        unlink($local);
    }

    expect($rows)->toBe(['Label', 'a', 'a', 'b', 'c'])
        ->and($export->status)->toBe(ExportStatus::Completed)
        ->and($export->processed_rows)->toBe(4);
})->with('keyless models');

it('refuses a queued keyless xlsx above the row cap before writing', function (): void {
    config()->set('data-lens.exports.xlsx_max_rows', 3);
    $report = keylessExportReport(NullKeyExportRow::class);
    Bus::fake();

    (new DataLensExportResultsJob($report, 'xlsx', auth()->user(), 'out.xlsx'))
        ->handle(app(ExportRangePartitioner::class));

    Bus::assertNotDispatched(StreamingExportJob::class);
    expect(DataLensExport::query()->sole()->status)->toBe(ExportStatus::Failed);
});

it('completes a queued keyless xlsx at exactly the row cap with every row', function (): void {
    config()->set('data-lens.exports.should_queue', true);
    config()->set('data-lens.exports.xlsx_max_rows', 4);
    $report = keylessExportReport(NullKeyExportRow::class);
    Bus::fake();

    Livewire::test(ResultsRelationManager::class, ['ownerRecord' => $report, 'pageClass' => ViewCustomReport::class])
        ->callTableAction('export', data: ['format' => 'xlsx'])
        ->assertHasNoTableActionErrors();

    Bus::dispatched(DataLensExportResultsJob::class)->sole()->handle(app(ExportRangePartitioner::class));
    Bus::dispatched(StreamingExportJob::class)->sole()->handle(app(StreamingExportWriter::class));

    $export = DataLensExport::query()->sole();
    $local = tempnam(sys_get_temp_dir(), 'keyless') . '.xlsx';
    file_put_contents($local, Storage::disk(Utils::getStorageDisk())->get($export->file_path));

    try {
        $rows = array_map(fn (array $row): string => (string) $row[0], iterator_to_array(SimpleExcelReader::create($local)->noHeaderRow()->getRows(), false));
    } finally {
        unlink($local);
    }

    expect($rows)->toBe(['Label', 'a', 'a', 'b', 'c'])
        ->and($export->status)->toBe(ExportStatus::Completed);
    Bus::assertNotDispatched(NotifyExportFailedJob::class);
});

it('fails a queued keyless xlsx whose table grew past the cap after the request, with no file', function (): void {
    config()->set('data-lens.exports.should_queue', true);
    config()->set('data-lens.exports.xlsx_max_rows', 4);
    $report = keylessExportReport(NullKeyExportRow::class);
    Bus::fake();

    Livewire::test(ResultsRelationManager::class, ['ownerRecord' => $report, 'pageClass' => ViewCustomReport::class])
        ->callTableAction('export', data: ['format' => 'xlsx'])
        ->assertHasNoTableActionErrors();

    DB::table('keyless_export_rows')->insert(['label' => 'd']);
    Bus::dispatched(DataLensExportResultsJob::class)->sole()->handle(app(ExportRangePartitioner::class));
    $export = DataLensExport::query()->sole();

    $job = Bus::dispatched(StreamingExportJob::class)->sole()->withFakeQueueInteractions();
    $job->handle(app(StreamingExportWriter::class));

    $job->assertFailedWith(RuntimeException::class);
    $job->failed(new RuntimeException('Row count exceeds the XLSX export limit'));
    expect($export->fresh()->status)->toBe(ExportStatus::Failed)
        ->and(Storage::disk(Utils::getStorageDisk())->exists($export->file_path))->toBeFalse();
    Bus::assertDispatchedTimes(NotifyExportFailedJob::class, 1);
    Bus::assertNotDispatched(NotifyExportCompleteJob::class);
});

it('writes a keyless report as edited, with matching headings and rows, when it was edited before the job ran', function (): void {
    Schema::table('keyless_export_rows', function (Blueprint $table): void {
        $table->string('code')->nullable();
    });
    $report = keylessExportReport(NullKeyExportRow::class);
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 4,
        'file_path' => 'exports/keyless-edited.csv',
        'report_fingerprint' => DataLensExport::fingerprintOf($report->fresh()),
    ]);
    $report->update(['columns' => [
        ['field' => 'label', 'label' => 'Tag', 'type' => ColumnType::TEXT->value],
        ['field' => 'code', 'label' => 'Code', 'type' => ColumnType::TEXT->value],
    ]]);

    (new StreamingExportJob($export))->handle(app(StreamingExportWriter::class));

    $lines = array_map(
        fn (string $line): array => str_getcsv($line, escape: '\\'),
        explode("\n", trim(ltrim(Storage::disk(Utils::getStorageDisk())->get('exports/keyless-edited.csv'), "\xEF\xBB\xBF"))),
    );
    expect($lines[0])->toBe(['Tag', 'Code'])
        ->and($lines)->toHaveCount(5)
        ->and(collect($lines)->map(fn (array $line): int => count($line))->unique()->all())->toBe([2])
        ->and($export->fresh()->status)->toBe(ExportStatus::Completed);
});

it('streams a keyless table in a direct download', function (string $model): void {
    $report = keylessExportReport($model);

    $manager = new class extends ResultsRelationManager
    {
        public function download(CustomReport $report): StreamedResponse
        {
            return $this->directExport($report, 'csv', 'keyless.csv');
        }
    };

    ob_start();
    ($manager->download($report)->getCallback())();
    $contents = ltrim((string) ob_get_clean(), "\xEF\xBB\xBF");

    expect(array_map('trim', explode("\n", trim($contents))))->toBe(['Label', 'a', 'a', 'b', 'c']);
})->with('keyless models');

it('leaves json columns out of the keyless sort', function (): void {
    Schema::table('keyless_export_rows', function (Blueprint $table): void {
        $table->json('payload')->nullable();
    });

    $report = keylessExportReport(NullKeyExportRow::class);
    $tempPath = sys_get_temp_dir() . '/' . uniqid('keyless_', true) . '.csv';
    $grammar = DB::getQueryGrammar();

    DB::enableQueryLog();

    try {
        $rows = app(StreamingExportWriter::class)->write(new CustomReportExport($report, 'csv'), $tempPath);
    } finally {
        @unlink($tempPath);
    }

    $select = collect(DB::getQueryLog())
        ->pluck('query')
        ->first(fn (string $sql): bool => str_contains($sql, 'from ' . $grammar->wrap('keyless_export_rows')) && str_contains($sql, 'order by'));

    expect($rows)->toBe(4)
        ->and($select)->toContain('order by ' . $grammar->wrap('keyless_export_rows.label') . ' asc')
        ->and($select)->not->toContain($grammar->wrap('keyless_export_rows.payload'));
});

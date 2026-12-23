<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Batch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Padmission\DataLens\Builder\InvalidReportDefinition;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Exports\CustomReportExport;
use Padmission\DataLens\Jobs\DataLensExportResultsJob;
use Padmission\DataLens\Jobs\ExportRangeJob;
use Padmission\DataLens\Jobs\MergeExportPartsJob;
use Padmission\DataLens\Jobs\NotifyExportFailedJob;
use Padmission\DataLens\Jobs\StreamingExportJob;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\DataLensExport;
use Padmission\DataLens\Services\ExportRangePartitioner;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\User;

class SortedResultsJobExport extends CustomReportExport
{
    public function query(): Builder
    {
        return parent::query()->orderBy('orders.id', 'desc');
    }
}

class StubExportRangeJob extends ExportRangeJob
{
    //
}

class StubMergeExportPartsJob extends MergeExportPartsJob
{
    //
}

class ThrowingExportRangePartitioner extends ExportRangePartitioner
{
    public function partition(Builder $query, int $chunkRows): array
    {
        throw new RuntimeException('partition boom');
    }
}

afterEach(function (): void {
    DataLens::useCustomReportExportClass(CustomReportExport::class);
    DataLens::useExportRangeJobClass(ExportRangeJob::class);
    DataLens::useMergeExportPartsJobClass(MergeExportPartsJob::class);
});

it('routes batched ranges through the configured export queue and connection', function (): void {
    config()->set('queue.batching.database', 'testing');
    config()->set('data-lens.exports.chunk_rows', 2);
    config()->set('data-lens.exports.queue', 'export-workers');
    config()->set('data-lens.exports.queue_connection', 'export-connection');
    [$report] = seedReportWithRows(3);
    $user = auth()->user();
    Queue::fake();

    (new DataLensExportResultsJob($report, 'csv', $user, 'out.csv'))
        ->handle(app(ExportRangePartitioner::class));

    Queue::assertPushedOn('export-workers', ExportRangeJob::class);
    Queue::assertPushed(ExportRangeJob::class, 2);
    $batch = Bus::findBatch(DataLensExport::query()->first()->batch_id);
    expect($batch->options['connection'] ?? null)->toBe('export-connection');
});

it('preserves a completed download when the report is exported again', function (bool $sorted): void {
    Storage::fake('local');
    config()->set('queue.default', 'sync');
    config()->set('queue.batching.database', 'testing');
    [$report, $ids] = seedReportWithRows(2);
    $user = auth()->user();

    if ($sorted) {
        DataLens::useCustomReportExportClass(SortedResultsJobExport::class);
    }

    $firstJob = new DataLensExportResultsJob($report, 'csv', $user, 'out.csv');
    $firstJob->handle(app(ExportRangePartitioner::class));
    $firstExport = $firstJob->export->fresh();
    $originalFile = Storage::disk('local')->get($firstExport->file_path);
    Order::query()->whereKey($ids[0])->update(['status' => 'changed-after-export']);

    $secondJob = new DataLensExportResultsJob($report, 'csv', $user, 'out.csv');
    $secondJob->handle(app(ExportRangePartitioner::class));
    $secondExport = $secondJob->export->fresh();

    expect($firstExport->status)->toBe(ExportStatus::Completed)
        ->and($secondExport->status)->toBe(ExportStatus::Completed)
        ->and(Storage::disk('local')->get($firstExport->file_path))->toBe($originalFile)
        ->and($secondExport->file_path)->not->toBe($firstExport->file_path)
        ->and(Storage::disk('local')->get($secondExport->file_path))->toContain('changed-after-export');
})->with(['batched' => false, 'sorted' => true]);

it('dispatches one range job per chunk in a batch', function (): void {
    config()->set('data-lens.exports.chunk_rows', 2);
    [$report] = seedReportWithRows(5);
    $user = auth()->user();
    Bus::fake();

    (new DataLensExportResultsJob($report, 'csv', $user, 'out.csv'))
        ->handle(app(ExportRangePartitioner::class));

    Bus::assertBatched(fn ($batch): bool => $batch->jobs->count() === 3
        && $batch->jobs->every(fn ($job): bool => $job instanceof ExportRangeJob));

    expect(DataLensExport::query()->first()->status)->toBe(ExportStatus::Exporting);
});

it('assigns ascending part indices matching the partitioner ranges', function (): void {
    config()->set('data-lens.exports.chunk_rows', 2);
    [$report, $ids] = seedReportWithRows(5);
    $user = auth()->user();
    Bus::fake();

    (new DataLensExportResultsJob($report, 'csv', $user, 'out.csv'))
        ->handle(app(ExportRangePartitioner::class));

    Bus::assertBatched(function ($batch) use ($ids): bool {
        $jobs = $batch->jobs->values();

        return $jobs->count() === 3
            && $jobs[0]->partIndex === 0 && $jobs[0]->fromId === $ids[0] && $jobs[0]->toId === $ids[1]
            && $jobs[1]->partIndex === 1 && $jobs[1]->fromId === $ids[2] && $jobs[1]->toId === $ids[3]
            && $jobs[2]->partIndex === 2 && $jobs[2]->fromId === $ids[4] && $jobs[2]->toId === $ids[4];
    });
});

it('persists the batch id and wires merge-on-success and fail-on-failure', function (): void {
    config()->set('data-lens.exports.chunk_rows', 2);
    [$report] = seedReportWithRows(3);
    $user = auth()->user();
    Bus::fake();

    (new DataLensExportResultsJob($report, 'csv', $user, 'out.csv'))
        ->handle(app(ExportRangePartitioner::class));

    $export = DataLensExport::query()->first();
    expect($export->batch_id)->not->toBeNull();

    $captured = null;
    Bus::assertBatched(function ($batch) use (&$captured): true {
        $captured = $batch;

        return true;
    });

    $captured->thenCallbacks()[0]();
    Bus::assertDispatched(MergeExportPartsJob::class, fn ($job): bool => $job->partsCount === 2);

    Storage::fake('local');
    $disk = Storage::disk('local');
    $disk->put(ExportRangeJob::partPath($export, 0), 'part 0');
    $disk->put(ExportRangeJob::partPath($export, 1), 'part 1');

    $batchStub = (new ReflectionClass(Batch::class))->newInstanceWithoutConstructor();
    $captured->catchCallbacks()[0]($batchStub, new RuntimeException('boom'));

    expect($export->fresh()->status)->toBe(ExportStatus::Failed)
        ->and($export->fresh()->error)->toBe('boom')
        ->and($disk->exists(ExportRangeJob::partPath($export, 0)))->toBeFalse()
        ->and($disk->exists(ExportRangeJob::partPath($export, 1)))->toBeFalse();
    Bus::assertDispatched(NotifyExportFailedJob::class);
});

it('dispatches the merge job with zero parts and skips the batch for an empty result set', function (): void {
    [$report] = seedReportWithRows(0);
    $user = auth()->user();
    Bus::fake();

    (new DataLensExportResultsJob($report, 'csv', $user, 'out.csv'))
        ->handle(app(ExportRangePartitioner::class));

    Bus::assertNothingBatched();
    Bus::assertDispatched(MergeExportPartsJob::class, fn ($job): bool => $job->partsCount === 0);
    expect(DataLensExport::query()->first()->status)->toBe(ExportStatus::Merging);
});

it('reuses a provided export record instead of creating a new one', function (): void {
    [$report] = seedReportWithRows(2);
    $user = auth()->user();
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Queued,
        'total_rows' => 0,
    ]);
    Bus::fake();

    (new DataLensExportResultsJob($report, 'csv', $user, 'out.csv', $export))
        ->handle(app(ExportRangePartitioner::class));

    expect(DataLensExport::query()->count())->toBe(1)
        ->and($export->fresh()->status)->toBe(ExportStatus::Exporting);
});

it('batches by id range even when the query has an explicit order', function (): void {
    [$report] = seedReportWithRows(3);
    DataLens::useCustomReportExportClass(SortedResultsJobExport::class);
    $user = auth()->user();
    Bus::fake();

    (new DataLensExportResultsJob($report, 'csv', $user, 'out.csv'))
        ->handle(app(ExportRangePartitioner::class));

    Bus::assertBatched(fn ($batch) => $batch->jobs->every(fn ($job): bool => $job instanceof ExportRangeJob));
    Bus::assertNotDispatched(StreamingExportJob::class);
    expect(DataLensExport::query()->first()->status)->toBe(ExportStatus::Exporting);
});

it('fails an oversize xlsx request defensively and notifies without silently downgrading', function (): void {
    config()->set('data-lens.exports.xlsx_max_rows', 2);
    [$report] = seedReportWithRows(3);
    $user = auth()->user();
    Bus::fake();

    (new DataLensExportResultsJob($report, 'xlsx', $user, 'out.xlsx'))
        ->handle(app(ExportRangePartitioner::class));

    $export = DataLensExport::query()->first();
    expect($export->status)->toBe(ExportStatus::Failed)
        ->and($export->error)->not->toBeNull();

    Bus::assertNothingBatched();
    Bus::assertNotDispatched(StreamingExportJob::class);
    Bus::assertDispatched(NotifyExportFailedJob::class);
});

it('allows an xlsx export that lands exactly on the row cap', function (): void {
    config()->set('data-lens.exports.xlsx_max_rows', 3);
    [$report] = seedReportWithRows(3);
    $user = auth()->user();
    Bus::fake();

    (new DataLensExportResultsJob($report, 'xlsx', $user, 'out.xlsx'))
        ->handle(app(ExportRangePartitioner::class));

    expect(DataLensExport::query()->first()->status)->toBe(ExportStatus::Exporting);
});

it('resolves range and merge jobs through the DataLens extension points', function (): void {
    config()->set('data-lens.exports.chunk_rows', 2);
    DataLens::useExportRangeJobClass(StubExportRangeJob::class);
    DataLens::useMergeExportPartsJobClass(StubMergeExportPartsJob::class);
    [$report] = seedReportWithRows(3);
    $user = auth()->user();
    Bus::fake();

    (new DataLensExportResultsJob($report, 'csv', $user, 'out.csv'))
        ->handle(app(ExportRangePartitioner::class));

    $captured = null;
    Bus::assertBatched(function ($batch) use (&$captured) {
        $captured = $batch;

        return $batch->jobs->every(fn ($job): bool => $job instanceof StubExportRangeJob);
    });

    $captured->thenCallbacks()[0]();
    Bus::assertDispatched(StubMergeExportPartsJob::class);
});

it('dispatches the stubbed merge job for an empty result set through the extension point', function (): void {
    DataLens::useMergeExportPartsJobClass(StubMergeExportPartsJob::class);
    [$report] = seedReportWithRows(0);
    $user = auth()->user();
    Bus::fake();

    (new DataLensExportResultsJob($report, 'csv', $user, 'out.csv'))
        ->handle(app(ExportRangePartitioner::class));

    Bus::assertDispatched(StubMergeExportPartsJob::class, fn ($job): bool => $job->partsCount === 0);
});

it('marks the export failed instead of leaving it stuck when handle() throws after the record exists', function (): void {
    [$report] = seedReportWithRows(3);
    $user = auth()->user();
    Bus::fake();

    $job = new DataLensExportResultsJob($report, 'csv', $user, 'out.csv');

    expect(fn () => $job->handle(new ThrowingExportRangePartitioner))
        ->toThrow(RuntimeException::class, 'partition boom');

    $job->failed(new RuntimeException('partition boom'));

    $export = DataLensExport::query()->first();
    expect($export)->not->toBeNull()
        ->and($export->status)->toBe(ExportStatus::Failed)
        ->and($export->error)->toBe('partition boom');
    Bus::assertDispatched(NotifyExportFailedJob::class);
});

it('refuses a report on a Data Lens model before partitioning and fails the export', function (): void {
    $user = auth()->user();
    $report = CustomReport::factory()->createSimple([
        'creator_id' => $user->getKey(),
        'data_model' => CustomReport::class,
        'columns' => [['field' => 'name', 'label' => 'Name', 'type' => ColumnType::TEXT->value, 'classification' => ColumnClassification::SIMPLE->value]],
    ]);
    Bus::fake();

    $job = new DataLensExportResultsJob($report, 'csv', $user, 'out.csv');

    expect(fn () => $job->handle(new ThrowingExportRangePartitioner))
        ->toThrow(InvalidReportDefinition::class);

    $job->failed(new InvalidReportDefinition('refused'));

    expect(DataLensExport::query()->first()?->status)->toBe(ExportStatus::Failed);
    Bus::assertNothingBatched();
    Bus::assertDispatched(NotifyExportFailedJob::class);
});

it('refuses a requester whose report access was revoked before the export starts', function (): void {
    $owner = auth()->user();
    $requester = User::factory()->create();
    [$report] = seedReportWithRows(3);
    $report->update(['creator_id' => $owner->id]);
    $report->users()->attach($requester);
    $export = DataLensExport::create([
        'user_type' => $requester->getMorphClass(),
        'user_id' => $requester->id,
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Queued,
        'total_rows' => 0,
    ]);
    $job = new DataLensExportResultsJob($report, 'csv', $requester, 'out.csv', $export);
    $report->users()->detach($requester);
    Bus::fake();

    expect(fn () => $job->handle(app(ExportRangePartitioner::class)))
        ->toThrow(AuthorizationException::class);

    $job->failed(new AuthorizationException('revoked'));

    expect(DataLensExport::query()->sole()->status)->toBe(ExportStatus::Failed);
    Bus::assertNothingBatched();
    Bus::assertNotDispatched(StreamingExportJob::class);
    Bus::assertDispatchedTimes(NotifyExportFailedJob::class, 1);
});

it('resolves the export from stable identifiers when failed() runs against a rehydrated job', function (): void {
    [$report] = seedReportWithRows(3);
    $user = auth()->user();
    Bus::fake();

    $job = new DataLensExportResultsJob($report, 'csv', $user, 'out.csv');

    $originalPayload = serialize($job);

    expect(fn () => $job->handle(new ThrowingExportRangePartitioner))
        ->toThrow(RuntimeException::class, 'partition boom');

    /** @var DataLensExportResultsJob $rehydrated */
    $rehydrated = unserialize($originalPayload);
    expect($rehydrated->export)->toBeNull();

    $rehydrated->failed(new RuntimeException('partition boom'));

    $export = DataLensExport::query()->first();
    expect($export)->not->toBeNull()
        ->and($export->status)->toBe(ExportStatus::Failed)
        ->and($export->error)->toBe('partition boom');
    Bus::assertDispatched(NotifyExportFailedJob::class);
});

it('reuses the export created by an earlier attempt when a legacy dispatch is retried', function (): void {
    [$report] = seedReportWithRows(3);
    $user = auth()->user();
    Bus::fake();

    $job = new DataLensExportResultsJob($report, 'csv', $user, 'out.csv');
    $originalPayload = serialize($job);

    expect(fn () => $job->handle(new ThrowingExportRangePartitioner))
        ->toThrow(RuntimeException::class, 'partition boom');

    /** @var DataLensExportResultsJob $retry */
    $retry = unserialize($originalPayload);
    $retry->withFakeQueueInteractions();
    $retry->job->attempts = 2;
    $retry->handle(app(ExportRangePartitioner::class));

    expect(DataLensExport::query()->count())->toBe(1)
        ->and(DataLensExport::query()->sole()->status)->toBe(ExportStatus::Exporting);
});

function queuedExportFor($report, string $format = 'csv', int $totalRows = 0): DataLensExport
{
    return DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => $format,
        'status' => ExportStatus::Queued,
        'total_rows' => $totalRows,
    ]);
}

it('splits and batches only once when the same job is delivered twice', function (): void {
    config()->set('data-lens.exports.chunk_rows', 2);
    [$report] = seedReportWithRows(3);
    $export = queuedExportFor($report);
    Bus::fake();
    $payload = serialize(new DataLensExportResultsJob($report, 'csv', auth()->user(), 'out.csv', $export));

    unserialize($payload)->handle(app(ExportRangePartitioner::class));
    $batchId = $export->fresh()->batch_id;
    $this->travel(5)->seconds();
    unserialize($payload)->handle(app(ExportRangePartitioner::class));

    Bus::assertBatchCount(1);
    expect($export->fresh()->batch_id)->toBe($batchId)
        ->and($export->fresh()->status)->toBe(ExportStatus::Exporting);
});

it('leaves a running export alone when the worker fails a duplicate delivery before it runs', function (): void {
    config()->set('data-lens.exports.chunk_rows', 2);
    [$report] = seedReportWithRows(3);
    $export = queuedExportFor($report);
    Bus::fake();
    $payload = serialize(new DataLensExportResultsJob($report, 'csv', auth()->user(), 'out.csv', $export));
    unserialize($payload)->handle(app(ExportRangePartitioner::class));

    unserialize($payload)->failed(new MaxAttemptsExceededException('has been attempted too many times.'));

    expect($export->fresh()->status)->toBe(ExportStatus::Exporting)
        ->and($export->fresh()->error)->toBeNull();
    Bus::assertNotDispatched(NotifyExportFailedJob::class);
});

it('sends no second failure notice when the export already failed', function (): void {
    [$report] = seedReportWithRows(3);
    $export = queuedExportFor($report);
    $export->update(['status' => ExportStatus::Failed, 'error' => 'first failure']);
    Bus::fake();

    (new DataLensExportResultsJob($report, 'csv', auth()->user(), 'out.csv', $export))
        ->failed(new MaxAttemptsExceededException('has been attempted too many times.'));

    expect($export->fresh()->error)->toBe('first failure');
    Bus::assertNotDispatched(NotifyExportFailedJob::class);
});

it('fails the export and tells the user when its own run times out before the jobs are dispatched', function (): void {
    [$report] = seedReportWithRows(3);
    $export = queuedExportFor($report);
    $export->update(['status' => ExportStatus::Exporting]);
    Bus::fake();

    (new DataLensExportResultsJob($report, 'csv', auth()->user(), 'out.csv', $export))
        ->failed(new TimeoutExceededException('has timed out.'));

    expect($export->fresh()->status)->toBe(ExportStatus::Failed);
    Bus::assertDispatchedTimes(NotifyExportFailedJob::class, 1);
});

it('fails an export whose claiming worker died before queueing its jobs only once that claim outlived the job timeout', function (int $claimAgeSeconds, ExportStatus $expected, int $notices): void {
    [$report] = seedReportWithRows(3);
    $export = queuedExportFor($report);
    $export->update(['status' => ExportStatus::Exporting]);
    $this->travel($claimAgeSeconds)->seconds();
    Bus::fake();

    (new DataLensExportResultsJob($report, 'csv', auth()->user(), 'out.csv', $export))
        ->failed(new MaxAttemptsExceededException('has been attempted too many times.'));

    expect($export->fresh()->status)->toBe($expected);
    Bus::assertDispatchedTimes(NotifyExportFailedJob::class, $notices);
})->with([
    'claimer past its timeout' => [700, ExportStatus::Failed, 1],
    'claimer still inside its timeout' => [300, ExportStatus::Exporting, 0],
]);

it('leaves a dispatched export alone however old its claim is when a duplicate delivery fails', function (): void {
    config()->set('data-lens.exports.chunk_rows', 2);
    [$report] = seedReportWithRows(3);
    $export = queuedExportFor($report);
    Bus::fake();
    $payload = serialize(new DataLensExportResultsJob($report, 'csv', auth()->user(), 'out.csv', $export));
    unserialize($payload)->handle(app(ExportRangePartitioner::class));
    $export->update(['batch_id' => null]);
    $this->travel(700)->seconds();

    unserialize($payload)->failed(new TimeoutExceededException('has timed out.'));

    expect($export->fresh()->status)->toBe(ExportStatus::Exporting);
    Bus::assertNotDispatched(NotifyExportFailedJob::class);
});

it('starts one export when a legacy dispatch is delivered twice', function (): void {
    config()->set('data-lens.exports.chunk_rows', 2);
    [$report] = seedReportWithRows(3);
    Bus::fake();
    $payload = serialize(new DataLensExportResultsJob($report, 'csv', auth()->user(), 'out.csv'));

    unserialize($payload)->handle(app(ExportRangePartitioner::class));
    unserialize($payload)->handle(app(ExportRangePartitioner::class));

    Bus::assertBatchCount(1);
    expect(DataLensExport::query()->count())->toBe(1);
});

it('hands the export back to the queue when splitting throws, so the retry exports it', function (): void {
    config()->set('data-lens.exports.chunk_rows', 2);
    [$report] = seedReportWithRows(3);
    $export = queuedExportFor($report);
    Bus::fake();
    $payload = serialize(new DataLensExportResultsJob($report, 'csv', auth()->user(), 'out.csv', $export));

    expect(fn () => unserialize($payload)->handle(new ThrowingExportRangePartitioner))
        ->toThrow(RuntimeException::class, 'partition boom');
    expect($export->fresh()->status)->toBe(ExportStatus::Queued);

    unserialize($payload)->handle(app(ExportRangePartitioner::class));

    Bus::assertBatchCount(1);
    expect($export->fresh()->status)->toBe(ExportStatus::Exporting);
});

it('fails the export and tells the user when dispatching the batch throws', function (): void {
    config()->set('data-lens.exports.chunk_rows', 2);
    config()->set('queue.batching.database', 'missing-connection');
    [$report] = seedReportWithRows(3);
    $export = queuedExportFor($report);
    Queue::fake();
    $payload = serialize(new DataLensExportResultsJob($report, 'csv', auth()->user(), 'out.csv', $export));

    unserialize($payload)->handle(app(ExportRangePartitioner::class));
    unserialize($payload)->handle(app(ExportRangePartitioner::class));

    expect($export->fresh()->status)->toBe(ExportStatus::Failed)
        ->and($export->fresh()->error)->toContain('missing-connection');
    Queue::assertPushed(NotifyExportFailedJob::class, 1);
});

it('counts the rows and records the report definition when it starts the export', function (): void {
    [$report] = seedReportWithRows(3);
    $export = queuedExportFor($report);
    Bus::fake();

    (new DataLensExportResultsJob($report, 'csv', auth()->user(), 'out.csv', $export))
        ->handle(app(ExportRangePartitioner::class));

    expect($export->fresh()->total_rows)->toBe(3)
        ->and($export->fresh()->report_fingerprint)->toBe(DataLensExport::fingerprintOf($report->fresh()));
});

it('dispatches both jobs when a request race yields two distinct export records instead of stalling one', function (): void {
    config()->set('cache.default', 'array');
    [$report] = seedReportWithRows(2);
    $user = auth()->user();
    Bus::fake();

    $exportA = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Queued,
        'total_rows' => 0,
    ]);
    $exportB = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Queued,
        'total_rows' => 0,
    ]);

    DataLensExportResultsJob::dispatch($report, 'csv', $user, 'out.csv', $exportA);
    DataLensExportResultsJob::dispatch($report, 'csv', $user, 'out.csv', $exportB);

    Bus::assertDispatchedTimes(DataLensExportResultsJob::class, 2);
});

it('does not flip a completed export to failed when the orchestrator failed() runs after success', function (): void {
    Storage::fake('local');
    config()->set('queue.default', 'sync');
    config()->set('queue.batching.database', 'testing');

    [$report] = seedReportWithRows(2);
    $user = auth()->user();
    $job = new DataLensExportResultsJob($report, 'csv', $user, 'out.csv');
    $job->handle(app(ExportRangePartitioner::class));

    expect($job->export->fresh()->status)->toBe(ExportStatus::Completed);

    $job->failed(new RuntimeException('late retry after success'));

    expect($job->export->fresh()->status)->toBe(ExportStatus::Completed)
        ->and($job->export->fresh()->error)->toBeNull();
});

it('does not let the post-dispatch write clobber a terminal status a fast batch already reached', function (): void {
    Storage::fake('local');
    config()->set('queue.default', 'sync');
    config()->set('queue.batching.database', 'testing');
    config()->set('data-lens.exports.chunk_rows', 25000);

    [$report] = seedReportWithRows(3);
    $user = auth()->user();

    // On the sync connection, Bus::batch(...)->dispatch() below runs every
    // range job and the merge job to completion in-process before it
    // returns, so by the time handle() reaches its own post-dispatch write,
    // the export has already reached its real terminal status.
    (new DataLensExportResultsJob($report, 'csv', $user, 'out.csv'))
        ->handle(app(ExportRangePartitioner::class));

    $export = DataLensExport::query()->first();
    expect($export)->not->toBeNull()
        ->and($export->fresh()->status)->toBe(ExportStatus::Completed)
        ->and($export->fresh()->batch_id)->not->toBeNull();
});

it('does not mark a completed export failed when the batch catch runs late', function (): void {
    config()->set('data-lens.exports.chunk_rows', 2);
    [$report] = seedReportWithRows(3);
    $user = auth()->user();
    Bus::fake();

    (new DataLensExportResultsJob($report, 'csv', $user, 'out.csv'))
        ->handle(app(ExportRangePartitioner::class));

    $export = DataLensExport::query()->first();
    $export->update(['status' => ExportStatus::Completed, 'error' => null]);

    $captured = null;
    Bus::assertBatched(function ($batch) use (&$captured): true {
        $captured = $batch;

        return true;
    });

    $batchStub = (new ReflectionClass(Batch::class))->newInstanceWithoutConstructor();
    $captured->catchCallbacks()[0]($batchStub, new RuntimeException('late boom'));

    expect($export->fresh()->status)->toBe(ExportStatus::Completed)
        ->and($export->fresh()->error)->toBeNull();
    Bus::assertNotDispatched(NotifyExportFailedJob::class);
});

it('sends no second failure notice when the batch catch runs on an export that already failed', function (): void {
    config()->set('data-lens.exports.chunk_rows', 2);
    [$report] = seedReportWithRows(3);
    Bus::fake();

    (new DataLensExportResultsJob($report, 'csv', auth()->user(), 'out.csv'))
        ->handle(app(ExportRangePartitioner::class));

    $export = DataLensExport::query()->sole();
    $export->update(['status' => ExportStatus::Failed, 'error' => 'stalled']);

    $captured = null;
    Bus::assertBatched(function ($batch) use (&$captured): true {
        $captured = $batch;

        return true;
    });

    $captured->catchCallbacks()[0]((new ReflectionClass(Batch::class))->newInstanceWithoutConstructor(), new RuntimeException('late boom'));

    expect($export->fresh()->error)->toBe('stalled');
    Bus::assertNotDispatched(NotifyExportFailedJob::class);
});

it('backfills tenant_key on a provided export when tenant awareness is on', function (): void {
    config()->set(['data-lens.tenant_aware' => true, 'data-lens.column_names.tenant_foreign_key' => 'creator_id']);
    Context::add('tenant_id', '7');
    [$report] = seedReportWithRows(2);
    $tenantKey = (string) $report->creator_id;
    $user = auth()->user();
    $export = DataLensExport::create([
        'user_type' => auth()->user()->getMorphClass(),
        'user_id' => auth()->id(),
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Queued,
        'total_rows' => 0,
        'tenant_key' => null,
    ]);
    Bus::fake();

    $job = new DataLensExportResultsJob($report, 'csv', $user, 'out.csv', $export);
    $job->handle(app(ExportRangePartitioner::class));

    expect($export->fresh()->tenant_key)->toBe($tenantKey)
        ->and($job->tenantId)->toBe($tenantKey);

    Context::forget('tenant_id');
});

it('gives every export job a timeout within the documented 3600 second queue visibility floor', function (): void {
    $timeouts = collect([DataLensExportResultsJob::class, ExportRangeJob::class, MergeExportPartsJob::class, StreamingExportJob::class])
        ->mapWithKeys(fn (string $job): array => [$job => (new ReflectionClass($job))->getProperty('timeout')->getDefaultValue()]);

    expect($timeouts->get(DataLensExportResultsJob::class))->toBeGreaterThan(60)
        ->and($timeouts->every(fn (?int $timeout): bool => $timeout !== null && $timeout <= 3600))->toBeTrue();
});

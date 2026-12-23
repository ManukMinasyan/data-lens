<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Exports\CustomReportExport;
use Padmission\DataLens\Jobs\DataLensExportResultsJob;
use Padmission\DataLens\Jobs\ExportRangeJob;
use Padmission\DataLens\Jobs\MergeExportPartsJob;
use Padmission\DataLens\Jobs\NotifyExportCompleteJob;
use Padmission\DataLens\Jobs\NotifyExportFailedJob;
use Padmission\DataLens\Livewire\ExportProgress;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\DataLensExport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\ResultsRelationManager;
use Padmission\DataLens\Services\ExportRangePartitioner;
use Padmission\DataLens\Services\StreamingExportWriter;
use Padmission\DataLens\Support\Utils;
use Padmission\DataLens\Tests\Fixtures\Models\Order;

class CountingSpyExport extends CustomReportExport
{
    public static int $queryCalls = 0;

    public function query(): Builder
    {
        static::$queryCalls++;

        return parent::query();
    }
}

function livewireResultsRelationManager(CustomReport $report): Testable
{
    return Livewire::test(ResultsRelationManager::class, [
        'ownerRecord' => $report,
        'pageClass' => ViewCustomReport::class,
    ]);
}

function livewireExportProgress(CustomReport $report): Testable
{
    return Livewire::test(ExportProgress::class, ['report' => $report]);
}

beforeEach(function (): void {
    Bus::fake();
    $this->actingAs(makeTestUser());
});

afterEach(function (): void {
    DataLens::useCustomReportExportClass(CustomReportExport::class);
});

it('refuses xlsx above the configured cap with a validation error', function (): void {
    config()->set('data-lens.exports.xlsx_max_rows', 2);
    [$report] = seedReportWithRows(3);

    livewireResultsRelationManager($report)
        ->callTableAction('export', data: ['format' => 'xlsx'])
        ->assertHasTableActionErrors(['format']);

    expect(DataLensExport::query()->count())->toBe(0);
    Bus::assertNothingDispatched();

    expect(trans('data-lens::data-lens.results.xlsx_too_large', ['max' => 2]))
        ->toContain('2')
        ->toContain('CSV');
});

it('fails a queued xlsx whose report grew past the cap after the request, with no file', function (): void {
    Storage::fake('local');
    config()->set('data-lens.exports.xlsx_max_rows', 4);
    config()->set('data-lens.exports.chunk_rows', 2);
    [$report] = seedReportWithRows(4);

    livewireResultsRelationManager($report)
        ->callTableAction('export', data: ['format' => 'xlsx'])
        ->assertHasNoTableActionErrors();

    Order::factory()->create();
    Bus::dispatched(DataLensExportResultsJob::class)->sole()->handle(app(ExportRangePartitioner::class));
    foreach (Bus::batched(fn (): bool => true)->sole()->jobs as $part) {
        $part->handle(app(StreamingExportWriter::class));
    }
    $export = DataLensExport::query()->sole();
    $parts = array_map(fn (int $index): string => ExportRangeJob::partPath($export, $index), range(0, 2));
    expect(collect($parts)->every(fn (string $part): bool => Storage::disk(Utils::getStorageDisk())->exists($part)))->toBeTrue();

    $merge = (new MergeExportPartsJob($export->fresh(), 3))->withFakeQueueInteractions();
    $merge->handle();

    $merge->assertFailedWith(RuntimeException::class);
    $merge->failed(new RuntimeException('Row count exceeds the XLSX export limit'));
    expect($export->fresh()->status)->toBe(ExportStatus::Failed)
        ->and(Storage::disk(Utils::getStorageDisk())->exists($export->file_path))->toBeFalse()
        ->and(collect($parts)->contains(fn (string $part): bool => Storage::disk(Utils::getStorageDisk())->exists($part)))->toBeFalse();
    Bus::assertDispatchedTimes(NotifyExportFailedJob::class, 1);
    Bus::assertNotDispatched(NotifyExportCompleteJob::class);
});

it('completes a queued csv past the xlsx cap with every row', function (): void {
    Storage::fake('local');
    config()->set('data-lens.exports.xlsx_max_rows', 2);
    config()->set('data-lens.exports.chunk_rows', 2);
    [$report, $ids] = seedReportWithRows(5);
    foreach ($ids as $id) {
        Order::query()->whereKey($id)->update(['status' => "row-{$id}"]);
    }

    livewireResultsRelationManager($report)
        ->callTableAction('export', data: ['format' => 'csv'])
        ->assertHasNoTableActionErrors();

    Bus::dispatched(DataLensExportResultsJob::class)->sole()->handle(app(ExportRangePartitioner::class));
    $parts = Bus::batched(fn (): bool => true)->sole()->jobs;
    foreach ($parts as $part) {
        $part->handle(app(StreamingExportWriter::class));
    }
    $export = DataLensExport::query()->sole();

    (new MergeExportPartsJob($export->fresh(), count($parts)))->handle();

    $lines = explode("\n", trim(ltrim(Storage::disk(Utils::getStorageDisk())->get($export->file_path), "\xEF\xBB\xBF")));
    $rows = array_map(fn (string $line): string => str_getcsv($line, escape: '\\')[0], array_slice($lines, 1));
    expect($export->fresh()->status)->toBe(ExportStatus::Completed)
        ->and($rows)->toBe(array_map(fn (int | string $id): string => "row-{$id}", $ids));
    Bus::assertNotDispatched(NotifyExportFailedJob::class);
});

it('fails a queued xlsx at merge when the parts hold more rows than their recorded counts, with no file', function (): void {
    Storage::fake('local');
    config()->set('data-lens.exports.xlsx_max_rows', 4);
    config()->set('data-lens.exports.chunk_rows', 2);
    [$report] = seedReportWithRows(4);

    livewireResultsRelationManager($report)
        ->callTableAction('export', data: ['format' => 'xlsx'])
        ->assertHasNoTableActionErrors();

    Order::factory()->create();
    Bus::dispatched(DataLensExportResultsJob::class)->sole()->handle(app(ExportRangePartitioner::class));
    foreach (Bus::batched(fn (): bool => true)->sole()->jobs as $part) {
        $part->handle(app(StreamingExportWriter::class));
    }
    $export = DataLensExport::query()->sole();
    $recorded = $export->processed_parts;
    $recorded[array_key_first($recorded)]--;
    $export->update(['processed_parts' => $recorded]);

    $merge = (new MergeExportPartsJob($export->fresh(), 3))->withFakeQueueInteractions();
    $merge->handle();

    $merge->assertFailedWith(RuntimeException::class);
    expect(Storage::disk(Utils::getStorageDisk())->exists($export->file_path))->toBeFalse();
    Bus::assertNotDispatched(NotifyExportCompleteJob::class);
});

it('allows an xlsx export that lands exactly on the configured cap', function (): void {
    config()->set('data-lens.exports.xlsx_max_rows', 3);
    [$report] = seedReportWithRows(3);

    livewireResultsRelationManager($report)
        ->callTableAction('export', data: ['format' => 'xlsx'])
        ->assertHasNoTableActionErrors();

    expect(DataLensExport::query()->count())->toBe(1);
});

it('blocks a duplicate export while one is active for the same report, user and format', function (): void {
    $user = auth()->user();
    [$report] = seedReportWithRows(3);
    DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'user_type' => $user->getMorphClass(),
        'user_id' => $user->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 3,
    ]);

    livewireResultsRelationManager($report)
        ->callTableAction('export', data: ['format' => 'csv'])
        ->assertHasTableActionErrors(['format']);

    expect(DataLensExport::query()->count())->toBe(1);
    Bus::assertNothingDispatched();

    expect(trans('data-lens::data-lens.results.export_already_running'))
        ->toContain('already in progress');
});

it('allows a new export once the earlier one for that report, user and format has finished', function (): void {
    $user = auth()->user();
    [$report] = seedReportWithRows(3);
    DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'user_type' => $user->getMorphClass(),
        'user_id' => $user->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Completed,
        'total_rows' => 3,
    ]);

    livewireResultsRelationManager($report)
        ->callTableAction('export', data: ['format' => 'csv'])
        ->assertHasNoTableActionErrors();

    expect(DataLensExport::query()->count())->toBe(2);
});

it('does not block a duplicate export for a different format on the same report', function (): void {
    $user = auth()->user();
    [$report] = seedReportWithRows(3);
    DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'user_type' => $user->getMorphClass(),
        'user_id' => $user->getKey(),
        'format' => 'xlsx',
        'status' => ExportStatus::Exporting,
        'total_rows' => 3,
    ]);

    livewireResultsRelationManager($report)
        ->callTableAction('export', data: ['format' => 'csv'])
        ->assertHasNoTableActionErrors();

    expect(DataLensExport::query()->count())->toBe(2);
});

it('creates a queued csv export record without counting the rows in the request', function (): void {
    DataLens::useCustomReportExportClass(CountingSpyExport::class);
    CountingSpyExport::$queryCalls = 0;
    [$report] = seedReportWithRows(3);

    livewireResultsRelationManager($report)
        ->callTableAction('export', data: ['format' => 'csv'])
        ->assertHasNoTableActionErrors();

    $export = DataLensExport::query()->sole();

    expect($export->status)->toBe(ExportStatus::Queued)
        ->and($export->total_rows)->toBe(0)
        ->and($export->format)->toBe('csv')
        ->and(CountingSpyExport::$queryCalls)->toBe(0);

    Bus::assertDispatched(
        DataLensExportResultsJob::class,
        fn (DataLensExportResultsJob $job): bool => $job->export?->is($export) === true,
    );
});

it('counts the report rows only once for both the gate and the record', function (): void {
    DataLens::useCustomReportExportClass(CountingSpyExport::class);
    CountingSpyExport::$queryCalls = 0;
    [$report] = seedReportWithRows(3);

    livewireResultsRelationManager($report)
        ->callTableAction('export', data: ['format' => 'xlsx'])
        ->assertHasNoTableActionErrors();

    expect(CountingSpyExport::$queryCalls)->toBe(1);
});

it('shows live progress and stops polling when an export finishes', function (): void {
    [$report] = seedReportWithRows(4);
    $user = auth()->user();
    $export = DataLensExport::create([
        'custom_report_id' => $report->id,
        'user_type' => $user->getMorphClass(),
        'user_id' => $user->id,
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 4,
        'processed_rows' => 1,
    ]);

    $component = livewireExportProgress($report)
        ->assertSee('25%')
        ->assertSeeHtml('wire:poll.5s');

    $export->update(['status' => ExportStatus::Completed, 'file_path' => 'exports/complete.csv', 'processed_rows' => 4]);

    $component->call('$refresh')
        ->assertSee('100%')
        ->assertSee('Download')
        ->assertDontSeeHtml('wire:poll.5s');
});

it('shows export failures without exposing another users exports or raw error text', function (): void {
    [$report] = seedReportWithRows(1);
    $user = auth()->user();
    DataLensExport::create([
        'custom_report_id' => $report->id,
        'user_type' => $user->getMorphClass(),
        'user_id' => $user->id,
        'format' => 'csv',
        'status' => ExportStatus::Failed,
        'error' => 'Synthetic storage failure',
    ]);
    $otherUser = makeTestUser();
    DataLensExport::create([
        'custom_report_id' => $report->id,
        'user_type' => $otherUser->getMorphClass(),
        'user_id' => $otherUser->id,
        'format' => 'csv',
        'status' => ExportStatus::Completed,
        'file_path' => 'exports/other-user.csv',
    ]);
    DataLensExport::create([
        'custom_report_id' => $report->id,
        'user_type' => Order::class,
        'user_id' => $user->id,
        'format' => 'xlsx',
        'status' => ExportStatus::Completed,
        'file_path' => 'exports/other-model.xlsx',
    ]);

    livewireExportProgress($report)
        ->assertSee(__('data-lens::data-lens.results.export_failed_message'))
        ->assertDontSee('Synthetic storage failure')
        ->assertDontSee('Download')
        ->assertDontSeeHtml('other-user.csv')
        ->assertDontSeeHtml('other-model.xlsx')
        ->assertDontSeeHtml('wire:poll.5s');
});

it('lists no exports once exports are turned off', function (): void {
    [$report] = seedReportWithRows(1);
    $user = auth()->user();
    DataLensExport::create([
        'custom_report_id' => $report->id,
        'user_type' => $user->getMorphClass(),
        'user_id' => $user->id,
        'format' => 'csv',
        'status' => ExportStatus::Completed,
        'file_path' => 'exports/mine.csv',
    ]);
    config()->set('data-lens.exports.enabled', false);

    livewireExportProgress($report)
        ->assertDontSee('CSV')
        ->assertDontSeeHtml('exports/mine.csv');
});

it('lists no exports when tenant awareness is on and the report has no tenant', function (): void {
    config()->set(['data-lens.tenant_aware' => true, 'data-lens.column_names.tenant_foreign_key' => 'panel_id']);
    $user = auth()->user();
    $report = CustomReport::factory()->createSimple(['creator_id' => $user->id, 'panel_id' => null]);
    DataLensExport::create([
        'custom_report_id' => $report->id,
        'user_type' => $user->getMorphClass(),
        'user_id' => $user->id,
        'format' => 'csv',
        'status' => ExportStatus::Completed,
        'file_path' => 'exports/untenanted.csv',
        'tenant_key' => null,
    ]);

    livewireExportProgress($report)
        ->assertDontSee('CSV')
        ->assertDontSeeHtml('exports/untenanted.csv');
});

it('stops listing exports and download links once the user can no longer view the report', function (): void {
    $owner = auth()->user();
    $requester = makeTestUser();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $report->users()->attach($requester);
    DataLensExport::create([
        'custom_report_id' => $report->id,
        'user_type' => $requester->getMorphClass(),
        'user_id' => $requester->id,
        'format' => 'csv',
        'status' => ExportStatus::Completed,
        'file_path' => 'exports/shared.csv',
        'total_rows' => 1,
        'processed_rows' => 1,
    ]);
    $this->actingAs($requester);

    $component = livewireExportProgress($report)->assertSee('Download');

    $report->users()->detach($requester);

    $component->call('$refresh')
        ->assertDontSee('Download')
        ->assertDontSeeHtml('exports/shared.csv');
});

it('stops listing an export in any status once the user can no longer view the report', function (ExportStatus $status): void {
    $owner = auth()->user();
    $requester = makeTestUser();
    $report = CustomReport::factory()->createSimple(['creator_id' => $owner->id]);
    $report->users()->attach($requester);
    DataLensExport::create([
        'custom_report_id' => $report->id,
        'user_type' => $requester->getMorphClass(),
        'user_id' => $requester->id,
        'format' => 'xlsx',
        'status' => $status,
        'total_rows' => 4,
        'processed_rows' => 1,
    ]);
    $this->actingAs($requester);

    $component = livewireExportProgress($report)->assertSee('XLSX');

    $report->users()->detach($requester);

    $component->call('$refresh')
        ->assertDontSee('XLSX')
        ->assertDontSee(__('data-lens::data-lens.results.export_failed_message'))
        ->assertDontSeeHtml('wire:poll.5s');
})->with([ExportStatus::Queued, ExportStatus::Exporting, ExportStatus::Merging, ExportStatus::Failed]);

it('does not list another tenants export of the same report', function (): void {
    config()->set(['data-lens.tenant_aware' => true, 'data-lens.column_names.tenant_foreign_key' => 'creator_id']);
    $user = auth()->user();
    $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
    $attributes = [
        'custom_report_id' => $report->id,
        'user_type' => $user->getMorphClass(),
        'user_id' => $user->id,
        'status' => ExportStatus::Exporting,
        'total_rows' => 4,
        'processed_rows' => 1,
    ];
    DataLensExport::create([...$attributes, 'format' => 'csv', 'tenant_key' => (string) $user->id]);
    DataLensExport::create([...$attributes, 'format' => 'xlsx', 'tenant_key' => 'another-tenant']);

    livewireExportProgress($report)
        ->assertSee('CSV')
        ->assertDontSee('XLSX');
});

it('shows no download link for a completed export without a file', function (): void {
    [$report] = seedReportWithRows(1);
    $user = auth()->user();
    $report->update(['creator_id' => $user->id]);
    DataLensExport::create([
        'custom_report_id' => $report->id,
        'user_type' => $user->getMorphClass(),
        'user_id' => $user->id,
        'format' => 'csv',
        'status' => ExportStatus::Completed,
        'total_rows' => 1,
        'processed_rows' => 1,
    ]);

    livewireExportProgress($report)
        ->assertSee('CSV')
        ->assertDontSee('Download');
});

it('does not create a second export while the create lock is held', function (): void {
    [$report] = seedReportWithRows(1);
    $user = auth()->user();
    $lock = Cache::lock(
        "data-lens-export-create:{$report->getKey()}:{$user->getMorphClass()}:{$user->getKey()}:csv",
        10,
    );

    expect($lock->get())->toBeTrue();

    try {
        livewireResultsRelationManager($report)
            ->callTableAction('export', data: ['format' => 'csv'])
            ->assertHasTableActionErrors(['format']);

        expect(DataLensExport::query()->count())->toBe(0);
        Bus::assertNothingDispatched();
    } finally {
        $lock->forceRelease();
    }
});

it('keeps an older active export visible ahead of recent completed downloads', function (): void {
    [$report] = seedReportWithRows(4);
    $user = auth()->user();
    $attributes = [
        'custom_report_id' => $report->id,
        'user_type' => $user->getMorphClass(),
        'user_id' => $user->id,
        'format' => 'xlsx',
        'status' => ExportStatus::Exporting,
        'total_rows' => 4,
        'processed_rows' => 1,
    ];
    DataLensExport::create($attributes);

    for ($index = 0; $index < 6; $index++) {
        DataLensExport::create(array_replace($attributes, ['format' => 'csv', 'status' => ExportStatus::Completed]));
    }

    livewireExportProgress($report)
        ->assertSee('XLSX')
        ->assertSee('25%')
        ->assertSeeHtml('wire:poll.5s');
});

it('lets a new export start when the active one stopped making progress', function (): void {
    $user = auth()->user();
    [$report] = seedReportWithRows(3);
    $stuck = DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'user_type' => $user->getMorphClass(),
        'user_id' => $user->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 3,
    ]);
    $stuck->forceFill(['updated_at' => now()->subMinutes(config('data-lens.exports.stale_after_minutes') + 1)])->saveQuietly();

    livewireResultsRelationManager($report)
        ->callTableAction('export', data: ['format' => 'csv'])
        ->assertHasNoTableActionErrors();

    expect($stuck->fresh()->status)->toBe(ExportStatus::Failed)
        ->and(DataLensExport::query()->count())->toBe(2);
    Bus::assertDispatched(DataLensExportResultsJob::class);
});

it('shows export progress in its own component instead of the results table', function (): void {
    [$report] = seedReportWithRows(1);

    livewireResultsRelationManager($report)
        ->assertSeeLivewire(ExportProgress::class);
});

it('refreshes the progress list when an export is started on the page', function (): void {
    [$report] = seedReportWithRows(2);
    $progress = livewireExportProgress($report)->assertDontSee('CSV');

    livewireResultsRelationManager($report)
        ->callTableAction('export', data: ['format' => 'csv'])
        ->assertDispatched('data-lens-export-started');

    $progress->dispatch('data-lens-export-started')
        ->assertSee('CSV')
        ->assertSeeHtml('wire:poll.5s');
});

it('locks the report property on ExportProgress against Livewire tampering', function (): void {
    [$report] = seedReportWithRows(1);
    [$otherReport] = seedReportWithRows(1);

    expect(fn () => livewireExportProgress($report)->set('report', $otherReport))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

it('fails closed in ExportProgress when tenant awareness is on and the report has no tenant or mismatches active tenant', function (): void {
    config()->set(['data-lens.tenant_aware' => true, 'data-lens.column_names.tenant_foreign_key' => 'creator_id']);
    $user = auth()->user();
    $report = CustomReport::factory()->createSimple(['creator_id' => $user->id]);
    DataLensExport::create([
        'custom_report_id' => $report->id,
        'user_type' => $user->getMorphClass(),
        'user_id' => $user->id,
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 4,
        'processed_rows' => 1,
        'tenant_key' => (string) $user->id,
    ]);

    Context::add('tenant_id', 'different-tenant');

    try {
        livewireExportProgress($report)
            ->assertDontSee('CSV')
            ->assertDontSeeHtml('wire:poll.5s');
    } finally {
        Context::forget('tenant_id');
    }

    $report->forceFill(['creator_id' => null])->saveQuietly();
    livewireExportProgress($report)
        ->assertDontSee('CSV')
        ->assertDontSeeHtml('wire:poll.5s');
});

it('marks the export failed if dispatching the export job throws', function (): void {
    [$report] = seedReportWithRows(2);

    $manager = new class extends ResultsRelationManager
    {
        public function triggerQueue(CustomReport $report): void
        {
            $this->queueExport($report, 'csv', 'broken.csv', 2);
        }

        protected function dispatchExportJob(CustomReport $report, string $format, string $fileName, DataLensExport $export): void
        {
            throw new RuntimeException('Queue broker unavailable');
        }
    };

    expect(fn () => $manager->triggerQueue($report))
        ->toThrow(RuntimeException::class, 'Queue broker unavailable');

    $export = DataLensExport::query()->sole();
    expect($export->status)->toBe(ExportStatus::Failed)
        ->and($export->error)->toContain('Queue broker unavailable');
});

it('refuses oversized direct xlsx exports', function (): void {
    config()->set('data-lens.exports.should_queue', false);
    config()->set('data-lens.exports.xlsx_max_rows', 1);
    [$report] = seedReportWithRows(2);

    livewireResultsRelationManager($report)
        ->callTableAction('export', data: ['format' => 'xlsx'])
        ->assertHasTableActionErrors(['format']);
});

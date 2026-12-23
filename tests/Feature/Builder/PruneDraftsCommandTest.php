<?php

declare(strict_types=1);

use Illuminate\Cache\Events\CacheFlushed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Padmission\DataLens\Builder\ReportWriter;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportRevision;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Tests\Fixtures\Models\Scoped\CustomReport as ScopedCustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\Scoped\CustomReportSummary as ScopedCustomReportSummary;
use Padmission\DataLens\Tests\Fixtures\Models\Tenant;
use Padmission\DataLens\Tests\Fixtures\Models\Trashable\CustomReport as TrashableCustomReport;

uses(RefreshDatabase::class);

afterEach(function (): void {
    DataLens::useCustomReportModel(CustomReport::class);
    DataLens::useCustomReportSummaryModel(CustomReportSummary::class);
    Context::forget('tenant_id');
});

function pruneAged(CustomReport $report, int $days, array $attributes = []): CustomReport
{
    $report->timestamps = false;
    $report->forceFill([...$attributes, 'updated_at' => now()->subDays($days)])->save();

    return $report->fresh();
}

function pruneDraft(int $days, array $attributes = []): CustomReport
{
    return pruneAged(CustomReport::factory()->draft()->createSimple(), $days, $attributes);
}

it('deletes drafts untouched for more than 14 days', function (): void {
    $old = pruneDraft(15);
    $recent = pruneDraft(13);
    $saved = pruneAged(CustomReport::factory()->createSimple(), 100);

    $this->artisan('data-lens:prune-drafts')
        ->expectsOutputToContain('Deleted 1 drafts not updated in 14 days.')
        ->assertSuccessful();

    expect(CustomReport::find($old->id))->toBeNull()
        ->and(CustomReport::find($recent->id))->not->toBeNull()
        ->and(CustomReport::find($saved->id))->not->toBeNull();
});

it('honours --days', function (): void {
    $fiveDaysOld = pruneDraft(5);
    $twoDaysOld = pruneDraft(2);

    $this->artisan('data-lens:prune-drafts', ['--days' => 3])
        ->expectsOutputToContain('Deleted 1 drafts not updated in 3 days.')
        ->assertSuccessful();

    expect(CustomReport::find($fiveDaysOld->id))->toBeNull()
        ->and(CustomReport::find($twoDaysOld->id))->not->toBeNull();
});

it('fails on a days value that is not a whole number above zero', function (string $days): void {
    $old = pruneDraft(100);

    $this->artisan('data-lens:prune-drafts', ['--days' => $days])->assertFailed();

    expect(CustomReport::find($old->id))->not->toBeNull();
})->with(['0', '-3', 'abc', '1.5', '']);

it('deletes an old working copy whose original was deleted', function (): void {
    $original = CustomReport::factory()->createSimple();
    $copy = pruneAged(CustomReport::factory()->workingCopyOf($original)->createSimple(), 20);
    $original->delete();

    expect($copy->fresh()->draft_of_id)->toBeNull();

    $this->artisan('data-lens:prune-drafts')->assertSuccessful();

    expect(CustomReport::find($copy->id))->toBeNull();
});

it('keeps the saved original when its old working copy is pruned', function (): void {
    $original = CustomReport::factory()->createSimple();
    $copy = pruneAged(CustomReport::factory()->workingCopyOf($original)->createSimple(), 20);

    $this->artisan('data-lens:prune-drafts')->assertSuccessful();

    expect(CustomReport::find($copy->id))->toBeNull()
        ->and(CustomReport::find($original->id))->not->toBeNull();
});

it('deletes the summaries and revisions of a pruned draft', function (): void {
    $draft = pruneDraft(20);
    $summary = $draft->summaries()->create(['name' => 'By title', 'configuration' => ['grouping' => ['columns' => []], 'aggregations' => []]]);
    pruneAged($draft, 20);
    $revision = CustomReportRevision::query()->create(['custom_report_id' => $draft->id, 'definition' => [], 'change_summary' => []]);

    $this->artisan('data-lens:prune-drafts')->assertSuccessful();

    expect(CustomReportSummary::find($summary->id))->toBeNull()
        ->and(CustomReportRevision::find($revision->id))->toBeNull();
});

it('clears caches after the deletion commits', function (): void {
    pruneDraft(20);
    $baseLevel = DB::transactionLevel();
    $levels = [];
    Event::listen(CacheFlushed::class, function () use (&$levels): void {
        $levels[] = DB::transactionLevel();
    });

    $this->artisan('data-lens:prune-drafts')->assertSuccessful();

    expect($levels)->not->toBeEmpty()
        ->and(end($levels))->toBe($baseLevel);
});

it('skips a draft that was touched after it was selected', function (): void {
    $draft = pruneDraft(20);
    CustomReport::query()->whereKey($draft->id)->update(['updated_at' => now()]);

    $deleted = app(ReportWriter::class)->discardAbandoned($draft, now()->subDays(14));

    expect($deleted)->toBeFalse()
        ->and(CustomReport::find($draft->id))->not->toBeNull();
});

it('prunes drafts in every workspace through a tenant scoped report model', function (): void {
    DataLens::useCustomReportModel(ScopedCustomReport::class);
    DataLens::useCustomReportSummaryModel(ScopedCustomReportSummary::class);
    $first = Tenant::create(['name' => 'Tenant 1']);
    $second = Tenant::create(['name' => 'Tenant 2']);
    config(['data-lens.tenant_aware' => true]);
    $inFirst = pruneDraft(20, ['tenant_id' => $first->id]);
    $inSecond = pruneDraft(20, ['tenant_id' => $second->id]);
    $recentInSecond = pruneDraft(1, ['tenant_id' => $second->id]);
    $summaryIds = collect([$inFirst, $inSecond])->map(function (CustomReport $draft): int {
        $summaryId = $draft->summaries()->create(['name' => 'By title', 'configuration' => ['grouping' => ['columns' => []], 'aggregations' => []]])->id;
        pruneAged($draft, 20);

        return $summaryId;
    });
    $deletedSummaries = [];
    ScopedCustomReportSummary::deleted(function (CustomReportSummary $summary) use (&$deletedSummaries): void {
        $deletedSummaries[] = $summary->id;
    });

    $this->artisan('data-lens:prune-drafts')
        ->expectsOutputToContain('Deleted 2 drafts')
        ->assertSuccessful();

    expect(CustomReport::find($inFirst->id))->toBeNull()
        ->and(CustomReport::find($inSecond->id))->toBeNull()
        ->and(CustomReport::find($recentInSecond->id))->not->toBeNull()
        ->and($deletedSummaries)->toEqualCanonicalizing($summaryIds->all())
        ->and(Context::get('tenant_id'))->toBeNull();
});

it('restores the tenant context it found', function (): void {
    DataLens::useCustomReportModel(ScopedCustomReport::class);
    $tenant = Tenant::create(['name' => 'Tenant 1']);
    config(['data-lens.tenant_aware' => true]);
    Context::add('tenant_id', 'outer');
    pruneDraft(20, ['tenant_id' => $tenant->id]);

    $this->artisan('data-lens:prune-drafts')->assertSuccessful();

    expect(Context::get('tenant_id'))->toBe('outer');
});

it('skips a draft that was published after it was selected', function (): void {
    $draft = pruneDraft(20);
    DB::table(config('data-lens.table_names.custom_reports'))->where('id', $draft->id)->update(['is_draft' => false]);

    $deleted = app(ReportWriter::class)->discardAbandoned($draft, now()->subDays(14));

    expect($deleted)->toBeFalse()
        ->and(CustomReport::find($draft->id))->not->toBeNull()
        ->and(CustomReport::find($draft->id)->updated_at->lt(now()->subDays(14)))->toBeTrue();
});

it('skips a draft that was deleted after it was selected', function (): void {
    $draft = pruneDraft(20);
    CustomReport::query()->whereKey($draft->id)->delete();

    expect(app(ReportWriter::class)->discardAbandoned($draft, now()->subDays(14)))->toBeFalse();
});

it('keeps pruning after one draft fails and reports the failure', function (): void {
    $broken = pruneDraft(30);
    $healthy = pruneDraft(20);
    CustomReport::deleting(function (CustomReport $report) use ($broken): void {
        if ($report->id === $broken->id) {
            throw new RuntimeException('cannot delete');
        }
    });
    Exceptions::fake();

    $this->artisan('data-lens:prune-drafts')
        ->expectsOutputToContain('Failed to delete 1.')
        ->assertFailed();

    expect(CustomReport::find($broken->id))->not->toBeNull()
        ->and(CustomReport::find($healthy->id))->toBeNull();
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'cannot delete');
});

it('does not pick up or recount soft deleted drafts', function (): void {
    DataLens::useCustomReportModel(TrashableCustomReport::class);
    $trashed = pruneDraft(20);
    TrashableCustomReport::find($trashed->id)->delete();
    DB::table(config('data-lens.table_names.custom_reports'))->where('id', $trashed->id)->update(['updated_at' => now()->subDays(20)]);
    $live = pruneDraft(20);

    $this->artisan('data-lens:prune-drafts')
        ->expectsOutputToContain('Deleted 1 drafts')
        ->assertSuccessful();
    $this->artisan('data-lens:prune-drafts')
        ->expectsOutputToContain('Deleted 0 drafts')
        ->assertSuccessful();

    expect(TrashableCustomReport::withTrashed()->find($trashed->id)->trashed())->toBeTrue()
        ->and(TrashableCustomReport::find($live->id))->toBeNull();
});

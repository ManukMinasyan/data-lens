<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Padmission\DataLens\Builder\ReportDefinition;
use Padmission\DataLens\Builder\ReportWriter;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\CustomReportSummary;
use Padmission\DataLens\Observers\CacheInvalidationObserver;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Padmission\DataLens\Tests\Fixtures\Models\User;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app()->setBasePath(dirname(__DIR__, 3));
    Filament::setCurrentPanel(Filament::getPanel('test'));

    DataLensPlugin::get()->modelDirectories([dirname(__DIR__, 2) . '/Fixtures/Models']);

    $this->user = User::factory()->create();
});

function clearingColumn(string $field): array
{
    return ['field' => $field, 'label' => str($field)->headline()->toString(), 'type' => 'text', 'classification' => 'simple', 'relationship' => null];
}

function clearingDefinition(array $fields = ['title']): ReportDefinition
{
    return ReportDefinition::from([
        'data_model' => Post::class,
        'columns' => array_map(clearingColumn(...), $fields),
        'filter_groups' => [],
        'summaries' => [[
            'id' => null,
            'name' => 'By author',
            'configuration' => ['grouping' => ['columns' => [['field_name' => 'user.name']]], 'aggregations' => []],
        ]],
    ]);
}

function clearingCacheOf(CustomReport $report): void
{
    CustomReportSummary::query()
        ->where('custom_report_id', $report->getKey())
        ->update(['cached_data' => json_encode([['x' => 1]]), 'cached_at' => now()]);
}

function clearingCachedSummaryOf(CustomReport $report): CustomReportSummary
{
    return CustomReportSummary::query()->where('custom_report_id', $report->getKey())->firstOrFail();
}

it('saves a working copy after a record of the data model cleared the original\'s summary cache', function (): void {
    $writer = app(ReportWriter::class);
    $original = $writer->publish($writer->createDraft($this->user, 'Sales', clearingDefinition())->report, $this->user);
    $this->travel(5)->seconds();
    $copy = $writer->workingCopyFor($original, $this->user);
    $this->travel(5)->seconds();
    clearingCacheOf($original);
    CacheInvalidationObserver::registerForDataLensModels();
    $updatedAtBefore = $original->fresh()->updated_at;

    Post::factory()->create(['title' => 'New']);

    expect(clearingCachedSummaryOf($original)->cached_data)->toBeNull()
        ->and($original->fresh()->updated_at->equalTo($updatedAtBefore))->toBeTrue()
        ->and($writer->publish($copy, $this->user)->is($original))->toBeTrue();
});

it('undoes with the expected revision after a record of the data model cleared the summary cache', function (): void {
    $writer = app(ReportWriter::class);
    $draft = $writer->createDraft($this->user, 'Sales', clearingDefinition())->report;
    $applied = $writer->apply($draft, clearingDefinition(['title', 'content']), $this->user);
    $this->travel(5)->seconds();
    clearingCacheOf($draft);
    CacheInvalidationObserver::registerForDataLensModels();

    Post::factory()->create(['title' => 'New']);

    $undone = $writer->undo($draft->fresh(), $applied->revisionId, $this->user, $applied->revisionId);

    expect($undone->report->columns->toCollection())->toHaveCount(1);
});

it('keeps an abandoned draft past the prune cutoff when a record of the data model clears its summary cache', function (): void {
    $writer = app(ReportWriter::class);
    $draft = $writer->createDraft($this->user, 'Sales', clearingDefinition())->report;
    clearingCacheOf($draft);
    $draft->timestamps = false;
    $draft->forceFill(['updated_at' => now()->subDays(20)])->save();
    CacheInvalidationObserver::registerForDataLensModels();

    Post::factory()->create(['title' => 'New']);

    expect($writer->abandonedDrafts(now()->subDays(14))->whereKey($draft->getKey())->exists())->toBeTrue();
});

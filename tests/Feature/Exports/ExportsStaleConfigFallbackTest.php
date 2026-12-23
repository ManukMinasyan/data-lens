<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Jobs\DataLensExportResultsJob;
use Padmission\DataLens\Models\DataLensExport;
use Symfony\Component\Finder\Finder;

/*
|--------------------------------------------------------------------------
| Stale published config regression coverage
|--------------------------------------------------------------------------
|
| This package registers config via Spatie package-tools hasConfigFile(),
| which uses Laravel's mergeConfigFrom(). That merge is top-level only
| (array_merge), so a host that already published config/data-lens.php
| keeps its own whole `table_names` / `exports` arrays verbatim - any key
| the package added to those arrays *after* the host published simply
| never arrives. Every read of a key introduced this way must therefore
| supply an explicit, literal fallback so a stale published config still
| resolves the same value a fresh install would get from config defaults.
*/

function withoutExportsTableNameKey(): void
{
    $tableNames = config('data-lens.table_names');
    unset($tableNames['data_lens_exports']);
    config()->set('data-lens.table_names', $tableNames);
}

function withoutExportsConfigKeys(array $keys): void
{
    $exports = config('data-lens.exports');

    foreach ($keys as $key) {
        unset($exports[$key]);
    }

    config()->set('data-lens.exports', $exports);
}

it('resolves the exports model table name when a stale published config lacks the key', function (): void {
    withoutExportsTableNameKey();

    $export = new DataLensExport;

    $resolvedTable = (new ReflectionProperty(DataLensExport::class, 'table'))->getValue($export);

    expect($resolvedTable)->toBe('data_lens_exports')
        ->and($export->getTable())->toBe('data_lens_exports');
});

it('creates the exports table when a stale published config lacks the key', function (): void {
    withoutExportsTableNameKey();

    Schema::dropIfExists('data_lens_exports');

    try {
        $migration = include __DIR__ . '/../../../database/migrations/11_create_data_lens_exports_table.php';
        $migration->up();

        expect(Schema::hasTable('data_lens_exports'))->toBeTrue();
    } finally {
        if (! Schema::hasTable('data_lens_exports')) {
            config()->set('data-lens.table_names.data_lens_exports', 'data_lens_exports');
            (include __DIR__ . '/../../../database/migrations/11_create_data_lens_exports_table.php')->up();
        }
    }
});

it('prunes exports using the default retention window when a stale published config lacks prune_after_days', function (): void {
    withoutExportsConfigKeys(['prune_after_days']);

    [$report] = seedReportWithRows(1);

    $stale = DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Completed,
        'total_rows' => 1,
        'created_at' => now()->subDays(31),
    ]);

    $recent = DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Completed,
        'total_rows' => 1,
        'created_at' => now()->subDays(29),
    ]);

    $this->artisan('data-lens:prune-exports')->assertSuccessful();

    expect(DataLensExport::query()->find($stale->id))->toBeNull()
        ->and(DataLensExport::query()->find($recent->id))->not()->toBeNull();
});

it('does not force a queue connection when a stale published config lacks queue_connection', function (): void {
    withoutExportsConfigKeys(['queue_connection']);

    [$report] = seedReportWithRows(1);
    $user = makeTestUser();

    $job = new DataLensExportResultsJob($report, 'csv', $user, 'export.csv');

    expect($job->connection)->toBeNull();
});

it('resolves documented defaults for chunk_rows and xlsx_max_rows when a stale published config lacks them', function (): void {
    withoutExportsConfigKeys(['chunk_rows', 'xlsx_max_rows']);

    expect((int) config('data-lens.exports.chunk_rows', 25000))->toBe(25000)
        ->and(min((int) config('data-lens.exports.xlsx_max_rows', 250000), 1_048_575))->toBe(250000);
});

it('requires every table_names/exports config read to fall back safely for a stale published config', function (): void {
    // These table names shipped before this branch and are already present
    // in every published config - they don't need a literal default because
    // a stale config always has them.
    $grandfatheredTableNames = [
        'custom_reports',
        'custom_report_user',
        'custom_report_schedules',
        'custom_report_schedule_history',
        'custom_report_schedule_recipients',
        'custom_report_summaries',
    ];

    // Reading these without a default is safe on purpose: config() already
    // returns null when the key is absent, and every call site treats null
    // as "not configured" (filled()/in_array() checks), which is identical
    // to a fresh install where the backing env var is unset.
    $safeWithoutDefaultExportsKeys = [
        'queue',
        'queue_connection',
    ];

    $violations = [];

    $finder = (new Finder)
        ->files()
        ->name('*.php')
        ->in([
            __DIR__ . '/../../../src',
            __DIR__ . '/../../../database',
        ]);

    foreach ($finder as $file) {
        $contents = $file->getContents();

        if (! preg_match_all(
            '/config\(\s*([\'"])data-lens\.(table_names|exports)\.(\w+)\1(\s*,)?/',
            $contents,
            $matches,
            PREG_SET_ORDER
        )) {
            continue;
        }

        foreach ($matches as $match) {
            $namespace = $match[2];
            $key = $match[3];
            $hasDefault = ($match[4] ?? '') !== '';

            if ($hasDefault) {
                continue;
            }

            if ($namespace === 'table_names' && in_array($key, $grandfatheredTableNames, true)) {
                continue;
            }

            if ($namespace === 'exports' && in_array($key, $safeWithoutDefaultExportsKeys, true)) {
                continue;
            }

            $violations[] = "{$file->getRelativePathname()}: data-lens.{$namespace}.{$key}";
        }
    }

    expect($violations)->toBe([]);
});

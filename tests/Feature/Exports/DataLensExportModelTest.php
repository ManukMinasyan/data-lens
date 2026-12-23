<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\DataLensExport;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\SchemaStatus;

it('creates an export record with defaults and casts status', function () {
    $report = CustomReport::factory()->create();

    $export = DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Queued,
        'total_rows' => 100,
    ]);

    expect($export->status)->toBe(ExportStatus::Queued)
        ->and($export->processed_rows)->toBe(0)
        ->and($export->progressPercent())->toBe(0);
});

it('computes progress percent and reports active states', function () {
    $report = CustomReport::factory()->create();
    $export = DataLensExport::create([
        'custom_report_id' => $report->getKey(),
        'format' => 'csv',
        'status' => ExportStatus::Exporting,
        'total_rows' => 200,
        'processed_rows' => 50,
    ]);

    expect($export->progressPercent())->toBe(25)
        ->and(ExportStatus::Exporting->isActive())->toBeTrue()
        ->and(ExportStatus::Completed->isActive())->toBeFalse();
});

it('is idempotent when the exports table and columns already exist', function () {
    $table = config('data-lens.table_names.data_lens_exports', 'data_lens_exports');

    expect(Schema::hasColumn($table, 'processed_parts'))->toBeTrue()
        ->and(Schema::hasColumn($table, 'report_fingerprint'))->toBeTrue();

    $migration = require dirname(__DIR__, 3) . '/database/migrations/11_create_data_lens_exports_table.php';
    $migration->up();

    expect(Schema::hasColumn($table, 'processed_parts'))->toBeTrue()
        ->and(Schema::hasColumn($table, 'report_fingerprint'))->toBeTrue();
});

it('adds the columns a host is missing when it already created the exports table on an earlier release', function () {
    $table = config('data-lens.table_names.data_lens_exports', 'data_lens_exports');
    Schema::table($table, function (Blueprint $blueprint): void {
        $blueprint->dropColumn(['processed_parts', 'report_fingerprint']);
    });
    SchemaStatus::flush();
    expect(SchemaStatus::missing())->toBe(["{$table}.processed_parts", "{$table}.report_fingerprint"]);

    $migration = require dirname(__DIR__, 3) . '/database/migrations/11_create_data_lens_exports_table.php';
    $migration->up();
    SchemaStatus::flush();

    expect(Schema::hasColumn($table, 'processed_parts'))->toBeTrue()
        ->and(Schema::hasColumn($table, 'report_fingerprint'))->toBeTrue()
        ->and(SchemaStatus::missing())->toBe([]);
});

it('treats DataLensExport as a package model so reports cannot query it', function () {
    expect(ModelService::isDataLensModel(DataLensExport::class))->toBeTrue()
        ->and(ModelService::isModelAllowed(DataLensExport::class))->toBeFalse();
});

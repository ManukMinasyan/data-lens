<?php

use Illuminate\Support\Facades\Schema;
use Padmission\DataLens\Support\SchemaStatus;

use function Pest\Laravel\artisan;

afterEach(function (): void {
    SchemaStatus::flush();
});

test('schema is reported up to date when required columns exist', function () {
    SchemaStatus::flush();

    expect(SchemaStatus::isBehind())->toBeFalse()
        ->and(SchemaStatus::missing())->toBe([]);
});

test('data-lens:check succeeds when the schema is current', function () {
    SchemaStatus::flush();

    artisan('data-lens:check')->assertSuccessful();
});

test('a missing required column is detected and fails the check command', function () {
    $table = config('data-lens.table_names.custom_reports');

    Schema::table($table, function ($blueprint): void {
        $blueprint->dropColumn('panel_id');
    });

    SchemaStatus::flush();

    expect(SchemaStatus::missing())->toContain("{$table}.panel_id")
        ->and(SchemaStatus::isBehind())->toBeTrue();

    artisan('data-lens:check')->assertFailed();
});

test('a missing tenant share announcement column is detected and fails the check command', function () {
    $table = config('data-lens.table_names.custom_reports');

    Schema::table($table, function ($blueprint): void {
        $blueprint->dropColumn('tenant_share_announced_at');
    });

    SchemaStatus::flush();

    expect(SchemaStatus::missing())->toContain("{$table}.tenant_share_announced_at")
        ->and(SchemaStatus::isBehind())->toBeTrue();

    artisan('data-lens:check')->assertFailed();
});

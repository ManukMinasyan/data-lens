<?php

use Illuminate\Support\Facades\DB;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\StreamingExportWriter;
use Padmission\DataLens\Tests\Fixtures\Models\Order;
use Padmission\DataLens\Tests\Fixtures\Models\Post;
use Spatie\SimpleExcel\SimpleExcelReader;

it('writes only rows within the id range without headers', function () {
    [$report, $ids] = seedReportWithRows(10);

    $export = DataLens::newCustomReportExport($report, 'csv');
    $tempPath = sys_get_temp_dir() . '/' . uniqid('writer_test_') . '.csv';

    $rows = app(StreamingExportWriter::class)
        ->write($export, $tempPath, $ids[2], $ids[5], includeHeaders: false);

    expect($rows)->toBe(4)
        ->and(count(file($tempPath)))->toBe(4);

    unlink($tempPath);
});

it('does not run one query per row for relationship columns', function () {
    [$report] = seedReportWithRelationshipColumn(50);

    $export = DataLens::newCustomReportExport($report, 'csv');
    $tempPath = sys_get_temp_dir() . '/' . uniqid('writer_n1_') . '.csv';

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    app(StreamingExportWriter::class)->write($export, $tempPath);

    // one page of 50 rows: base page query + 1 eager-load query per relationship + count-ish overhead.
    // The pre-fix cursor() implementation runs 50+ queries here.
    expect($queries)->toBeLessThan(10);

    unlink($tempPath);
});

it('write ignores a caller-provided order by and pages by id', function () {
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

    $export = DataLens::newCustomReportExport($report, 'csv');
    $export->query()->orderBy('orders.id', 'desc');

    $tempPath = sys_get_temp_dir() . '/' . uniqid('writer_sorted_') . '.csv';

    $rows = app(StreamingExportWriter::class)->write($export, $tempPath, includeHeaders: false);

    $contents = ltrim(file_get_contents($tempPath), "\xEF\xBB\xBF");
    $written = array_map('trim', explode("\n", trim($contents)));
    $expected = array_map(strval(...), $ids);

    expect($rows)->toBe(5)
        ->and($written)->toBe($expected);

    unlink($tempPath);
});

it('cuts an xlsx cell to the 32,767 characters excel allows and keeps the full text in csv', function (string $format): void {
    $content = str_repeat('a', 32760) . str_repeat('é', 20);
    Post::factory()->create(['content' => $content, 'tenant_id' => null]);
    $report = CustomReport::factory()->createSimple([
        'data_model' => Post::class,
        'columns' => [
            ['field' => 'content', 'label' => 'Content', 'type' => ColumnType::TEXT->value],
        ],
    ]);
    $tempPath = sys_get_temp_dir() . '/' . uniqid('writer_long_cell_') . ".{$format}";

    app(StreamingExportWriter::class)->write(DataLens::newCustomReportExport($report, $format), $tempPath, includeHeaders: false);

    $cell = $format === 'xlsx'
        ? SimpleExcelReader::create($tempPath)->noHeaderRow()->getRows()->first()[0]
        : trim(ltrim(file_get_contents($tempPath), "\xEF\xBB\xBF"));
    unlink($tempPath);

    expect($cell)->toBe($format === 'xlsx' ? str_repeat('a', 32760) . str_repeat('é', 7) : $content);
})->with(['csv', 'xlsx']);

it('counts an emoji as the two characters excel counts and cuts before it, keeping the formula guard', function (): void {
    $content = '=' . str_repeat('a', 32764) . '😀😀';
    Post::factory()->create(['content' => $content, 'tenant_id' => null]);
    $report = CustomReport::factory()->createSimple([
        'data_model' => Post::class,
        'columns' => [
            ['field' => 'content', 'label' => 'Content', 'type' => ColumnType::TEXT->value],
        ],
    ]);
    $tempPath = sys_get_temp_dir() . '/' . uniqid('writer_emoji_cell_') . '.xlsx';

    app(StreamingExportWriter::class)->write(DataLens::newCustomReportExport($report, 'xlsx'), $tempPath, includeHeaders: false);

    $cell = SimpleExcelReader::create($tempPath)->noHeaderRow()->getRows()->first()[0];
    unlink($tempPath);

    expect($cell)->toBe("'=" . str_repeat('a', 32764));
});

<?php

use Illuminate\Support\Facades\Storage;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Jobs\DataLensExportResultsJob;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Models\DataLensExport;
use Padmission\DataLens\Services\ExportRangePartitioner;
use Padmission\DataLens\Support\Utils;
use Padmission\DataLens\Tests\Fixtures\Models\Order;

it('exports more than one hundred thousand rows across multiple ranges without loss', function () {
    Storage::fake('local');
    config(['queue.default' => 'sync', 'queue.batching.database' => 'testing', 'data-lens.exports.chunk_rows' => 25000]);
    $user = auth()->user();
    $report = CustomReport::factory()->createSimple([
        'creator_id' => $user->id,
        'data_model' => Order::class,
        'columns' => [['field' => 'id', 'label' => 'Id', 'type' => ColumnType::NUMBER->value]],
    ]);

    for ($remaining = 100001; $remaining > 0; $remaining -= 2500) {
        $rows = Order::factory()->count(min($remaining, 2500))->make(['user_id' => $user->id]);
        Order::query()->insert($rows->map(fn (Order $order): array => $order->getAttributes())->all());
    }

    (new DataLensExportResultsJob($report, 'csv', $user, 'large.csv'))
        ->handle(app(ExportRangePartitioner::class));

    $export = DataLensExport::query()->sole();
    $stream = Storage::disk(Utils::getStorageDisk())->readStream($export->file_path);
    fgetcsv($stream, escape: '');
    $count = 0;
    $previous = null;

    while (($row = fgetcsv($stream, escape: '')) !== false) {
        $id = (int) $row[0];

        if ($previous !== null) {
            expect($id)->toBe($previous + 1);
        }

        $previous = $id;
        $count++;
    }

    fclose($stream);

    expect($count)->toBe(100001)
        ->and($export->total_rows)->toBe(100001)
        ->and($export->processed_rows)->toBe(100001)
        ->and($export->status)->toBe(ExportStatus::Completed);
})->group('export-stress');

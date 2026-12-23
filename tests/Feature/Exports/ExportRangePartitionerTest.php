<?php

use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Services\ExportRangePartitioner;

it('partitions ids into inclusive ordered ranges', function () {
    CustomReport::factory()->count(7)->create();
    $ids = CustomReport::query()->orderBy('id')->pluck('id')->all();

    $ranges = app(ExportRangePartitioner::class)->partition(CustomReport::query(), 3);

    expect($ranges)->toHaveCount(3)
        ->and($ranges[0])->toBe(['from' => $ids[0], 'to' => $ids[2]])
        ->and($ranges[1])->toBe(['from' => $ids[3], 'to' => $ids[5]])
        ->and($ranges[2])->toBe(['from' => $ids[6], 'to' => $ids[6]]);
});

it('returns a single range when count fits one chunk', function () {
    CustomReport::factory()->count(2)->create();
    $ranges = app(ExportRangePartitioner::class)->partition(CustomReport::query(), 25000);
    expect($ranges)->toHaveCount(1);
});

it('returns no ranges for an empty result', function () {
    expect(app(ExportRangePartitioner::class)->partition(CustomReport::query(), 3))->toBe([]);
});

it('partitions exact multiples without an empty trailing range', function () {
    CustomReport::factory()->count(6)->create();
    expect(app(ExportRangePartitioner::class)->partition(CustomReport::query(), 3))->toHaveCount(2);
});

<?php

declare(strict_types=1);

use Illuminate\Contracts\Filesystem\Filesystem;
use Padmission\DataLens\Concerns\StoresExportFiles;

it('wraps a remote disk exception with the destination path', function () {
    $tempPath = sys_get_temp_dir() . '/' . uniqid('export_store_') . '.csv';
    file_put_contents($tempPath, 'x');

    $storage = Mockery::mock(Filesystem::class);
    $storage->shouldReceive('put')
        ->once()
        ->andThrow(new RuntimeException('InvalidAccessKeyId'));

    $job = new class
    {
        use StoresExportFiles;

        public function store(Filesystem $storage, string $tempPath, string $filePath): void
        {
            $this->storeToRemoteDisk($storage, $tempPath, $filePath);
        }
    };

    expect(fn () => $job->store($storage, $tempPath, 'exports/part-0.csv'))
        ->toThrow(RuntimeException::class, 'Failed to write file to remote disk: exports/part-0.csv: InvalidAccessKeyId');

    unlink($tempPath);
});

it('throws when a remote disk put returns false', function () {
    $tempPath = sys_get_temp_dir() . '/' . uniqid('export_store_') . '.csv';
    file_put_contents($tempPath, 'x');

    $storage = Mockery::mock(Filesystem::class);
    $storage->shouldReceive('put')->once()->andReturn(false);

    $job = new class
    {
        use StoresExportFiles;

        public function store(Filesystem $storage, string $tempPath, string $filePath): void
        {
            $this->storeToRemoteDisk($storage, $tempPath, $filePath);
        }
    };

    expect(fn () => $job->store($storage, $tempPath, 'exports/part-0.csv'))
        ->toThrow(RuntimeException::class, 'Failed to write file to remote disk: exports/part-0.csv');

    unlink($tempPath);
});

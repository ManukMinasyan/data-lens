<?php

declare(strict_types=1);

namespace Padmission\DataLens\Concerns;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;
use RuntimeException;
use Throwable;

trait StoresExportFiles
{
    protected function storeExportFile(string $tempPath, string $filePath, string $disk): void
    {
        $storage = Storage::disk($disk);

        if ($this->isLocalDisk($storage)) {
            $this->storeToLocalDisk($storage, $tempPath, $filePath);

            return;
        }

        $this->storeToRemoteDisk($storage, $tempPath, $filePath);
    }

    protected function isLocalDisk(Filesystem $storage): bool
    {
        return $storage->getAdapter() instanceof LocalFilesystemAdapter;
    }

    protected function storeToLocalDisk(Filesystem $storage, string $tempPath, string $filePath): void
    {
        $destinationPath = $storage->path($filePath);

        $directory = dirname($destinationPath);
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        if (! @rename($tempPath, $destinationPath) && ! copy($tempPath, $destinationPath)) {
            throw new RuntimeException('Failed to store export file');
        }
    }

    protected function storeToRemoteDisk(Filesystem $storage, string $tempPath, string $filePath): void
    {
        $stream = fopen($tempPath, 'r');
        if ($stream === false) {
            throw new RuntimeException('Failed to open temp file for reading');
        }

        try {
            $result = $storage->put($filePath, $stream);
            if ($result === false) {
                throw new RuntimeException("Failed to write file to remote disk: {$filePath}");
            }
        } catch (Throwable $exception) {
            if ($exception instanceof RuntimeException && str_starts_with($exception->getMessage(), 'Failed to write file to remote disk:')) {
                throw $exception;
            }

            throw new RuntimeException(
                "Failed to write file to remote disk: {$filePath}: {$exception->getMessage()}",
                0,
                $exception,
            );
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }
}

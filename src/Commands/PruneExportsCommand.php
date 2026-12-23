<?php

declare(strict_types=1);

namespace Padmission\DataLens\Commands;

use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Storage;
use Padmission\DataLens\Enums\ExportStatus;
use Padmission\DataLens\Models\DataLensExport;
use Padmission\DataLens\Support\ExportPaths;
use Padmission\DataLens\Support\Utils;

class PruneExportsCommand extends Command
{
    protected $signature = 'data-lens:prune-exports';

    protected $description = 'Fail stalled exports, then delete completed and failed exports and their files after the retention period';

    public function handle(): int
    {
        $stale = DataLensExport::failStale();

        $cutoff = now()->subDays((int) config('data-lens.exports.prune_after_days', 30));
        $storage = Storage::disk(Utils::getStorageDisk());
        $deleted = 0;

        DataLensExport::query()
            ->whereIn('status', [ExportStatus::Completed, ExportStatus::Failed])
            ->where('created_at', '<', $cutoff)
            ->chunkById(500, function (Collection $exports) use ($storage, &$deleted): void {
                $exports->each(fn (DataLensExport $export) => $this->deleteFiles($export, $storage));
                $deleted += $exports->toQuery()->delete();
            });

        $this->comment("Marked {$stale} stalled export(s) failed. Pruned {$deleted} export record(s) and their files.");

        return self::SUCCESS;
    }

    private function deleteFiles(DataLensExport $export, Filesystem $storage): void
    {
        if (filled($export->file_path)) {
            $storage->delete($export->file_path);
        }

        if ($export->created_at instanceof CarbonInterface) {
            $storage->deleteDirectory(ExportPaths::exportPartsDirectory($export->getKey(), $export->created_at->format('Y-m-d')));
        }
    }
}

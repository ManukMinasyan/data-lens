<?php

declare(strict_types=1);

namespace Padmission\DataLens\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use Padmission\DataLens\Models\CustomReportSchedule;
use Padmission\DataLens\Support\Utils;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportDownloadController extends Controller
{
    /**
     * Download a report file.
     *
     * @return StreamedResponse|Response
     */
    public function download(Request $request)
    {
        // Validate signed URL
        if (! $request->hasValidSignature()) {
            abort(401, __('data-lens::data-lens.api.download_link_expired'));
        }

        // Get schedule and filename
        $scheduleId = $request->route('schedule');
        $filename = $request->route('filename');

        // Validate parameters
        if (! $scheduleId || ! is_string($filename) || ! $this->isSafeFilename($filename)) {
            abort(404, __('data-lens::data-lens.api.download_invalid_request'));
        }

        // Retrieve the schedule and verify its report still exists / is accessible
        $schedule = CustomReportSchedule::find($scheduleId);
        if (! $schedule || $schedule->customReport === null) {
            abort(404, __('data-lens::data-lens.api.download_schedule_not_found'));
        }

        $disk = Utils::getStorageDisk();
        $filePath = $this->resolveStoredPath($schedule, $filename, $disk);

        if ($filePath === null) {
            abort(404, __('data-lens::data-lens.api.download_file_not_found'));
        }

        // Return file download (let Storage::download generate a safe Content-Disposition header)
        return Storage::disk($disk)->download(
            $filePath,
            $filename,
            [
                'Content-Type' => $this->getContentType($filename),
                'X-Content-Type-Options' => 'nosniff',
            ]
        );
    }

    /**
     * Resolve the on-disk path for a requested file, preferring the path recorded
     * in the schedule's history metadata so this stays correct regardless of the
     * storage layout, and falling back to the schedule's dedicated directory.
     */
    private function resolveStoredPath(CustomReportSchedule $schedule, string $filename, string $disk): ?string
    {
        $storage = Storage::disk($disk);

        $recordedPath = null;
        $historyRows = $schedule->history()
            ->select(['id', 'metadata'])
            ->latest('id')
            ->limit(500)
            ->cursor();

        foreach ($historyRows as $historyRow) {
            $path = $historyRow->metadata['file_path'] ?? null;
            if (is_string($path) && $this->isSafeStoragePath($path) && basename($path) === $filename) {
                $recordedPath = $path;

                break;
            }
        }

        $candidates = array_filter([
            $recordedPath,
            "custom-reports/{$schedule->getKey()}/{$filename}",
        ]);

        foreach ($candidates as $candidate) {
            if ($storage->exists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function isSafeFilename(string $filename): bool
    {
        if (
            in_array($filename, ['', '.', '..'], true)
            || str_contains($filename, "\0")
            || str_contains($filename, '/')
            || str_contains($filename, '\\')
            || preg_match('/[\r\n]/', $filename) === 1
        ) {
            return false;
        }

        return basename($filename) === $filename;
    }

    private function isSafeStoragePath(string $path): bool
    {
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '\\') || str_starts_with($path, '/')) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if (in_array($segment, ['', '.', '..'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get content type based on file extension.
     */
    private function getContentType(string $filename): string
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        return match ($extension) {
            'csv' => 'text/csv',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'pdf' => 'application/pdf',
            'json' => 'application/json',
            default => 'application/octet-stream',
        };
    }
}

<?php

declare(strict_types=1);

namespace Padmission\DataLens\Support;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\URL;

class ExportPaths
{
    // Standardized prefixes
    const string TEMP = 'data-lens/temp-exports';

    const string USER = 'data-lens/exports';

    /**
     * Get user export path for queued exports
     */
    public static function user(int | string $userId, string $filename): string
    {
        return self::USER . '/' . $userId . '/' . date('Y-m') . '/' . $filename;
    }

    /**
     * Get temp path for chunk files
     */
    public static function temp(string $filename): string
    {
        return self::TEMP . '/' . date('Y-m-d') . '/' . $filename;
    }

    /**
     * Get the deterministic temp path for one export's part file.
     *
     * Unlike temp(), this never depends on the current date, so the same
     * export/part index always resolves to the same path. Retries overwrite
     * their own part, and a later merge step can reconstruct the path
     * independently of when it runs.
     */
    public static function exportPart(int | string $exportId, string $date, int $partIndex): string
    {
        return self::exportPartsDirectory($exportId, $date) . '/part-' . $partIndex . '.csv';
    }

    public static function exportPartsDirectory(int | string $exportId, string $date): string
    {
        return self::TEMP . '/' . $date . '/export-' . $exportId;
    }

    // ExportDownloadController refuses a link without the user, so a forwarded
    // link never downloads for anyone but the exporter. The type is bound too
    // because two auth models (an admin and a user) can share an id.
    public static function signedDownloadUrl(string $path, Authenticatable $user, CarbonInterface $expiresAt): string
    {
        $params = [
            'path' => $path,
            'user' => (string) $user->getAuthIdentifier(),
            'user_type' => self::userType($user),
        ];

        if (Utils::isTenantEnabled() && ($tenantId = TenantResolver::getTenantId()) !== null) {
            $params['tenant'] = $tenantId;
        }

        return URL::temporarySignedRoute('data-lens.export.download', $expiresAt, $params);
    }

    public static function userType(Authenticatable $user): string
    {
        return $user instanceof Model ? $user->getMorphClass() : $user::class;
    }

    /**
     * Check if a path is temporary
     */
    public static function isTemp(string $path): bool
    {
        return str_starts_with($path, self::TEMP . '/');
    }

    /**
     * Verify a relative storage path is safe (no traversal, null bytes, or
     * absolute prefixes) and resides inside the Data Lens export directories.
     */
    public static function isSafeExportPath(string $path): bool
    {
        if (! self::hasSafeSegments($path)) {
            return false;
        }

        return str_starts_with($path, self::USER . '/')
            || str_starts_with($path, self::TEMP . '/');
    }

    /**
     * Verify a relative storage path is safe and resides inside the temp export directory.
     */
    public static function isSafeTempPath(string $path): bool
    {
        return self::hasSafeSegments($path) && self::isTemp($path);
    }

    private static function hasSafeSegments(string $path): bool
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
}

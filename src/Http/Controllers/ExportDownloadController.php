<?php

declare(strict_types=1);

namespace Padmission\DataLens\Http\Controllers;

use Filament\Facades\Filament;
use Filament\Models\Contracts\HasTenants;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Padmission\DataLens\Support\ExportPaths;
use Padmission\DataLens\Support\TenantMembership;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Support\Utils;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportDownloadController extends Controller
{
    /**
     * Download an exported file.
     *
     * @return BinaryFileResponse|StreamedResponse
     */
    public function __invoke(Request $request, string $path)
    {
        abort_unless($request->hasValidSignature(), 401, 'Invalid or expired download link.');
        abort_unless(ExportPaths::isSafeExportPath($path), 404, 'Export file not found.');

        // Every issuer binds the link to the exporter, so a link without a user is
        // forwardable by design and refused. The tenant stays optional: a
        // cross-tenant admin export has no active tenant to bind.
        $boundUserId = $request->query('user');
        $boundUserType = $request->query('user_type');
        if (
            blank($boundUserId)
            || blank($boundUserType)
            || ! $this->authenticateBoundUser((string) $boundUserId, (string) $boundUserType) instanceof Authenticatable
        ) {
            abort(403, 'You are not authorized to download this export.');
        }

        // This route sits outside any Filament panel, so with URL-based Filament tenancy no
        // tenant resolves here. The requester must still belong to the link's tenant: they may
        // have been removed since the export ran. When nothing can confirm that, refuse.
        $boundTenantId = $request->query('tenant');
        if ($boundTenantId !== null && Utils::isTenantEnabled()) {
            $currentTenantId = TenantResolver::getTenantId();

            $user = auth()->user();
            $isMember = TenantMembership::check($user, (string) $boundTenantId);

            // With a matching tenant resolved by the host, only canAccessTenant() overrules it: the
            // user's tenant column may just name their home tenant.
            $allowed = $currentTenantId === null
                ? $isMember === true
                : $currentTenantId === (string) $boundTenantId && ($isMember !== false || ! $user instanceof HasTenants);

            abort_unless($allowed, 403, 'You are not authorized to download this export.');
        }

        $disk = Storage::disk(Utils::getStorageDisk());
        abort_unless($disk->exists($path), 404, 'Export file not found.');

        $isTemp = ExportPaths::isTemp($path);
        $headers = [
            'Content-Type' => $disk->mimeType($path) ?? 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ];

        // For local disk with temp files, use download() with deleteFileAfterSend()
        if ($isTemp && $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            return response()->download(
                $disk->path($path),
                basename($path),
                $headers
            )->deleteFileAfterSend();
        }

        // For non-local disks or permanent files, use streamDownload
        $response = response()->streamDownload(
            function () use ($disk, $path): void {
                $stream = $disk->readStream($path);
                fpassthru($stream);
                if (is_resource($stream)) {
                    fclose($stream);
                }
            },
            basename($path),
            $headers
        );

        // Register cleanup for temporary files on non-local disks
        if ($isTemp) {
            register_shutdown_function(fn () => $disk->delete($path));
        }

        return $response;
    }

    /**
     * The route runs under `web` only, but the exporter may be signed in on a panel's own guard
     * (`->authGuard('admin')`). Accept the signed-in user of the default guard or of any panel
     * guard whose identifier and model type match the link, and use that guard from here on.
     */
    private function authenticateBoundUser(string $boundUserId, string $boundUserType): ?Authenticatable
    {
        $guards = [config('auth.defaults.guard')];

        foreach (Filament::getPanels() as $panel) {
            $guards[] = $panel->getAuthGuard();
        }

        foreach (array_unique(array_filter($guards)) as $guard) {
            try {
                $user = Auth::guard($guard)->user();
            } catch (InvalidArgumentException) {
                continue;
            }

            if (
                $user instanceof Authenticatable
                && (string) $user->getAuthIdentifier() === $boundUserId
                && ExportPaths::userType($user) === $boundUserType
            ) {
                Auth::shouldUse($guard);

                return $user;
            }
        }

        return null;
    }
}

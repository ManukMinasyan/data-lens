<?php

declare(strict_types=1);

namespace Padmission\DataLens\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\DataLensPlugin;
use Padmission\DataLens\Enums\ApiAuthType;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Support\CustomFieldTenantConstraint;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Support\Utils;
use Relaticle\CustomFields\Services\TenantContextService;
use Symfony\Component\HttpFoundation\Response;

class DataLensApiAuth
{
    /**
     * Marks a request whose report resolution and authentication already ran,
     * so stacking this middleware more than once cannot repeat the work.
     */
    private const HANDLED_ATTRIBUTE = 'data-lens.api.authenticated';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->attributes->get(self::HANDLED_ATTRIBUTE) === true) {
            return $next($request);
        }

        if (! Utils::isApiEnabled()) {
            return response()->json(['error' => __('data-lens::data-lens.api.error_report_not_found')], 404);
        }

        // Enforce rate limiting before report lookup/auth to throttle brute-force and scraping.
        $maxAttempts = (int) config('data-lens.api.rate_limit_per_minute', 120);
        if ($maxAttempts > 0) {
            $rateLimitKey = 'data-lens:api:' . ($request->ip() ?? 'unknown') . ':' . (($request->route('uuid') ?? 'unknown'));
            if (RateLimiter::tooManyAttempts($rateLimitKey, $maxAttempts)) {
                return response()->json(
                    ['error' => 'Too many requests.'],
                    429,
                    ['Retry-After' => (string) RateLimiter::availableIn($rateLimitKey)],
                );
            }

            RateLimiter::hit($rateLimitKey, 60);
        }

        $uuid = $request->route('uuid');
        if (! $uuid) {
            return response()->json(['error' => __('data-lens::data-lens.api.error_invalid_request')], 400);
        }

        // IP restrictions are global, so evaluate them before report lookup
        // to avoid confirming whether a report identifier exists.
        if (! $this->validateIpAddress($request)) {
            return response()->json(['error' => __('data-lens::data-lens.api.error_access_denied')], 403);
        }

        $reportModel = DataLens::customReportModel();
        $reportQuery = $reportModel::where('api_uuid', $uuid)
            ->where('settings->api->enabled', true)
            ->where('is_draft', false)
            ->with('users');

        $currentPanel = Filament::getCurrentPanel();
        if ($currentPanel instanceof Panel) {
            $reportQuery->where(function ($query) use ($currentPanel): void {
                $query->whereNull('panel_id')
                    ->orWhere('panel_id', $currentPanel->getId());
            });
        }

        $report = $reportQuery->first();

        if (! $report) {
            return response()->json(['error' => __('data-lens::data-lens.api.error_report_not_found')], 404);
        }

        if (! $this->isApiEnabledForReportPanel($report, $currentPanel)) {
            return response()->json(['error' => __('data-lens::data-lens.api.error_report_not_found')], 404);
        }

        $apiSettings = $report->getApiSettings();
        $authType = $apiSettings->authType;

        switch ($authType) {
            case ApiAuthType::NONE:
                // Public access - no authentication required
                break;

            case ApiAuthType::API_KEY:
                if (! $this->validateApiKey($request, $report)) {
                    Log::warning('Data Lens API authentication failed', [
                        'report_uuid' => $uuid,
                        'auth_type' => $authType->value,
                        'ip' => $request->ip(),
                    ]);

                    return response()->json(['error' => __('data-lens::data-lens.api.error_invalid_api_key')], 401);
                }

                break;

            case ApiAuthType::SANCTUM:
                if (! $this->validateSanctumToken($report)) {
                    Log::warning('Data Lens API authentication failed', [
                        'report_uuid' => $uuid,
                        'auth_type' => $authType->value,
                        'ip' => $request->ip(),
                    ]);

                    return response()->json(['error' => __('data-lens::data-lens.api.error_auth_required')], 401);
                }

                break;

            default:
                return response()->json(['error' => __('data-lens::data-lens.api.error_invalid_auth_config')], 500);
        }

        $hasCustomFieldsTenant = class_exists(TenantContextService::class);
        $previousCfTenant = $hasCustomFieldsTenant ? CustomFieldTenantConstraint::boundTenantId() : null;
        $previousCfResolver = $hasCustomFieldsTenant ? CustomFieldTenantConstraint::boundTenantResolver() : null;
        $previousOverrideTenantId = TenantResolver::getOverrideTenantId();

        if (Utils::isTenantEnabled()) {
            // getTenantKey() falls back to the ambient tenant, which would accept a tenantless report.
            $tenantKey = $report->getAttribute(Utils::getTenantKeyName());
            if ($tenantKey === null || $tenantKey === '') {
                return response()->json(['error' => __('data-lens::data-lens.api.error_access_denied')], 403);
            }

            Context::add(config('data-lens.tenant_context.key', 'tenant_id'), $tenantKey);
            TenantResolver::setOverrideTenantId($tenantKey);

            if ($hasCustomFieldsTenant) {
                CustomFieldTenantConstraint::bindTenant($tenantKey);
            }
        }

        $request->attributes->set(self::HANDLED_ATTRIBUTE, true);

        try {
            return $next($request);
        } finally {
            TenantResolver::setOverrideTenantId($previousOverrideTenantId);

            if ($hasCustomFieldsTenant && Utils::isTenantEnabled()) {
                CustomFieldTenantConstraint::restoreBinding($previousCfTenant, $previousCfResolver);
            }
        }
    }

    private function validateApiKey(Request $request, $report): bool
    {
        // The X-API-Key header is the supported transport. The api_key query
        // parameter is deprecated because URLs end up in access logs, but it
        // is still accepted unless disabled so existing integrations keep working.
        $apiKey = $request->header('X-API-Key');

        if ($apiKey === null && Utils::allowsQueryStringApiKey()) {
            $apiKey = $request->query('api_key');
        }

        if (! is_string($apiKey) || $apiKey === '') {
            return false;
        }

        return $report->hasValidApiKey($apiKey);
    }

    /**
     * A Sanctum caller gets the report only when the in-app report view would
     * show it to them: they can open a panel that runs Data Lens and the host's
     * `view` policy allows the report. The token user also becomes the
     * request's user, so host global scopes that read `auth()->user()` (row
     * visibility such as per-agency scoping) shape the API data the same way
     * they shape the in-app table.
     */
    private function validateSanctumToken(CustomReport $report): bool
    {
        $guard = Auth::guard('sanctum');

        if (! $guard->check()) {
            return false;
        }

        $user = $guard->user();

        if (! $this->canAccessDataLensPanel($user, $report)) {
            return false;
        }

        if (! Gate::forUser($user)->allows('view', $report)) {
            return false;
        }

        Auth::shouldUse('sanctum');

        return true;
    }

    /**
     * Mirrors Filament's own panel gate: a user model that does not implement
     * FilamentUser may only reach a panel in the local environment.
     */
    private function canAccessDataLensPanel(Authenticatable $user, ?CustomReport $report = null): bool
    {
        if (! $user instanceof FilamentUser) {
            return config('app.env') === 'local';
        }

        $panels = collect(Filament::getPanels())
            ->filter(fn (Panel $panel): bool => $panel->hasPlugin(DataLensPlugin::$id));

        if ($panels->isEmpty()) {
            return true;
        }

        $targetPanelId = $report?->getAttribute('panel_id') ?? Filament::getCurrentPanel()?->getId();

        if (filled($targetPanelId)) {
            $targetPanel = $panels->first(fn (Panel $panel): bool => $panel->getId() === $targetPanelId);

            return $targetPanel instanceof Panel && $user->canAccessPanel($targetPanel);
        }

        return $panels->contains(fn (Panel $panel): bool => $user->canAccessPanel($panel));
    }

    /**
     * Honour plugin-level ->disableApi() even on global /api/data-lens/* routes
     * where Filament::getCurrentPanel() is null.
     */
    private function isApiEnabledForReportPanel(CustomReport $report, ?Panel $currentPanel): bool
    {
        $panels = collect(Filament::getPanels())
            ->filter(fn (Panel $panel): bool => $panel->hasPlugin(DataLensPlugin::$id));

        if ($panels->isEmpty()) {
            return true;
        }

        $reportPanelId = $report->getAttribute('panel_id');
        if (filled($reportPanelId)) {
            $reportPanel = $panels->first(fn (Panel $panel): bool => $panel->getId() === $reportPanelId);
            if (! $reportPanel instanceof Panel) {
                return false;
            }

            /** @var DataLensPlugin $plugin */
            $plugin = $reportPanel->getPlugin(DataLensPlugin::$id);

            return $plugin->getApiEnabled();
        }

        if ($currentPanel instanceof Panel && $currentPanel->hasPlugin(DataLensPlugin::$id)) {
            /** @var DataLensPlugin $plugin */
            $plugin = $currentPanel->getPlugin(DataLensPlugin::$id);

            return $plugin->getApiEnabled();
        }

        return $panels->contains(function (Panel $panel): bool {
            /** @var DataLensPlugin $plugin */
            $plugin = $panel->getPlugin(DataLensPlugin::$id);

            return $plugin->getApiEnabled();
        });
    }

    private function validateIpAddress(Request $request): bool
    {
        $whitelist = Utils::getApiWhitelistedIps();

        // No IP restrictions when whitelist is not configured (null or empty array)
        if ($whitelist === null || $whitelist === []) {
            return true;
        }

        $clientIp = $request->ip();

        return collect($whitelist)->contains(fn (string $pattern): bool => $this->ipMatchesPattern($clientIp, $pattern));
    }

    private function ipMatchesPattern(string $clientIp, string $pattern): bool
    {
        if ($clientIp === $pattern) {
            return true;
        }

        if (! str_contains($pattern, '/')) {
            return false;
        }

        $parts = explode('/', $pattern, 2);
        if (count($parts) !== 2) {
            return false;
        }

        [$subnet, $bits] = $parts;

        // Validate that bits is numeric
        if (! is_numeric($bits)) {
            return false;
        }

        $bits = (int) $bits;

        if (filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && filter_var($clientIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $this->ipv4InRange($clientIp, $subnet, $bits);
        }

        if (filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) && filter_var($clientIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return $this->ipv6InRange($clientIp, $subnet, $bits);
        }

        return false;
    }

    private function ipv4InRange(string $ip, string $subnet, int $bits): bool
    {
        if ($bits < 0 || $bits > 32) {
            return false;
        }

        $ip = ip2long($ip);
        $subnet = ip2long($subnet);
        $mask = -1 << (32 - $bits);
        $subnet &= $mask;

        return ($ip & $mask) === $subnet;
    }

    private function ipv6InRange(string $ip, string $subnet, int $bits): bool
    {
        if ($bits < 0 || $bits > 128) {
            return false;
        }

        $ipHex = $this->convertToHexString(inet_pton($ip));
        $subnetHex = $this->convertToHexString(inet_pton($subnet));

        return $this->requiresPartialNibbleComparison($bits)
            ? $this->matchesWithPartialNibble($ipHex, $subnetHex, $bits)
            : $this->matchesFullNibbles($ipHex, $subnetHex, $bits);
    }

    private function convertToHexString(string $binary): string
    {
        return unpack('H*', $binary)[1];
    }

    private function requiresPartialNibbleComparison(int $bits): bool
    {
        return $bits % 4 !== 0;
    }

    private function matchesFullNibbles(string $ipHex, string $subnetHex, int $bits): bool
    {
        $nibbleCount = $bits / 4;
        $ipPrefix = substr($ipHex, 0, $nibbleCount);
        $subnetPrefix = substr($subnetHex, 0, $nibbleCount);

        return $ipPrefix === $subnetPrefix;
    }

    private function matchesWithPartialNibble(string $ipHex, string $subnetHex, int $bits): bool
    {
        $fullNibbleCount = intval($bits / 4);

        if (! $this->matchesFullNibbles($ipHex, $subnetHex, $fullNibbleCount * 4)) {
            return false;
        }

        return $this->partialNibbleMatches($ipHex, $subnetHex, $fullNibbleCount, $bits);
    }

    private function partialNibbleMatches(string $ipHex, string $subnetHex, int $nibbleIndex, int $totalBits): bool
    {
        if (! $this->hasNibbleAtIndex($ipHex, $nibbleIndex) ||
            ! $this->hasNibbleAtIndex($subnetHex, $nibbleIndex)) {
            return false;
        }

        $ipNibble = hexdec($ipHex[$nibbleIndex]);
        $subnetNibble = hexdec($subnetHex[$nibbleIndex]);
        $mask = $this->createNibbleMask($totalBits);

        return ($ipNibble & $mask) === ($subnetNibble & $mask);
    }

    private function hasNibbleAtIndex(string $hex, int $index): bool
    {
        return $index < strlen($hex);
    }

    private function createNibbleMask(int $totalBits): int
    {
        $bitsInPartialNibble = $totalBits % 4;

        return 0xF << (4 - $bitsInPartialNibble);
    }
}

<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data;

use Padmission\DataLens\Http\Middleware\DataLensApiAuth;
use Spatie\LaravelData\Data;

/**
 * Per-panel route configuration for Data Lens API routes.
 *
 * This enables enterprise-grade flexibility by allowing each Filament panel
 * to have its own API route structure, middleware stack, and authentication.
 */
class PanelRouteConfigurationData extends Data
{
    public function __construct(
        public bool $enableApiRoutes = true,
        public string $apiPath = 'api/data-lens/reports',
        public ?array $middleware = null,
        public bool $hideAuthenticationUI = false,
    ) {}

    /**
     * Get the full API path.
     */
    public function getApiPath(): string
    {
        return trim($this->apiPath, '/');
    }

    /**
     * Get the middleware stack for the API routes.
     *
     * The built-in DataLensApiAuth is always part of the stack: besides
     * authenticating the request it resolves the report, enforces the
     * per-report API toggle and IP whitelist, and pushes tenant context.
     * Configured and per-panel middleware are additive, never a replacement,
     * so an empty or emptied stack can never leave the routes unprotected.
     *
     * @return array<int, string>
     */
    public function getApiMiddleware(): array
    {
        $configured = config('data-lens.api.middleware', []);

        $stack = [
            ...is_array($configured) ? $configured : [$configured],
            ...$this->middleware ?? [],
        ];

        if (! in_array(DataLensApiAuth::class, $stack, true)) {
            array_unshift($stack, DataLensApiAuth::class);
        }

        return array_values(array_unique($stack));
    }
}

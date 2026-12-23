<?php

declare(strict_types=1);

namespace Padmission\DataLens\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Panel-aware API authentication middleware.
 *
 * This used to skip the built-in authentication whenever a panel declared its
 * own middleware stack, which turned any custom stack into a full bypass of
 * report resolution, the per-report API toggle, the IP whitelist and the
 * per-report authentication. It now always defers to DataLensApiAuth, which
 * runs exactly once per request regardless of how often it is stacked.
 *
 * @deprecated Register DataLensApiAuth directly; this alias only remains so
 *             existing middleware stacks keep resolving.
 */
class PanelAwareApiAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        return app(DataLensApiAuth::class)->handle($request, $next);
    }
}

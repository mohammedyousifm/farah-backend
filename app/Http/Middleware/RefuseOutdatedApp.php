<?php

namespace App\Http\Middleware;

use App\Models\AppVersion;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The forced update, enforced by the server and not only announced in GET /app/config.
 *
 * The app sends X-App-Version and its platform (X-Platform, or X-App-Platform from builds before
 * 2026-12-15) on every call. A build older than `min_supported` for its platform (app_versions) is
 * answered with 426 and the app shows its update screen. GET /app/config stays open so that screen can
 * load. Calls without the headers (the panels' own requests, webhooks, the first builds) are let through:
 * refusing them would lock out every phone that has not updated yet.
 *
 * The code stays `update_required`: the builds already on phones look for exactly that word.
 */
class RefuseOutdatedApp
{
    public function handle(Request $request, Closure $next): Response
    {
        $version = trim((string) $request->header('X-App-Version'));
        $platform = strtolower(trim((string) ($request->header('X-Platform') ?: $request->header('X-App-Platform'))));

        if ($version === '' || ! in_array($platform, AppVersion::PLATFORMS, true) || $request->routeIs('api.v1.app.config')) {
            return $next($request);
        }

        $minimum = (string) AppVersion::minimum($platform);

        if ($minimum !== '' && preg_match('/^\d+(\.\d+)*$/', $version) && version_compare($version, $minimum, '<')) {
            return response()->json([
                'message' => __('api.update_required'),
                'code' => 'update_required',
                'min_supported' => $minimum,
                'data' => ['minimum' => $minimum],
            ], 426);
        }

        return $next($request);
    }
}

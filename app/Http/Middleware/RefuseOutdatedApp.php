<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The "minimum app version" setting, enforced by the server and not only announced in GET /app/config.
 *
 * The app sends X-App-Version and X-App-Platform (ios | android) on every call. A build older than the
 * minimum for its platform is answered with 426 `update_required`, and the app shows its update screen.
 * GET /app/config stays open so that screen can load. Calls without the headers (the panels' own
 * requests, webhooks, builds from before 2026-11-29) are let through: the header is new, and refusing
 * them would lock out every phone that has not updated yet.
 */
class RefuseOutdatedApp
{
    public function handle(Request $request, Closure $next): Response
    {
        $version = trim((string) $request->header('X-App-Version'));
        $platform = strtolower(trim((string) $request->header('X-App-Platform')));

        if ($version === '' || ! in_array($platform, ['ios', 'android'], true) || $request->routeIs('api.v1.app.config')) {
            return $next($request);
        }

        $minimum = trim((string) Setting::get('min_app_version_'.$platform));

        if ($minimum !== '' && preg_match('/^\d+(\.\d+)*$/', $version) && version_compare($version, $minimum, '<')) {
            return response()->json([
                'message' => __('api.update_required'),
                'code' => 'update_required',
                'data' => ['minimum' => $minimum],
            ], 426);
        }

        return $next($request);
    }
}

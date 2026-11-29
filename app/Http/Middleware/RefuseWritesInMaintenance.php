<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin → Settings → "maintenance mode" is enforced here, not only shown by the app: while it is on, the API
 * answers every reading request as usual (browse, my bookings and their entry codes, invoices) and refuses the
 * ones that change something (book, pay, refund, review, complain, edit the profile, provider edits) with 503.
 *
 * Still accepted: signing in and out, the payment gateway's webhook (money already paid must be recorded),
 * registering the phone for notifications, marking notifications read, and checking arriving customers in.
 * The dashboards are not behind this switch.
 */
class RefuseWritesInMaintenance
{
    private const ALLOWED = [
        'api/v1/payments/webhook',
        'api/v1/auth/*',
        'api/v1/me/device-tokens',
        'api/v1/notifications/*',
        'api/v1/track',
        'api/v1/provider/bookings/check-in',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe() || $request->is(...self::ALLOWED) || ! Setting::get('maintenance_mode')) {
            return $next($request);
        }

        return response()->json(['message' => __('api.maintenance'), 'code' => 'maintenance'], 503, ['Retry-After' => 300]);
    }
}

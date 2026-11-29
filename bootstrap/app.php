<?php

use App\Exceptions\BusinessException;
use App\Http\Controllers\Web\Support\SiteLocale;
use App\Http\Middleware\ApiAlwaysJson;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\PreventDuplicateRequests;
use App\Http\Middleware\RefuseOutdatedApp;
use App\Http\Middleware\RefuseWritesInMaintenance;
use App\Http\Middleware\ReleaseExpiredHolds;
use App\Http\Middleware\RequestId;
use App\Http\Middleware\ResolveProvider;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetApiLocale;
use App\Support\Wait;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // X-Forwarded-* headers are trusted only from the proxies named in TRUSTED_PROXIES (comma list, or '*').
        // Off by default: the host already hands PHP the real client address and HTTPS=on, and trusting every
        // sender would let anyone fake X-Forwarded-For and dodge the per-IP limits (sign-in codes, guests).
        if ($trusted = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: $trusted === '*' ? '*' : array_map('trim', explode(',', $trusted)));
        }

        // --- API (owned by the API workstream) ---
        $middleware->append([RequestId::class, SecurityHeaders::class]);
        $middleware->api(
            prepend: [SetApiLocale::class, ApiAlwaysJson::class, RefuseOutdatedApp::class, RefuseWritesInMaintenance::class],
            append: [ReleaseExpiredHolds::class, PreventDuplicateRequests::class],
        );
        // A guest on the API is answered with JSON 401, never sent to a web login page (there is no "login" route).
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : url('/'));
        $middleware->alias([
            'active' => EnsureUserIsActive::class,
            'provider' => ResolveProvider::class,
        ]);
        // Fake payment gateway form posts from a standalone page.
        // The phone scanner page stays open for a whole shift; its long random link is the key.
        $middleware->preventRequestForgery(except: ['payments/fake/*', 'scan/*', 'csp-report']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Expected, user-facing failures (wrong code, slot taken, ...): shown to the user, not logged as errors.
        $exceptions->dontReport(BusinessException::class);

        // Friendly, translated JSON for the common API errors.
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => __('api.unauthenticated'), 'code' => 'unauthenticated'], 401);
            }
        });
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => __('api.not_found'), 'code' => 'not_found'], 404);
            }
        });
        $exceptions->render(function (AccessDeniedHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => $e->getMessage() ?: __('api.forbidden'), 'code' => 'forbidden'], 403);
            }
        });
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if ($request->is('api/*')) {
                $seconds = (int) ($e->getHeaders()['Retry-After'] ?? 60);

                // "after 12 minutes", not "wait 713 seconds".
                return response()->json(['message' => __('api.too_many_attempts_wait', ['wait' => Wait::human($seconds)]), 'code' => 'too_many_attempts', 'retry_after' => $seconds], 429, $e->getHeaders());
            }
        });
        $exceptions->render(function (MethodNotAllowedHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => __('api.method_not_allowed'), 'code' => 'method_not_allowed'], 405, ['Allow' => $e->getHeaders()['Allow'] ?? '']);
            }
        });
        // A signed link (invoice PDF, private file) opened after its time, or altered: say so in the visitor's
        // language instead of the framework's "Invalid signature." The 403 page shows this text.
        $exceptions->map(function (InvalidSignatureException $e) {
            $request = request();
            $expired = URL::hasCorrectSignature($request) && ! URL::signatureHasNotExpired($request);
            $key = ! $expired ? 'invalid' : ($request->routeIs('invoices.pdf') ? 'invoice_expired' : 'expired');

            return new HttpException(403, __("api.links.{$key}", [], SiteLocale::forErrorPage()), $e);
        });
    })->create();

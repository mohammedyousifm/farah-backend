<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The API speaks JSON to everyone, whatever the caller's Accept header says: a browser or a plain curl
 * gets "401 unauthenticated" / "422 validation" as JSON instead of a redirect to a login page that
 * does not exist (which used to end in a 500).
 *
 * It also turns absurd numeric ids in the address (longer than any real id) into a clean "not found"
 * before they reach a controller that expects an integer.
 */
class ApiAlwaysJson
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');

        foreach ($request->route()?->parameters() ?? [] as $value) {
            if (is_string($value) && strlen($value) > 18 && ctype_digit($value)) {
                throw new NotFoundHttpException;
            }
        }

        return $next($request);
    }
}

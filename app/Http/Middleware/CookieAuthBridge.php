<?php

namespace App\Http\Middleware;

use App\Support\AuthCookie;
use Closure;
use Illuminate\Http\Request;

/**
 * DB-02 (round2): bridge the httpOnly auth cookie into the existing
 * bearer-token pipeline.
 *
 * When a request carries no Authorization header but does carry the
 * httpOnly session cookie, the cookie value is presented to the rest
 * of the stack as the bearer token, so Sanctum guards and the Staff /
 * getQuickLoginUrl header reads keep working unchanged.
 *
 * CSRF guard: cookie credentials are only bridged when the request
 * carries `X-Requested-With: XMLHttpRequest`. That header makes the
 * request non-simple, so a cross-site form/fetch cannot set it without
 * a CORS preflight this API never grants — a forged cross-site request
 * therefore arrives without the header and is not authenticated by the
 * cookie. Header-token clients (API consumers, apps) are unaffected:
 * an explicit Authorization header always wins and is never rewritten.
 */
class CookieAuthBridge
{
    public function handle(Request $request, Closure $next)
    {
        if (!$request->headers->has('authorization')
            && $request->header('x-requested-with') === 'XMLHttpRequest'
        ) {
            $token = AuthCookie::tokenFromRequest($request);
            if ($token !== null) {
                $request->headers->set('authorization', 'Bearer ' . $token);
            }
        }
        return $next($request);
    }
}

<?php

namespace App\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * DB-02 (round2): the session token's transport/storage convergence.
 *
 * The Sanctum bearer token issued at login is ALSO delivered as an
 * httpOnly cookie so that no JavaScript-readable storage (localStorage)
 * ever holds a credential. A second, non-httpOnly "session presence"
 * cookie carries only an opaque, non-credential session fingerprint
 * (HMAC of the token, truncated): first-party scripts use it purely as
 * a "logged in / which session" identity signal for change detection,
 * never as an Authorization value.
 *
 * The cookie lifetime mirrors the SPA storage TTL the clients used
 * before (21600s), so login persistence behaviour is unchanged.
 */
class AuthCookie
{
    public const TOKEN_COOKIE = 'suzu_auth_token';
    public const SESSION_COOKIE = 'suzu_auth_session';
    public const MAX_AGE = 21600; // seconds; parity with the old SPA envelope TTL

    /** Raw Sanctum token (no "Bearer " prefix) out of generateAuthData(). */
    public static function rawTokenFromAuthData(array $authData): ?string
    {
        $auth = $authData['auth_data'] ?? null;
        if (!is_string($auth) || $auth === '') {
            return null;
        }
        return str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : $auth;
    }

    /** Opaque per-session fingerprint; useless as a credential. */
    public static function sessionFingerprint(string $rawToken): string
    {
        return substr(hash_hmac('sha256', $rawToken, (string) config('app.key')), 0, 32);
    }

    private static function secure(Request $request): bool
    {
        return $request->isSecure() || str_starts_with((string) config('app.url'), 'https://');
    }

    /** Attach both cookies to a login-issuance response. */
    public static function attach($response, Request $request, array $authData)
    {
        $raw = self::rawTokenFromAuthData($authData);
        if ($raw === null) {
            return $response;
        }
        $expire = time() + self::MAX_AGE;
        $secure = self::secure($request);
        $response->headers->setCookie(new Cookie(
            self::TOKEN_COOKIE, $raw, $expire, '/', null, $secure, true, false, Cookie::SAMESITE_LAX
        ));
        $response->headers->setCookie(new Cookie(
            self::SESSION_COOKIE, self::sessionFingerprint($raw), $expire, '/', null, $secure, false, false, Cookie::SAMESITE_LAX
        ));
        return $response;
    }

    /** Expire both cookies (logout). */
    public static function forget($response, Request $request)
    {
        $secure = self::secure($request);
        foreach ([[self::TOKEN_COOKIE, true], [self::SESSION_COOKIE, false]] as [$name, $httpOnly]) {
            $response->headers->setCookie(new Cookie(
                $name, '', 1, '/', null, $secure, $httpOnly, false, Cookie::SAMESITE_LAX
            ));
        }
        return $response;
    }

    /** Raw token carried by the httpOnly cookie, if any. */
    public static function tokenFromRequest(Request $request): ?string
    {
        $value = $request->cookie(self::TOKEN_COOKIE);
        return is_string($value) && $value !== '' ? $value : null;
    }
}

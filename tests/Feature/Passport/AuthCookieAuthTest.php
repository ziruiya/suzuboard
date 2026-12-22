<?php

namespace Tests\Feature\Passport;

use App\Support\AuthCookie;
use Tests\TotpTestCase;

/**
 * DB-02 (round2): the login token must travel as an httpOnly cookie,
 * never as a value first-party JavaScript has to persist in
 * localStorage.
 *
 *  - login issues suzu_auth_token (httpOnly) + suzu_auth_session
 *    (JS-readable presence fingerprint, not a credential);
 *  - the cookie authenticates API requests only when the request
 *    carries X-Requested-With: XMLHttpRequest (CSRF guard);
 *  - an explicit Authorization header always wins over the cookie;
 *  - the presence fingerprint alone authenticates nothing;
 *  - logout expires both cookies.
 */
class AuthCookieAuthTest extends TotpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The api middleware group does not run EncryptCookies, so a
        // browser sends these cookies raw; disable the test framework's
        // default request-cookie encryption to match production.
        $this->disableCookieEncryption();
        // JSON test requests only carry cookies in credentials mode,
        // which is exactly how the browser clients send them.
        $this->withCredentials();
    }

    private function login()
    {
        $user = $this->makeUser(['is_admin' => 0]);
        $response = $this->postJson('/api/v1/passport/auth/login', [
            'email' => $user->email, 'password' => 'password123',
        ])->assertOk()->assertJsonStructure(['data' => ['auth_data']]);

        $raw = AuthCookie::rawTokenFromAuthData($response->json('data'));
        $this->assertNotEmpty($raw);
        return [$user, $response, $raw];
    }

    private function cookieValue($response, string $name): ?string
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name) {
                return $cookie->getValue();
            }
        }
        return null;
    }

    public function test_login_sets_httponly_token_cookie_and_presence_cookie(): void
    {
        [, $response, $raw] = $this->login();

        $this->assertSame($raw, $this->cookieValue($response, AuthCookie::TOKEN_COOKIE));
        $this->assertSame(
            AuthCookie::sessionFingerprint($raw),
            $this->cookieValue($response, AuthCookie::SESSION_COOKIE)
        );
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === AuthCookie::TOKEN_COOKIE) {
                $this->assertTrue($cookie->isHttpOnly(), 'token cookie must be httpOnly');
                $this->assertSame('lax', strtolower((string) $cookie->getSameSite()));
            }
            if ($cookie->getName() === AuthCookie::SESSION_COOKIE) {
                $this->assertFalse($cookie->isHttpOnly(), 'presence cookie is a JS-readable fingerprint by design');
            }
        }
    }

    public function test_cookie_authenticates_user_route_with_xhr_header(): void
    {
        [, , $raw] = $this->login();

        $this->withCookie(AuthCookie::TOKEN_COOKIE, $raw)
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->getJson('/api/v1/user/info')
            ->assertOk();
    }

    public function test_cookie_is_not_bridged_without_xhr_header(): void
    {
        [, , $raw] = $this->login();

        // No X-Requested-With: a cross-site simple request must not be
        // authenticated by the cookie alone.
        $this->withCookie(AuthCookie::TOKEN_COOKIE, $raw)
            ->getJson('/api/v1/user/info')
            ->assertStatus(403);
    }

    public function test_presence_fingerprint_alone_authenticates_nothing(): void
    {
        [, , $raw] = $this->login();

        $this->withCookie(AuthCookie::TOKEN_COOKIE, AuthCookie::sessionFingerprint($raw))
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->getJson('/api/v1/user/info')
            ->assertStatus(403);
    }

    public function test_explicit_authorization_header_wins_over_cookie(): void
    {
        [, , $raw] = $this->login();

        // A bogus explicit header must not be "rescued" by a valid cookie.
        $this->withCookie(AuthCookie::TOKEN_COOKIE, $raw)
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->withHeader('Authorization', 'Bearer not-a-real-token')
            ->getJson('/api/v1/user/info')
            ->assertStatus(403);
    }

    public function test_logout_expires_both_cookies(): void
    {
        [, , $raw] = $this->login();

        $response = $this->withCookie(AuthCookie::TOKEN_COOKIE, $raw)
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson('/api/v1/passport/auth/logout')
            ->assertOk();

        $response->assertCookieExpired(AuthCookie::TOKEN_COOKIE);
        $response->assertCookieExpired(AuthCookie::SESSION_COOKIE);
    }
}

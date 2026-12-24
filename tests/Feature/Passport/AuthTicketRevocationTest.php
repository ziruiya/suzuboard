<?php

namespace Tests\Feature\Passport;

use App\Models\User;
use App\Services\Auth\LoginService;
use App\Services\Auth\MailLinkService;
use App\Services\AuthService;
use App\Utils\CacheKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * SB-TA batch 2 (auth group):
 *  - TA-012: a pre-signed quick-login ticket is bound to its issuing
 *    session and the account auth version; revoking the session or
 *    rotating credentials (password reset) kills outstanding tickets,
 *    and a ticket can be redeemed exactly once.
 *  - TA-013: an admin password change revokes the target's tokens and
 *    bumps the auth version in the same commit.
 *  - TA-014: a ban commits together with the session revocation, and
 *    the Admin middleware rejects banned users outright.
 */
class AuthTicketRevocationTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        \Mockery::close();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        try {
            DB::purge();
            DB::disconnect();
        } catch (\Throwable $e) {
        }
        gc_collect_cycles();

        parent::setUp();
        Cache::flush();
    }

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'ta-auth-' . uniqid() . '@example.com',
            'password' => password_hash('password123', PASSWORD_DEFAULT),
            'uuid' => '00000000-0000-0000-0000-' . bin2hex(random_bytes(6)),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0,
            'commission_balance' => 0,
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'is_admin' => 0,
            'is_staff' => 0,
            'expired_at' => 0,
            'remind_expire' => 1,
            'remind_traffic' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    public function test_make_user_uuids_are_wellformed_and_unique_across_many_users(): void
    {
        $uuids = [];
        for ($i = 0; $i < 30; $i++) {
            $uuids[] = $this->makeUser()->uuid;
        }
        foreach ($uuids as $uuid) {
            $this->assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $uuid);
        }
        $this->assertSame(30, count(array_unique($uuids)));
    }

    private function quickLoginCode(User $user, int $sessionId): string
    {
        $url = (new LoginService())->generateQuickLoginUrl($user, 'dashboard', $sessionId);
        $this->assertNotNull($url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        // The URL embeds the code in the fragment-style redirect target.
        $fragment = (string) parse_url($url, PHP_URL_FRAGMENT);
        parse_str(str_replace('/login?', '', $fragment), $fragQuery);
        $code = $fragQuery['verify'] ?? $query['verify'] ?? null;
        $this->assertNotEmpty($code, 'quick login URL must carry a verify code: ' . $url);
        return (string) $code;
    }

    private function uriBySuffix(string $suffix): string
    {
        // Several routes share the suffix (V1 user routes vs the V2
        // admin surface); the admin one is the route under test.
        $matches = [];
        foreach (Route::getRoutes() as $route) {
            if (str_ends_with($route->uri(), $suffix)
                && str_contains((string) $route->getActionName(), 'V2\\Admin\\')) {
                $matches[] = '/' . $route->uri();
            }
        }
        // F-TP-13-07: the route under test must be unambiguous. If a
        // second admin route ever registers the same suffix, fail
        // loudly here instead of silently testing whichever route
        // happens to be registered first.
        $this->assertCount(1, $matches, "admin route *{$suffix} must resolve to exactly one route, got: " . implode(', ', $matches));
        return $matches[0];
    }

    // ---------------- TA-012 ----------------

    public function test_ticket_requires_confirmed_cache_deletion(): void
    {
        $ticket = 'cache-delete-failure';
        $key = CacheKey::get('TEMP_TOKEN', $ticket);
        Cache::put($key, MailLinkService::ticketPayload($this->makeUser(), null), 60);
        $store = new class extends \Illuminate\Cache\ArrayStore {
            public function forget($key): bool
            {
                return false;
            }
        };
        $store->put($key, Cache::get($key), 60);
        Cache::swap(new \Illuminate\Cache\Repository($store));

        $this->assertNull(app(MailLinkService::class)->handleTokenLogin($ticket));

        // F-TP-13-02: the failed delete must not silently consume the
        // ticket — its payload is still in the store, and once the
        // store can delete again the same ticket still redeems.
        $this->assertNotNull($store->get($key));
        $working = new \Illuminate\Cache\ArrayStore();
        $working->put($key, $store->get($key), 60);
        Cache::swap(new \Illuminate\Cache\Repository($working));
        $this->assertNotNull(app(MailLinkService::class)->handleTokenLogin($ticket));
    }

    public function test_quick_login_ticket_redeems_once_and_dies_with_its_session(): void
    {
        $user = $this->makeUser();
        $session = $user->createToken('device-a');
        $sessionId = (int) $session->accessToken->id;

        // Happy path: redeem once.
        $code = $this->quickLoginCode($user, $sessionId);
        $this->assertSame($user->id, (new MailLinkService())->handleTokenLogin($code));

        // One-time: the same code cannot be redeemed twice.
        $this->assertNull((new MailLinkService())->handleTokenLogin($code));

        // A fresh ticket bound to the session dies when the session is
        // revoked (the original TA-012 trigger: revoke first, redeem
        // after, inside the ticket's validity window).
        $code2 = $this->quickLoginCode($user->fresh(), $sessionId);
        // F-TP-13-03: revoke through the real AuthService revocation
        // entry (the same call the session-management surface uses),
        // not by deleting the token row directly.
        $this->assertTrue((new AuthService($user))->removeSession((string) $sessionId));
        $this->assertSame(0, $user->fresh()->tokens()->where('id', $sessionId)->count());
        $this->assertNull((new MailLinkService())->handleTokenLogin($code2));
    }

    public function test_ticket_dies_after_password_reset(): void
    {
        $user = $this->makeUser();
        $session = $user->createToken('device-b');
        $sessionId = (int) $session->accessToken->id;

        $code = $this->quickLoginCode($user, $sessionId);

        // User resets the password (email-code flow).
        // F-TP-13-05: per-test random code — no fixed one-time-code
        // literal is left in the repository.
        $emailCode = (string) random_int(100000, 999999);
        Cache::put(\App\Utils\CacheKey::get('EMAIL_VERIFY_CODE', $user->email), $emailCode, 300);
        [$success] = (new LoginService())->resetPassword($user->email, $emailCode, 'newpassword456');
        $this->assertTrue($success);

        // The pre-reset ticket must not rebuild a session.
        $this->assertNull((new MailLinkService())->handleTokenLogin($code));
        $this->assertSame(0, $user->fresh()->tokens()->count());
        $this->assertSame(1, (int) $user->fresh()->auth_version);
    }

    public function test_mail_link_ticket_dies_after_credential_rotation(): void
    {
        $user = $this->makeUser();

        // Issue a mail-link style ticket (no issuing session).
        $code = \App\Utils\Helper::guid();
        Cache::put(\App\Utils\CacheKey::get('TEMP_TOKEN', $code), MailLinkService::ticketPayload($user, null), 300);

        (new AuthService($user))->revokeAllSessionsAndBumpAuthVersion();

        $this->assertNull((new MailLinkService())->handleTokenLogin($code));
    }

    public function test_legacy_bare_id_ticket_is_never_honoured(): void
    {
        $user = $this->makeUser();

        // SB-TA-012 hard cut (GPT re-review ruling): pre-fix code
        // stored a bare user id as the ticket payload. Such a ticket
        // carries no auth version and no session binding, so it cannot
        // be proven to postdate the last credential rotation — it must
        // be refused outright, even inside its 300s lifetime, and the
        // user must request a fresh login link. (Batch 2 originally
        // tolerated these once as a transition measure; the re-review
        // rejected that tolerance.)
        $code = \App\Utils\Helper::guid();
        Cache::put(\App\Utils\CacheKey::get('TEMP_TOKEN', $code), (int) $user->id, 300);
        $this->assertNull((new MailLinkService())->handleTokenLogin($code));

        // String form of the bare id (cache backends that round-trip
        // scalars as strings) is refused the same way.
        $code2 = \App\Utils\Helper::guid();
        Cache::put(\App\Utils\CacheKey::get('TEMP_TOKEN', $code2), (string) $user->id, 300);
        $this->assertNull((new MailLinkService())->handleTokenLogin($code2));
    }

    // ---------------- TA-013 ----------------

    public function test_admin_password_change_revokes_target_tokens(): void
    {
        $admin = $this->makeUser(['is_admin' => 1, 'email' => 'ta-admin@example.com']);
        $target = $this->makeUser();
        $plain = $target->createToken('target-device')->plainTextToken;
        $this->assertNotNull(AuthService::findUserByBearerToken($plain));

        Sanctum::actingAs($admin);
        $response = $this->postJson($this->uriBySuffix('user/update'), [
            'id' => $target->id,
            'password' => 'brandnewpass1',
        ]);
        $response->assertOk();

        $fresh = $target->fresh();
        $this->assertSame(0, $fresh->tokens()->count());
        $this->assertSame(1, (int) $fresh->auth_version);
        $this->assertNull(AuthService::findUserByBearerToken($plain));
        $this->assertTrue(password_verify('brandnewpass1', $fresh->password));
    }

    // ---------------- TA-014 ----------------

    public function test_admin_ban_revokes_sessions_and_middleware_rejects_banned_admin(): void
    {
        $admin = $this->makeUser(['is_admin' => 1, 'email' => 'ta-admin2@example.com']);
        $targetAdmin = $this->makeUser(['is_admin' => 1]);
        $targetAdmin->createToken('target-admin-device');

        Sanctum::actingAs($admin);
        $response = $this->postJson($this->uriBySuffix('user/update'), [
            'id' => $targetAdmin->id,
            'banned' => true,
        ]);
        $response->assertOk();

        $fresh = $targetAdmin->fresh();
        $this->assertSame(1, (int) $fresh->banned);
        $this->assertSame(0, $fresh->tokens()->count());
        $this->assertSame(1, (int) $fresh->auth_version);

        // Even holding a (hypothetically surviving) session, a banned
        // admin is rejected by the Admin middleware.
        Sanctum::actingAs($fresh);
        $denied = $this->postJson($this->uriBySuffix('user/fetch'), []);
        $denied->assertStatus(403);
    }

    public function test_banned_admin_rejected_on_real_bearer_auth_chain(): void
    {
        // F-TP-13-04: a banned admin holding a live bearer token is
        // rejected through the real Sanctum auth chain (no actingAs).
        $bannedAdmin = $this->makeUser(['is_admin' => 1, 'banned' => 1]);
        $plain = $bannedAdmin->createToken('live-device')->plainTextToken;

        $denied = $this->withHeader('Authorization', 'Bearer ' . $plain)
            ->postJson($this->uriBySuffix('user/fetch'), []);
        $denied->assertStatus(403);
    }

    public function test_generate_auth_data_refuses_freshly_banned_user(): void
    {
        $user = $this->makeUser();
        $stale = User::findOrFail($user->id);

        // The ban lands after the caller loaded (and checked) its copy.
        DB::table('v2_user')->where('id', $user->id)->update(['banned' => 1]);

        // F-TP-13-01: the refusal must happen before any auth data is
        // generated — no new token may be minted as a side effect.
        $tokensBefore = $user->fresh()->tokens()->count();
        try {
            (new AuthService($stale))->generateAuthData((int) $stale->auth_version);
            $this->fail('generateAuthData must refuse a freshly banned user');
        } catch (\App\Exceptions\ApiException $e) {
            $this->assertSame(__('Your account has been suspended'), $e->getMessage());
        }
        $this->assertSame($tokensBefore, $user->fresh()->tokens()->count());
    }
}

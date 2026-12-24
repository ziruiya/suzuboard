<?php

namespace Tests\Feature\Sso;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * GLOBAL-ENTRY-20261221 (design §4, approach A): the same-origin SSO
 * relay POST /api/v1/user/sso/globalTicket.
 *
 * Contract under test:
 *  - the caller's own Authorization header is forwarded verbatim to
 *    browser-api's /auth/ticket, with target_origin taken from the
 *    server-side config constant - a target_origin smuggled into the
 *    request body must be ignored (open-redirect red line);
 *  - success answers {data: {redirect_url}} built from the ticket;
 *  - browser-api 401 maps to the panel's "login expired" wording,
 *    503 and transport failures map to "temporarily unavailable",
 *    other errors pass their message through at their own status;
 *  - failures never fabricate a redirect_url;
 *  - banned users and guests are stopped by the user middleware
 *    before any ticket call is made.
 */
class GlobalTicketTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/v1/user/sso/globalTicket';
    // Fixture endpoints only: a reserved example origin and a
    // non-production loopback port, injected via config in setUp so
    // the test never depends on (or records) deployment fingerprints.
    private const TICKET_BASE = 'http://127.0.0.1:18099';
    private const TICKET_URL = self::TICKET_BASE . '/auth/ticket';
    private const GLOBAL_ORIGIN = 'https://global.example.com';

    protected function setUp(): void
    {
        try {
            DB::purge();
            DB::disconnect();
        } catch (\Throwable $e) {
        }
        parent::setUp();
        config([
            'sso.browser_api_base' => self::TICKET_BASE,
            'sso.global_origin' => self::GLOBAL_ORIGIN,
        ]);
    }

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'sso-' . uniqid() . '@example.com',
            'password' => bcrypt('password'),
            'uuid' => '00000000-0000-0000-0000-0000000010' . random_int(10, 99),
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

    private function authHeaders(User $user): array
    {
        return ['Authorization' => 'Bearer ' . $user->createToken('sso-test')->plainTextToken];
    }

    public function test_success_returns_redirect_url_and_forwards_caller_credential(): void
    {
        Http::fake([
            self::TICKET_URL => Http::response([
                'ok' => true,
                'ticket' => 'TICKET-abc_123',
                'expires_in' => 60,
                // F-TP-21-01: the fake browser-api response deliberately
                // carries an attacker origin. The relay must ignore the
                // response-side origin entirely and build redirect_url
                // from the server-side constant only; if the implementation
                // ever trusted the response value, the assertion below
                // (redirect_url == GLOBAL_ORIGIN + ticket) would fail.
                'target_origin' => 'https://evil.example',
            ], 200),
        ]);
        $user = $this->makeUser();
        $headers = $this->authHeaders($user);

        // A target_origin in the client body must be ignored: the
        // relay only ever asks for the server-side constant.
        $this->postJson(self::ENDPOINT, ['target_origin' => 'https://evil.example'], $headers)
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.redirect_url', self::GLOBAL_ORIGIN . '/?ticket=TICKET-abc_123');

        Http::assertSent(function (ClientRequest $request) use ($headers) {
            return $request->url() === self::TICKET_URL
                && $request->method() === 'POST'
                && $request->header('Authorization') === [$headers['Authorization']]
                && $request->data()['target_origin'] === self::GLOBAL_ORIGIN;
        });
    }

    public function test_browser_api_401_maps_to_login_expired(): void
    {
        Http::fake([
            self::TICKET_URL => Http::response([
                'ok' => false,
                'error' => 'invalid_auth',
                'message' => '登录状态已失效，请重新登录',
            ], 401),
        ]);
        $user = $this->makeUser();

        $this->postJson(self::ENDPOINT, [], $this->authHeaders($user))
            ->assertStatus(401)
            ->assertJsonPath('status', 'fail')
            ->assertJsonPath('message', '账号信息已过期，请重新登录')
            ->assertJsonMissingPath('data.redirect_url');
    }

    public function test_browser_api_503_maps_to_unavailable(): void
    {
        Http::fake([
            self::TICKET_URL => Http::response([
                'ok' => false,
                'error' => 'store_unavailable',
                'message' => '票据服务暂时不可用，请稍后再试',
            ], 503),
        ]);
        $user = $this->makeUser();

        $this->postJson(self::ENDPOINT, [], $this->authHeaders($user))
            ->assertStatus(503)
            ->assertJsonPath('status', 'fail')
            ->assertJsonPath('message', '全球站暂时不可用，请稍后再试')
            ->assertJsonMissingPath('data.redirect_url');
    }

    public function test_browser_api_connection_failure_maps_to_unavailable(): void
    {
        Http::fake(function () {
            throw new ConnectionException('Connection refused');
        });
        $user = $this->makeUser();

        $this->postJson(self::ENDPOINT, [], $this->authHeaders($user))
            ->assertStatus(503)
            ->assertJsonPath('status', 'fail')
            ->assertJsonPath('message', '全球站暂时不可用，请稍后再试')
            ->assertJsonMissingPath('data.redirect_url');
    }

    public function test_browser_api_200_with_ok_false_never_fabricates_redirect(): void
    {
        // Malformed "success": HTTP 200 but ok=false. The relay must
        // not treat the transport status alone as success.
        Http::fake([
            self::TICKET_URL => Http::response([
                'ok' => false,
                'error' => 'ticket_rejected',
                'message' => '票据请求被拒绝',
            ], 200),
        ]);
        $user = $this->makeUser();

        $this->postJson(self::ENDPOINT, [], $this->authHeaders($user))
            ->assertStatus(500)
            ->assertJsonPath('status', 'fail')
            ->assertJsonMissingPath('data.redirect_url');
    }

    public function test_browser_api_200_without_ticket_never_fabricates_redirect(): void
    {
        // Malformed "success": ok=true but the ticket field is absent,
        // so there is nothing legitimate to build a redirect from.
        Http::fake([
            self::TICKET_URL => Http::response([
                'ok' => true,
                'expires_in' => 60,
            ], 200),
        ]);
        $user = $this->makeUser();

        $this->postJson(self::ENDPOINT, [], $this->authHeaders($user))
            ->assertStatus(500)
            ->assertJsonPath('status', 'fail')
            ->assertJsonMissingPath('data.redirect_url');
    }

    public function test_other_browser_api_error_passes_message_through(): void
    {
        Http::fake([
            self::TICKET_URL => Http::response([
                'ok' => false,
                'error' => 'bad_origin',
                'message' => '这个来源不在允许名单内，无法签发票据',
            ], 403),
        ]);
        $user = $this->makeUser();

        $this->postJson(self::ENDPOINT, [], $this->authHeaders($user))
            ->assertStatus(403)
            ->assertJsonPath('status', 'fail')
            ->assertJsonPath('message', '这个来源不在允许名单内，无法签发票据')
            ->assertJsonMissingPath('data.redirect_url');
    }

    public function test_banned_user_is_blocked_before_any_ticket_call(): void
    {
        Http::fake();
        $user = $this->makeUser(['banned' => 1]);

        $this->postJson(self::ENDPOINT, [], $this->authHeaders($user))
            ->assertStatus(403);

        Http::assertNothingSent();
    }

    public function test_guest_is_blocked_before_any_ticket_call(): void
    {
        Http::fake();

        $this->postJson(self::ENDPOINT, [])
            ->assertStatus(403);

        Http::assertNothingSent();
    }
}

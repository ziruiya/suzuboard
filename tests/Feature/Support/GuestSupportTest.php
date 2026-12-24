<?php

namespace Tests\Feature\Support;

use App\Exceptions\ApiException;
use App\Jobs\SendEmailJob;
use App\Models\GuestIdentity;
use App\Models\InviteCode;
use App\Models\Plan;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Services\GuestSupportService;
use App\Services\TicketService;
use App\Support\AuthCookie;
use App\Support\Setting;
use App\Utils\CacheKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Guest support channel (2026-12-18): unauthenticated visitors leave a
 * message via email-code proof; the conversation then rides the
 * ordinary ticket transport. See app/Services/GuestSupportService.php.
 */
class GuestSupportTest extends TestCase
{
    use RefreshDatabase;

    private string $guestEmail = 'visitor@example.test';
    private string $code = '847291';

    protected function setUp(): void
    {
        parent::setUp();
        // Same workaround as TicketSurfaceRemovalTest: Setting::flush()
        // hard-codes the redis cache store, absent in tests. The
        // forgetInstance mirrors LocalCaptchaFlowTest — without it a
        // stale Setting singleton keeps registration "unavailable".
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        app()->forgetInstance(Setting::class);
    }

    private function seedCode(string $email, string $code = '847291'): void
    {
        Cache::put(CacheKey::get('EMAIL_VERIFY_CODE', User::normalizeEmail($email)), $code, 300);
    }

    private function makeUser(array $attributes = []): User
    {
        return User::forceCreate($attributes + [
            'email' => Str::uuid() . '@example.test',
            'password' => bcrypt('test-password'),
            'uuid' => Str::uuid()->toString(),
            'token' => Str::random(32),
        ]);
    }

    private function guestCreate(string $email, string $message, string $code = '847291')
    {
        return $this->postJson('/api/v1/guest/support/create', [
            'email' => $email,
            'email_code' => $code,
            'message' => $message,
        ]);
    }

    // ---------- create ----------

    public function test_guest_create_full_chain(): void
    {
        $this->seedCode($this->guestEmail);

        $response = $this->guestCreate($this->guestEmail, '注册时一直报错，帮我看看');
        $response->assertJsonPath('status', 'success');
        $authData = $response->json('data.auth_data');
        $this->assertIsString($authData);
        $this->assertStringStartsWith('Bearer ', $authData);

        // Shadow account + marker, holding no entitlement.
        $user = User::byEmail($this->guestEmail)->first();
        $this->assertNotNull($user);
        $this->assertTrue(GuestIdentity::isGuest($user->id));
        $this->assertNull($user->plan_id);
        $this->assertSame(0, (int) $user->transfer_enable);
        $this->assertNull($user->group_id);
        $this->assertSame(0, (int) $user->speed_limit);

        // The conversation is an ordinary ticket with the fixed subject.
        $ticket = Ticket::where('user_id', $user->id)->first();
        $this->assertNotNull($ticket);
        $this->assertSame('游客咨询', $ticket->subject);
        $this->assertSame(0, (int) $ticket->status);
        $this->assertSame('注册时一直报错，帮我看看', TicketMessage::where('ticket_id', $ticket->id)->first()->message);

        // The issued credential really authenticates on the user ticket API.
        $fetch = $this->getJson('/api/v1/user/ticket/fetch', ['Authorization' => $authData]);
        $fetch->assertJsonPath('status', 'success');
        $this->assertSame($ticket->id, $fetch->json('data.0.id'));

        // The code was consumed.
        $this->assertNull(Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $this->guestEmail)));
    }

    // ---------- DB-02 R-2: guest issuance also attaches AuthCookie ----------

    public function test_guest_create_and_access_attach_auth_cookies(): void
    {
        $cookieValue = function ($response, string $name) {
            foreach ($response->headers->getCookies() as $cookie) {
                if ($cookie->getName() === $name) {
                    return $cookie->getValue();
                }
            }
            return null;
        };

        $this->seedCode($this->guestEmail);
        $create = $this->guestCreate($this->guestEmail, '需要帮助');
        $create->assertJsonPath('status', 'success');
        $raw = AuthCookie::rawTokenFromAuthData($create->json('data'));
        $this->assertNotEmpty($raw);
        $this->assertSame($raw, $cookieValue($create, AuthCookie::TOKEN_COOKIE));
        $this->assertSame(
            AuthCookie::sessionFingerprint($raw),
            $cookieValue($create, AuthCookie::SESSION_COOKIE)
        );
        foreach ($create->headers->getCookies() as $cookie) {
            if ($cookie->getName() === AuthCookie::TOKEN_COOKIE) {
                $this->assertTrue($cookie->isHttpOnly(), 'guest token cookie must be httpOnly');
            }
        }

        $this->seedCode($this->guestEmail);
        $access = $this->postJson('/api/v1/guest/support/access', [
            'email' => $this->guestEmail,
            'email_code' => $this->code,
        ]);
        $access->assertJsonPath('status', 'success');
        $raw2 = AuthCookie::rawTokenFromAuthData($access->json('data'));
        $this->assertNotEmpty($raw2);
        $this->assertSame($raw2, $cookieValue($access, AuthCookie::TOKEN_COOKIE));
        $this->assertSame(
            AuthCookie::sessionFingerprint($raw2),
            $cookieValue($access, AuthCookie::SESSION_COOKIE)
        );
    }

    public function test_guest_create_with_wrong_code_fails_and_burns_after_five_attempts(): void
    {
        $this->seedCode($this->guestEmail);

        for ($i = 0; $i < 5; $i++) {
            $this->guestCreate($this->guestEmail, 'hi', '000000')
                ->assertJsonPath('status', 'fail');
        }
        $this->assertSame(0, Ticket::count());
        $this->assertSame(0, GuestIdentity::count());

        // The code is burned: even the correct code is now refused.
        $this->guestCreate($this->guestEmail, 'hi', $this->code)
            ->assertJsonPath('status', 'fail');
        $this->assertSame(0, Ticket::count());
    }

    public function test_guest_create_refuses_registered_email(): void
    {
        $this->makeUser(['email' => 'member@example.test']);
        $this->seedCode('member@example.test');

        $this->guestCreate('member@example.test', '我忘记密码了')
            ->assertJsonPath('status', 'fail');

        $this->assertSame(0, Ticket::count());
        $this->assertSame(0, GuestIdentity::count());
    }

    public function test_guest_second_message_appends_to_open_ticket(): void
    {
        $this->seedCode($this->guestEmail);
        $this->guestCreate($this->guestEmail, '第一条')->assertJsonPath('status', 'success');

        $this->seedCode($this->guestEmail);
        $this->guestCreate($this->guestEmail, '补充一条')->assertJsonPath('status', 'success');

        $this->assertSame(1, Ticket::count());
        $this->assertSame(2, TicketMessage::count());
    }

    public function test_guest_message_length_is_capped(): void
    {
        $this->seedCode($this->guestEmail);
        // FormRequest validation answers with the platform-standard
        // HTTP 422 validation envelope (same as every other request
        // class in this API), not the status envelope.
        $this->guestCreate($this->guestEmail, str_repeat('a', 2001))
            ->assertStatus(422);
        $this->assertSame(0, Ticket::count());
    }

    // ---------- access (returning guest) ----------

    public function test_guest_access_reissues_credentials(): void
    {
        $this->seedCode($this->guestEmail);
        $firstAuth = $this->guestCreate($this->guestEmail, '你好')
            ->assertJsonPath('status', 'success')
            ->json('data.auth_data');
        $this->assertStringStartsWith('Bearer ', (string) $firstAuth);

        $this->seedCode($this->guestEmail, '519384');
        $response = $this->postJson('/api/v1/guest/support/access', [
            'email' => $this->guestEmail,
            'email_code' => '519384',
        ]);
        $response->assertJsonPath('status', 'success');
        $secondAuth = (string) $response->json('data.auth_data');
        $this->assertStringStartsWith('Bearer ', $secondAuth);

        // Reissue mints a fresh credential, not the same string again.
        $this->assertNotSame($firstAuth, $secondAuth);

        // The reissue does not revoke the earlier credential: both
        // authenticate against the guest's own ticket list (each is an
        // independent Sanctum token from generateAuthData).
        $ticketId = Ticket::where('user_id', User::byEmail($this->guestEmail)->first()->id)->first()->id;
        foreach ([$firstAuth, $secondAuth] as $authData) {
            $fetch = $this->getJson('/api/v1/user/ticket/fetch', ['Authorization' => $authData]);
            $fetch->assertJsonPath('status', 'success');
            $this->assertSame($ticketId, $fetch->json('data.0.id'));
        }
    }

    public function test_guest_access_refuses_registered_and_unknown_emails(): void
    {
        $this->makeUser(['email' => 'member2@example.test']);
        $this->seedCode('member2@example.test');
        $this->postJson('/api/v1/guest/support/access', [
            'email' => 'member2@example.test', 'email_code' => $this->code,
        ])->assertJsonPath('status', 'fail');

        $this->seedCode('nobody@example.test');
        $this->postJson('/api/v1/guest/support/access', [
            'email' => 'nobody@example.test', 'email_code' => $this->code,
        ])->assertJsonPath('status', 'fail');
    }

    public function test_guest_endpoints_are_ip_rate_limited(): void
    {
        $this->seedCode($this->guestEmail);
        $last = null;
        for ($i = 0; $i < 21; $i++) {
            $last = $this->postJson('/api/v1/guest/support/access', [
                'email' => $this->guestEmail, 'email_code' => '000000',
            ]);
        }
        $last->assertJsonPath('status', 'fail');
        $this->assertStringContainsString('Too many requests', (string) $last->json('message'));
        // The refusal is a real HTTP 429, not a 200 envelope carrying
        // a rate-limit-flavoured message.
        $last->assertStatus(429);
    }

    public function test_guest_create_endpoint_is_ip_rate_limited_too(): void
    {
        // The create endpoint shares the same per-IP budget as access
        // (SupportController::IP_ATTEMPT_LIMIT, create + access
        // combined): burning the budget on create attempts alone must
        // trip the limiter there as well.
        $last = null;
        for ($i = 0; $i < 21; $i++) {
            $last = $this->guestCreate($this->guestEmail, 'hi', '000000');
        }
        $last->assertJsonPath('status', 'fail');
        $last->assertStatus(429);
        $this->assertStringContainsString('Too many requests', (string) $last->json('message'));
        $this->assertSame(0, Ticket::count());
    }

    // ---------- isolation from other users ----------

    public function test_guest_credential_cannot_read_another_users_ticket(): void
    {
        $other = $this->makeUser();
        $ticketService = new TicketService();
        $foreign = $ticketService->createTicket($other->id, '在线咨询', 0, '别人的工单');

        $this->seedCode($this->guestEmail);
        $authData = $this->guestCreate($this->guestEmail, '我的问题')->json('data.auth_data');

        $this->getJson('/api/v1/user/ticket/fetch?id=' . $foreign->id, ['Authorization' => $authData])
            ->assertJsonPath('status', 'fail');
    }

    public function test_guest_credential_cannot_reply_to_another_users_ticket(): void
    {
        $other = $this->makeUser();
        $ticketService = new TicketService();
        $foreign = $ticketService->createTicket($other->id, '在线咨询', 0, '别人的工单');

        $this->seedCode($this->guestEmail);
        $authData = $this->guestCreate($this->guestEmail, '我的问题')->json('data.auth_data');

        // The write path is fenced the same way as the read path: a
        // guest credential must not be able to append to a ticket it
        // does not own.
        $this->postJson('/api/v1/user/ticket/reply', [
            'id' => $foreign->id, 'message' => '越权回复',
        ], ['Authorization' => $authData])->assertJsonPath('status', 'fail');

        $this->assertSame(1, TicketMessage::where('ticket_id', $foreign->id)->count());
    }

    // ---------- doorbell on staff reply ----------

    public function test_admin_reply_to_guest_ticket_sends_one_doorbell_email(): void
    {
        Queue::fake();
        $admin = $this->makeUser(['is_admin' => 1]);

        $this->seedCode($this->guestEmail);
        $this->guestCreate($this->guestEmail, '需要帮助')->assertJsonPath('status', 'success');
        $ticket = Ticket::first();

        $service = new TicketService();
        $service->replyByAdmin($ticket->id, '已经帮您处理了', $admin->id);
        $service->replyByAdmin($ticket->id, '还有别的需要吗', $admin->id);

        // Two replies, one doorbell (1/hour throttle), notify template,
        // addressed to the guest, and the params carry no reply body.
        Queue::assertPushed(SendEmailJob::class, 1);
        Queue::assertPushed(SendEmailJob::class, function ($job) {
            $ref = new \ReflectionProperty($job, 'params');
            $ref->setAccessible(true);
            $params = $ref->getValue($job);
            return $params['email'] === $this->guestEmail
                && $params['template_name'] === 'notify'
                && !str_contains($params['template_value']['content'], '已经帮您处理了');
        });
    }

    public function test_admin_reply_to_regular_ticket_sends_no_doorbell(): void
    {
        Queue::fake();
        $admin = $this->makeUser(['is_admin' => 1]);
        $member = $this->makeUser();
        $ticket = (new TicketService())->createTicket($member->id, '在线咨询', 0, '你好');

        (new TicketService())->replyByAdmin($ticket->id, '回复', $admin->id);

        Queue::assertNotPushed(SendEmailJob::class);
    }

    // ---------- registration conversion ----------

    public function test_guest_email_converts_on_register_with_valid_code(): void
    {
        $this->seedCode($this->guestEmail);
        $this->guestCreate($this->guestEmail, '先问问')->assertJsonPath('status', 'success');
        $guest = User::byEmail($this->guestEmail)->first();
        $ticketId = Ticket::where('user_id', $guest->id)->first()->id;

        // email_verify is OFF (default): conversion must still demand a code.
        $this->seedCode($this->guestEmail, '384716');
        $response = $this->postJson('/api/v1/passport/auth/register', [
            'email' => $this->guestEmail,
            'password' => 'my-new-password',
            'email_code' => '384716',
        ]);
        $response->assertJsonPath('status', 'success');

        $user = User::byEmail($this->guestEmail)->first();
        $this->assertSame($guest->id, $user->id);
        $this->assertTrue(Hash::check('my-new-password', $user->password));
        $this->assertFalse(GuestIdentity::isGuest($user->id));
        // History survives conversion.
        $this->assertSame($ticketId, Ticket::where('user_id', $user->id)->first()->id);
    }

    public function test_guest_email_register_without_code_is_refused(): void
    {
        $this->seedCode($this->guestEmail);
        $this->guestCreate($this->guestEmail, '先问问')->assertJsonPath('status', 'success');

        $this->postJson('/api/v1/passport/auth/register', [
            'email' => $this->guestEmail,
            'password' => 'my-new-password',
        ])->assertJsonPath('status', 'fail');

        $this->assertTrue(GuestIdentity::isGuest(User::byEmail($this->guestEmail)->first()->id));
    }

    // ---------- the send-code front door stays captcha-gated ----------

    public function test_send_email_verify_rejects_failed_turnstile(): void
    {
        Queue::fake();
        admin_setting([
            'captcha_enable' => 1,
            'captcha_type' => 'turnstile',
            'turnstile_secret_key' => 'test-secret',
        ]);
        Http::fake([
            'challenges.cloudflare.com/*' => Http::response(['success' => false], 200),
        ]);

        $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => $this->guestEmail,
            'turnstile_token' => 'bad-token',
        ])->assertJsonPath('status', 'fail');

        Queue::assertNotPushed(SendEmailJob::class);
    }

    // ---------- logged-in flow: zero regression spot checks ----------

    public function test_logged_in_ticket_flow_is_unchanged(): void
    {
        $member = $this->makeUser();
        Sanctum::actingAs($member);

        $this->postJson('/api/v1/user/ticket/save', [
            'subject' => '在线咨询', 'level' => 0, 'message' => '登录用户的问题',
        ])->assertJsonPath('status', 'success');

        $ticket = Ticket::where('user_id', $member->id)->first();
        $this->assertNotNull($ticket);

        $this->postJson('/api/v1/user/ticket/reply', [
            'id' => $ticket->id, 'message' => '补充说明',
        ])->assertJsonPath('status', 'success');

        $fetch = $this->getJson('/api/v1/user/ticket/fetch?id=' . $ticket->id);
        $fetch->assertJsonPath('status', 'success');
        $this->assertCount(2, $fetch->json('data.message'));
    }

    // ---------- invite codes: guests are messaging-only (P1-1) ----------

    public function test_guest_cannot_create_invite_code_until_converted(): void
    {
        $this->seedCode($this->guestEmail);
        $authData = $this->guestCreate($this->guestEmail, '帮我看看')->json('data.auth_data');
        $guest = User::byEmail($this->guestEmail)->first();

        // While the guest marker exists, invite/save refuses: a guest
        // minting its own code would defeat invite_force registration.
        $this->getJson('/api/v1/user/invite/save', ['Authorization' => $authData])
            ->assertJsonPath('status', 'fail');
        $this->assertSame(0, InviteCode::where('user_id', $guest->id)->count());

        // Conversion removes the marker; the same account, using the
        // same credential, invites normally again.
        $this->seedCode($this->guestEmail, '384716');
        $this->postJson('/api/v1/passport/auth/register', [
            'email' => $this->guestEmail,
            'password' => 'my-new-password',
            'email_code' => '384716',
        ])->assertJsonPath('status', 'success');
        $this->assertFalse(GuestIdentity::isGuest($guest->id));

        $this->getJson('/api/v1/user/invite/save', ['Authorization' => $authData])
            ->assertJsonPath('status', 'success');
        $this->assertSame(1, InviteCode::where('user_id', $guest->id)->count());

        // A regular member was never affected.
        $member = $this->makeUser();
        Sanctum::actingAs($member);
        $this->getJson('/api/v1/user/invite/save')->assertJsonPath('status', 'success');
        $this->assertSame(1, InviteCode::where('user_id', $member->id)->count());
    }

    // ---------- code-attempt counter poisoning (P2-1) ----------

    public function test_attempts_without_a_live_code_do_not_lock_out_a_later_code(): void
    {
        // No code was ever issued for this address: hammering create
        // must not bank attempts against a code that does not exist.
        for ($i = 0; $i < 6; $i++) {
            $this->guestCreate($this->guestEmail, 'hi', '000000')
                ->assertJsonPath('status', 'fail');
        }
        $this->assertSame(0, Ticket::count());

        // The mailbox holder then requests a real code and passes on
        // the first attempt.
        $this->seedCode($this->guestEmail);
        $this->guestCreate($this->guestEmail, '现在能用了')
            ->assertJsonPath('status', 'success');
        $this->assertSame(1, Ticket::count());
    }

    public function test_fresh_code_after_burn_starts_with_a_clean_counter(): void
    {
        $this->seedCode($this->guestEmail, '620475');
        for ($i = 0; $i < 5; $i++) {
            $this->guestCreate($this->guestEmail, 'hi', '000000')
                ->assertJsonPath('status', 'fail');
        }

        // The old code is burned; its replacement is a new instance
        // with its own counter, so the correct new code passes at once.
        $this->seedCode($this->guestEmail, '384716');
        $this->guestCreate($this->guestEmail, '重发后能用', '384716')
            ->assertJsonPath('status', 'success');
        $this->assertSame(1, Ticket::count());
    }

    // ---------- try-out entitlement is stripped in full (P2-2) ----------

    public function test_guest_create_strips_full_tryout_entitlement(): void
    {
        $plan = Plan::forceCreate([
            'name' => '试用套餐',
            'group_id' => 3,
            'speed_limit' => 50,
            'transfer_enable' => 100,
        ]);
        admin_setting(['try_out_plan_id' => $plan->id, 'try_out_hour' => 2]);

        $this->seedCode($this->guestEmail);
        $this->guestCreate($this->guestEmail, '试用剥离核查')
            ->assertJsonPath('status', 'success');

        // setTryOutPlan writes five fields; all five must be gone, so
        // the guest identity holds no entitlement of any kind.
        $user = User::byEmail($this->guestEmail)->first();
        $this->assertNull($user->plan_id);
        $this->assertSame(0, (int) $user->transfer_enable);
        $this->assertNull($user->expired_at);
        $this->assertNull($user->group_id);
        $this->assertSame(0, (int) $user->speed_limit);
    }

    // ---------- must_wait_reply binds the create-append path too (P2-3) ----------

    public function test_guest_append_via_create_respects_must_wait_reply(): void
    {
        Queue::fake();
        admin_setting(['ticket_must_wait_reply' => 1]);

        $this->seedCode($this->guestEmail);
        $this->guestCreate($this->guestEmail, '第一条')->assertJsonPath('status', 'success');

        // The last word on the open ticket is the guest's own: a
        // second create (fresh code, append path) must wait for staff,
        // exactly like the widget reply endpoint.
        $this->seedCode($this->guestEmail, '384716');
        $this->guestCreate($this->guestEmail, '追问', '384716')
            ->assertJsonPath('status', 'fail');
        $this->assertSame(1, TicketMessage::count());

        // A staff reply hands the floor back; appending works again.
        $admin = $this->makeUser(['is_admin' => 1]);
        (new TicketService())->replyByAdmin(Ticket::first()->id, '已经帮您处理了', $admin->id);
        $this->seedCode($this->guestEmail, '975208');
        $this->guestCreate($this->guestEmail, '收到，谢谢', '975208')
            ->assertJsonPath('status', 'success');
        $this->assertSame(3, TicketMessage::count());
    }

    // ---------- F-P-21-10: atomic attempt counting ----------

    private function attemptsKeyFor(string $email, string $code): string
    {
        // Mirrors GuestSupportService::codeAttemptsKey (private).
        return CacheKey::get('GUEST_SUPPORT_CODE_ATTEMPTS', $email . ':' . hash('sha256', $code));
    }

    public function test_verify_email_code_counts_each_failure_and_burns_code_at_limit(): void
    {
        $this->seedCode($this->guestEmail, $this->code);
        $service = app(GuestSupportService::class);
        $attemptsKey = $this->attemptsKeyFor($this->guestEmail, $this->code);

        for ($i = 1; $i < GuestSupportService::MAX_CODE_ATTEMPTS; $i++) {
            try {
                $service->verifyEmailCode($this->guestEmail, '000000');
                $this->fail('A wrong code must be rejected');
            } catch (ApiException) {
            }
            $this->assertSame($i, (int) Cache::get($attemptsKey, 0));
            // Not yet burned: the live code entry survives.
            $this->assertNotNull(Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $this->guestEmail)));
        }

        try {
            $service->verifyEmailCode($this->guestEmail, '000000');
            $this->fail('A wrong code must be rejected');
        } catch (ApiException) {
        }
        $this->assertSame(GuestSupportService::MAX_CODE_ATTEMPTS, (int) Cache::get($attemptsKey, 0));
        // The 5th failure burns the code: even the correct code now fails.
        $this->assertNull(Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $this->guestEmail)));
        $this->expectException(ApiException::class);
        $service->verifyEmailCode($this->guestEmail, $this->code);
    }

    public function test_verify_email_code_never_writes_counter_via_read_modify_write_put(): void
    {
        // The race in F-P-21-10 (two parallel guesses reading the same
        // counter and overwriting each other) cannot be interleaved on
        // this single-threaded array store, so this test pins the
        // mechanism that removes it: the attempts counter may only be
        // seeded (put of 0 via Cache::add) and bumped through the
        // store's atomic increment - never written by a put() carrying
        // a value the caller computed from a prior get().
        $store = new class extends \Illuminate\Cache\ArrayStore {
            /** @var array<int, array{0: string, 1: mixed}> */
            public array $puts = [];

            public function put($key, $value, $seconds): bool
            {
                $this->puts[] = [(string) $key, $value];
                return parent::put($key, $value, $seconds);
            }
        };
        Cache::swap(new \Illuminate\Cache\Repository($store));
        $this->seedCode($this->guestEmail, $this->code);
        $attemptsKey = $this->attemptsKeyFor($this->guestEmail, $this->code);

        try {
            app(GuestSupportService::class)->verifyEmailCode($this->guestEmail, '000000');
            $this->fail('A wrong code must be rejected');
        } catch (ApiException) {
        }

        $this->assertSame(1, (int) Cache::get($attemptsKey, 0));
        foreach ($store->puts as [$key, $value]) {
            if ($key === $attemptsKey) {
                $this->assertSame(0, (int) $value, 'counter must be seeded at 0, never put() with a computed count');
            }
        }
    }
}

<?php

namespace Tests\Feature\Subscribe;

use App\Jobs\SendEmailJob;
use App\Models\TokenSecurityEvent;
use App\Models\User;
use App\Services\SubscriptionTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * subtoken-grace V1.0 (frozen spec 2026-11-29, R-01~R-21 / M-01~M-04).
 * Covers: dual-mode reset semantics, one-generation prev (R-09), the C-1
 * only prev match (R-05), strict expiry boundary (R-19), indistinguishable
 * invalid responses (R-21), self-service revocation (R-10), admin/bulk
 * zero-grace (R-01), audit + aggregate retention mechanics (R-16~R-20),
 * credential-free mail notification (R-13), and R-15 item 1 (prev pulls
 * render the CURRENT credentials, never a historical snapshot, R-07).
 */
class SubtokenGraceTest extends TestCase
{
    use RefreshDatabase;

    private string $tokenA;
    private string $uuidA;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->tokenA = bin2hex(random_bytes(16));
        $this->uuidA = (string) Str::uuid();
        // One visible VMESS node so subscription documents actually render
        // per-user credentials (a nodeless document contains no uuid at all,
        // which would make the R-07 assertions below vacuous; VMESS because
        // the Clash builder does not render VLESS nodes).
        $plan = \App\Models\Plan::create([
            'name' => 'Grace test plan', 'group_id' => 1, 'transfer_enable' => 1024,
            'reset_traffic_method' => \App\Models\Plan::RESET_TRAFFIC_MONTHLY,
        ]);
        \App\Models\Server::withoutEvents(fn () => \App\Models\Server::create([
            'name' => 'grace-node',
            'type' => \App\Models\Server::TYPE_VMESS,
            'host' => 'node.example.test',
            'port' => '443',
            'server_port' => 443,
            'group_ids' => ['1'],
            'enabled' => true,
            'show' => true,
            'rate' => 1,
        ]));
        $this->user = User::forceCreate([
            'email' => 'grace@example.test',
            'password' => bcrypt('password'),
            'uuid' => $this->uuidA,
            'token' => $this->tokenA,
            'plan_id' => $plan->id,
            'group_id' => 1,
            'balance' => 0, 'commission_balance' => 0,
            'transfer_enable' => 1024 * 1024 * 1024,
            'u' => 0, 'd' => 0, 'banned' => 0, 'is_admin' => 0, 'is_staff' => 0,
            'expired_at' => time() + 30 * 86400,
            'remind_expire' => 1, 'remind_traffic' => 1,
            'created_at' => time(), 'updated_at' => time(),
        ]);
    }

    public function test_fixture_credentials_are_generated_not_patterned_literals(): void
    {
        $this->assertNotSame('11111111222222223333333344444444', $this->tokenA);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $this->tokenA);
        $this->assertNotSame('11111111-2222-4333-8444-555555555555', $this->uuidA);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $this->uuidA);
        $this->assertSame($this->tokenA, $this->user->token);
        $this->assertSame($this->uuidA, $this->user->uuid);
    }

    private function subscribeWith(string $token)
    {
        return $this->get(route('client.subscribe', ['token' => $token]) . '?flag=clash');
    }

    private function service(): SubscriptionTokenService
    {
        return app(SubscriptionTokenService::class);
    }

    public function test_secure_reset_is_the_default_and_kills_old_token_immediately(): void
    {
        Sanctum::actingAs($this->user);
        $response = $this->postJson('/api/v1/user/resetSecurity', ['password' => 'password']);
        $response->assertOk();

        $fresh = $this->user->fresh();
        $this->assertNotSame($this->tokenA, $fresh->token);
        $this->assertNotSame($this->uuidA, $fresh->uuid);
        // Credential strength, pinned by shape: the rotated token is a
        // 32-char lowercase hex string (Helper::guid md5 form) and the
        // uuid a version-4 UUID — a short or predictable sequence would
        // fail these even though it differs from the old value.
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $fresh->token);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $fresh->uuid);
        $this->assertNull($fresh->prev_token_hash);
        $this->assertNull($fresh->prev_token_expires_at);

        $this->subscribeWith($this->tokenA)->assertStatus(403);
        $this->subscribeWith($fresh->token)->assertOk();

        $event = TokenSecurityEvent::where('user_id', $this->user->id)->latest('id')->first();
        $this->assertSame('reset_secure', $event->event_type);
        $this->assertSame('secure', $event->mode);
        Bus::assertDispatched(SendEmailJob::class);
    }

    public function test_grace_reset_keeps_old_token_pulling_current_config_for_seven_days(): void
    {
        Sanctum::actingAs($this->user);
        $this->postJson('/api/v1/user/resetSecurity?mode=grace', ['password' => 'password'])->assertOk();

        $fresh = $this->user->fresh();
        $this->assertSame(hash('sha256', $this->tokenA), $fresh->prev_token_hash);
        // DB-06 golden: the frozen spec is seven days (604800s); pin the
        // literal instead of the service's own GRACE_SECONDS constant.
        $this->assertGreaterThan(time() + 604800 - 120, $fresh->prev_token_expires_at);
        $this->assertLessThanOrEqual(time() + 604800, $fresh->prev_token_expires_at);

        // R-07/R-15(1): the prev pull renders the CURRENT uuid, never the old one.
        $viaPrev = $this->subscribeWith($this->tokenA);
        $viaPrev->assertOk();
        $this->assertStringContainsString($fresh->uuid, $viaPrev->getContent());
        $this->assertStringNotContainsString($this->uuidA, $viaPrev->getContent());

        // Identical document to a current-token pull (same current state).
        $viaCurrent = $this->subscribeWith($fresh->token);
        $viaCurrent->assertOk();
        $this->assertSame($viaCurrent->getContent(), $viaPrev->getContent());

        // R-16: the successful prev pull landed in the daily aggregate.
        $stat = DB::table('suzu_prev_token_pull_stats')
            ->where('user_id', $this->user->id)->where('stat_date', gmdate('Y-m-d'))->first();
        $this->assertNotNull($stat);
        $this->assertGreaterThanOrEqual(1, (int) $stat->pull_count);

        $event = TokenSecurityEvent::where('user_id', $this->user->id)->latest('id')->first();
        $this->assertSame('reset_grace', $event->event_type);
        $this->assertSame($fresh->prev_token_expires_at, $event->prev_expires_at);
    }

    public function test_second_grace_migration_kills_the_older_generation_immediately(): void
    {
        $first = $this->service()->resetForUser($this->user, 'grace');
        $tokenB = $first->token;
        $second = $this->service()->resetForUser($first, 'grace');

        $this->assertSame(hash('sha256', $tokenB), $second->prev_token_hash);
        // Generation A died the instant B->C happened (R-09).
        $this->subscribeWith($this->tokenA)->assertStatus(403);
        $this->subscribeWith($tokenB)->assertOk();
        $this->subscribeWith($second->token)->assertOk();
    }

    public function test_secure_reset_after_grace_clears_prev(): void
    {
        $first = $this->service()->resetForUser($this->user, 'grace');
        $this->service()->resetForUser($first, 'secure');

        $fresh = $this->user->fresh();
        $this->assertNull($fresh->prev_token_hash);
        $this->subscribeWith($this->tokenA)->assertStatus(403);
    }

    public function test_prev_expiry_boundary_is_exclusive_and_response_indistinguishable(): void
    {
        $first = $this->service()->resetForUser($this->user, 'grace');

        // Exactly at the deadline the prev is already dead (R-19).
        $first->prev_token_expires_at = time();
        $first->save();
        $expired = $this->subscribeWith($this->tokenA);
        $expired->assertStatus(403);

        // An expired prev and a never-existing token answer identically (R-21).
        $unknown = $this->subscribeWith('99999999888888887777777766666666');
        $unknown->assertStatus(403);
        $this->assertSame($unknown->getContent(), $expired->getContent());

        // One minute of grace left: alive again.
        $first->prev_token_expires_at = time() + 60;
        $first->save();
        $this->subscribeWith($this->tokenA)->assertOk();
    }

    public function test_revoke_prev_token_endpoint_is_idempotent_and_keeps_current(): void
    {
        $first = $this->service()->resetForUser($this->user, 'grace');
        Sanctum::actingAs($first);

        $this->postJson('/api/v1/user/revokePrevToken')
            ->assertOk()->assertJsonPath('data.revoked', true);
        $this->subscribeWith($this->tokenA)->assertStatus(403);
        $this->subscribeWith($first->token)->assertOk();
        $this->assertSame($first->uuid, $this->user->fresh()->uuid);

        $this->postJson('/api/v1/user/revokePrevToken')
            ->assertOk()->assertJsonPath('data.revoked', false);

        $this->assertSame(1, TokenSecurityEvent::where('user_id', $this->user->id)
            ->where('event_type', 'prev_revoked')->count());
    }

    public function test_admin_and_bulk_resets_grant_zero_grace(): void
    {
        $first = $this->service()->resetForUser($this->user, 'grace');
        $this->assertNotNull($first->prev_token_hash);

        $admin = $this->service()->resetForAdmin($first, 1);
        $this->assertNull($admin->prev_token_hash);
        $this->subscribeWith($this->tokenA)->assertStatus(403);
        $this->assertSame('reset_admin', TokenSecurityEvent::where('user_id', $this->user->id)
            ->latest('id')->first()->event_type);

        $graceAgain = $this->service()->resetForUser($admin, 'grace');
        $prevOfBulk = $graceAgain->prev_token_hash;
        $this->service()->resetForBulk($graceAgain);
        $this->assertNull($this->user->fresh()->prev_token_hash);
        $this->subscribeWith($prevOfBulk)->assertStatus(403);
        $this->assertSame('reset_bulk', TokenSecurityEvent::where('user_id', $this->user->id)
            ->latest('id')->first()->event_type);
    }

    public function test_get_subscribe_exposes_grace_state_but_never_the_prev_token(): void
    {
        $first = $this->service()->resetForUser($this->user, 'grace');
        Sanctum::actingAs($first);

        $response = $this->getJson('/api/v1/user/getSubscribe');
        $response->assertOk();
        $response->assertJsonPath('data.token_grace.active', true);
        $this->assertSame($first->prev_token_expires_at, $response->json('data.token_grace.expires_at'));
        $this->assertGreaterThan(0, $response->json('data.token_grace.seconds_left'));
        // The prev credential appears nowhere in the payload (R-11/C-3).
        $this->assertStringNotContainsString($this->tokenA, $response->getContent());
    }

    public function test_prev_token_never_matches_the_telegram_bind_lookup(): void
    {
        // DB-06: exercise the real attack path — the Telegram plugin's
        // handleBindCommand entry (plugins-core/Telegram) — instead of
        // re-running the lookup query it is assumed to use. The prev
        // token must not bind; the current token must (control).
        require_once __DIR__ . '/../../../plugins-core/Telegram/Plugin.php';
        $this->service()->resetForUser($this->user, 'grace');
        $captured = [];
        $service = $this->createMock(\App\Services\TelegramService::class);
        $service->method('sendMessage')->willReturnCallback(function ($chatId, $text) use (&$captured) {
            $captured[] = $text;
        });
        $plugin = new \Plugin\Telegram\Plugin('Telegram');
        $prop = new \ReflectionProperty(\Plugin\Telegram\Plugin::class, 'telegramService');
        $prop->setAccessible(true);
        $prop->setValue($plugin, $service);
        $bindMsg = fn (string $token) => (object) [
            'command' => '/bind',
            'args' => ['https://example.test/subscribe?token=' . $token],
            'chat_id' => 424242001, 'message_id' => 1, 'message_type' => 'message',
            'text' => '/bind', 'is_private' => true,
        ];
        $plugin->handleBindCommand($bindMsg($this->tokenA)); // prev token
        $this->assertNull($this->user->fresh()->telegram_id, 'prev token must not bind via the real plugin entry');
        $this->assertNotContains('绑定成功', $captured);
        // F-G-01-45 (merged flow): the prev token must not even create
        // a pending bind request - the lookup itself must not match.
        $this->assertSame(0, \App\Models\TelegramBindRequest::where('user_id', $this->user->id)->count(),
            'prev token must not create a pending bind request');
        $plugin->handleBindCommand($bindMsg($this->user->fresh()->token)); // current token (control)
        // F-G-01-45: /bind now only creates a PENDING confirmation;
        // the binding takes effect when the owner approves on-site.
        $this->assertNull($this->user->fresh()->telegram_id, 'bind must not take effect before on-site approval');
        $pending = \App\Models\TelegramBindRequest::where('user_id', $this->user->id)
            ->where('status', \App\Models\TelegramBindRequest::STATUS_PENDING)->first();
        $this->assertNotNull($pending, 'current token must create a pending bind request');
        $this->assertSame('424242001', (string) $pending->telegram_chat_id);
        Sanctum::actingAs($this->user->fresh());
        $this->postJson('/api/v1/user/telegram/bind/approve', ['id' => $pending->id])->assertOk();
        $this->assertSame(424242001, (int) $this->user->fresh()->telegram_id);
    }

    public function test_prev_pulls_have_no_private_rate_bucket_and_anomaly_is_observation_only(): void
    {
        // SG-02 (GPT review round 1): prev pulls must receive exactly the
        // current token's treatment — no private per-minute bucket, no
        // extra 403. High-frequency prev pulls all succeed; the anomaly
        // hook only audits (at most one event per user per day).
        Sanctum::actingAs($this->user);
        $this->postJson('/api/v1/user/resetSecurity?mode=grace', ['password' => 'password'])->assertOk();
        for ($i = 0; $i < 130; $i++) {
            $this->subscribeWith($this->tokenA)->assertOk();
        }
        $this->assertSame(130, (int) DB::table('suzu_prev_token_pull_stats')
            ->where('user_id', $this->user->id)->sum('pull_count'));
        $this->assertSame(1, TokenSecurityEvent::where('user_id', $this->user->id)
            ->where('event_type', 'prev_pull_anomaly')->count());
    }

    public function test_cleanup_rolls_back_the_clear_when_the_audit_write_fails(): void
    {
        \Tests\DatabaseIsolation::verify(app('db')->connection());
        // SG-04-R1: clear + audit event commit in one transaction. If the
        // event write fails, the expired prev must NOT be silently cleared.
        $first = $this->service()->resetForUser($this->user, 'grace');
        $first->prev_token_expires_at = time() - 10;
        $first->save();

        \Illuminate\Support\Facades\Schema::drop('suzu_token_security_events');
        try {
            $this->service()->cleanupExpired();
            $this->fail('cleanupExpired must surface the audit write failure');
        } catch (\Illuminate\Database\QueryException $e) {
            // expected: the event insert fails inside the transaction.
            // (Narrowed per GPT R3 note: a broad Throwable catch could
            // swallow PHPUnit's own failure signal from fail() above.)
        }
        $this->assertSame(hash('sha256', $this->tokenA), $this->user->fresh()->prev_token_hash);
    }

    public function test_rotation_guard_and_initial_assignment(): void
    {
        // SG-04-R2-R1: the singleton guard row exists, and initial token
        // assignment (W-4, via UserService::createUser) produces tokens
        // that collide with neither the token nor the prev_token column.
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('suzu_token_rotation_guard')->count());

        $this->service()->resetForUser($this->user, 'grace'); // user now holds a live prev_token
        $taken = \App\Models\User::query()
            ->select(['token', 'prev_token_hash'])
            ->get()
            ->flatMap(fn ($u) => [$u->token, $u->prev_token_hash])
            ->filter()
            ->all();

        $userService = app(\App\Services\UserService::class);
        for ($i = 0; $i < 10; $i++) {
            $created = $userService->createUserPersisted([
                'email' => "guard{$i}@example.test",
                'password' => 'x',
            ]);
            $this->assertNotContains($created->token, $taken);
            $this->assertDatabaseHas('v2_user', ['email' => "guard{$i}@example.test", 'token' => $created->token]);
            $taken[] = $created->token;
        }
    }

    public function test_initial_assignment_skips_a_deterministic_prev_token_collision(): void
    {
        // SG-04-R2-R1-R1: deterministic cross-column conflict. The first
        // candidate offered to the guarded creation IS the fixture
        // user's live prev_token; creation must skip it inside the same
        // guard transaction and persist the row with the next candidate.
        $this->service()->resetForUser($this->user, 'grace');
        // F-D-03-25: the slot now stores only the token's SHA-256
        // digest; the colliding candidate is the plaintext token whose
        // digest is stored.
        $livePrevHash = $this->user->fresh()->prev_token_hash;
        $this->assertSame(hash('sha256', $this->tokenA), $livePrevHash);

        $candidates = [$this->tokenA, 'deterministic-fresh-token-0001'];
        $calls = 0;
        $generator = function () use (&$candidates, &$calls) {
            $calls++;
            return array_shift($candidates);
        };

        $created = app(\App\Services\UserService::class)->createUserPersisted([
            'email' => 'deterministic@example.test',
            'password' => 'x',
        ], $generator);

        $this->assertSame('deterministic-fresh-token-0001', $created->token);
        $this->assertDatabaseHas('v2_user', [
            'email' => 'deterministic@example.test',
            'token' => 'deterministic-fresh-token-0001',
        ]);
    }

    public function test_admin_reset_surfaces_a_notice_until_the_user_resets_again(): void
    {
        // SG-05-R1 (R-13 admin row): after an admin reset, getSubscribe
        // carries a visible notice; the user's own next reset clears it.
        $this->service()->resetForAdmin($this->user, 1);
        Sanctum::actingAs($this->user->fresh());
        $response = $this->getJson('/api/v1/user/getSubscribe');
        $response->assertOk();
        $response->assertJsonPath('data.token_notice.type', 'admin_reset');
        $this->assertGreaterThan(0, (int) $response->json('data.token_notice.at'));

        $this->service()->resetForUser($this->user->fresh(), 'secure');
        $response = $this->getJson('/api/v1/user/getSubscribe');
        $response->assertOk();
        $this->assertNull($response->json('data.token_notice'));
    }

    public function test_cleanup_clears_expired_prev_and_prunes_retention(): void
    {
        $first = $this->service()->resetForUser($this->user, 'grace');
        $first->prev_token_expires_at = time() - 10;
        $first->save();

        TokenSecurityEvent::create([
            'user_id' => $this->user->id, 'event_type' => 'reset_secure',
            'actor_type' => 'user', 'actor_id' => $this->user->id, 'mode' => 'secure',
            'prev_expires_at' => null, 'reason' => null, 'result' => 'success',
            'request_id' => 'old', 'created_at' => time() - 181 * 86400,
        ]);
        DB::table('suzu_prev_token_pull_stats')->insert([
            'user_id' => $this->user->id, 'stat_date' => gmdate('Y-m-d', time() - 31 * 86400),
            'pull_count' => 5, 'updated_at' => time() - 31 * 86400,
        ]);

        $summary = $this->service()->cleanupExpired();
        $this->assertSame(1, $summary['expired_cleared']);
        $this->assertSame(1, $summary['events_deleted']);
        $this->assertSame(1, $summary['stats_deleted']);
        $this->assertNull($this->user->fresh()->prev_token_hash);
        $this->assertSame('prev_expired', TokenSecurityEvent::where('user_id', $this->user->id)
            ->latest('id')->first()->event_type);
    }

    public function test_reset_mail_contains_no_credential_material(): void
    {
        $this->service()->resetForUser($this->user, 'grace');
        Bus::assertDispatched(SendEmailJob::class, function ($job) {
            $params = $this->jobParams($job);
            $blob = json_encode($params);
            // F2-E / M-1: the reset notice moved from the generic 'notify'
            // frame to its own 'resetSubscription' template (contract #3).
            $this->assertSame('resetSubscription', $params['template_name']);
            $this->assertStringNotContainsString($this->tokenA, $blob);
            $this->assertStringNotContainsString($this->user->fresh()->token, $blob);
            $this->assertStringNotContainsString($this->user->fresh()->uuid, $blob);
            $this->assertStringNotContainsString('/s/', $blob);
            return true;
        });

        Bus::fake(); // reset the fake: bulk reset must not mail anyone (R-13)
        $this->service()->resetForBulk($this->user->fresh());
        Bus::assertNotDispatched(SendEmailJob::class);
    }

    public function test_migration_prompt_judgement_matches_issuance(): void
    {
        // 2026-12-05 migration-card fix: the prompt judgement lives server
        // side and is fed by the same rotation path that issues links.
        // Pre-announcement account (created before the 2026-11-06 subscribe
        // address change, epoch 1793938597) that never rotated: needed.
        $this->user->created_at = 1700000000;
        $this->user->save();
        Sanctum::actingAs($this->user->fresh());
        $response = $this->getJson('/api/v1/user/getSubscribe');
        $response->assertOk();
        $response->assertJsonPath('data.token_migration.needed', true);
        $this->assertNull($response->json('data.token_migration.migrated_at'));

        // The real user flow: secure reset through the API endpoint. The
        // rotation must stamp token_migrated_at, and the very next
        // getSubscribe (the "refresh" in the bug report) must stop asking.
        $this->postJson('/api/v1/user/resetSecurity', ['password' => 'password'])->assertOk();
        $this->assertNotNull($this->user->fresh()->token_migrated_at);
        $response = $this->getJson('/api/v1/user/getSubscribe');
        $response->assertOk();
        $response->assertJsonPath('data.token_migration.needed', false);
        $this->assertGreaterThan(0, (int) $response->json('data.token_migration.migrated_at'));
    }

    public function test_migration_prompt_not_shown_for_post_announcement_accounts(): void
    {
        // Accounts created after the address change received the new
        // address from day one (setUp user has created_at = now).
        Sanctum::actingAs($this->user);
        $response = $this->getJson('/api/v1/user/getSubscribe');
        $response->assertOk();
        $response->assertJsonPath('data.token_migration.needed', false);
    }

    public function test_grace_migration_also_satisfies_the_prompt_and_keeps_grace(): void
    {
        $this->user->created_at = 1700000000;
        $this->user->save();
        Sanctum::actingAs($this->user->fresh());
        $this->postJson('/api/v1/user/resetSecurity?mode=grace', ['password' => 'password'])->assertOk();
        $response = $this->getJson('/api/v1/user/getSubscribe');
        $response->assertOk();
        $response->assertJsonPath('data.token_migration.needed', false);
        // ...while the 7-day grace state itself is untouched (R-01/R-11).
        $response->assertJsonPath('data.token_grace.active', true);
        // Old link still pulls the current config during grace.
        $this->subscribeWith($this->tokenA)->assertOk();
    }

    public function test_admin_rotation_stamps_migrated_at_too(): void
    {
        $this->user->created_at = 1700000000;
        $this->user->save();
        $this->service()->resetForAdmin($this->user->fresh(), 1);
        $this->assertNotNull($this->user->fresh()->token_migrated_at);
        Sanctum::actingAs($this->user->fresh());
        $response = $this->getJson('/api/v1/user/getSubscribe');
        $response->assertOk();
        $response->assertJsonPath('data.token_migration.needed', false);
        // The admin notice still shows until the user's own reset (R-13).
        $response->assertJsonPath('data.token_notice.type', 'admin_reset');
    }

    private function jobParams(SendEmailJob $job): array
    {
        $property = new \ReflectionProperty($job, 'params');
        $property->setAccessible(true);
        return $property->getValue($job);
    }
}

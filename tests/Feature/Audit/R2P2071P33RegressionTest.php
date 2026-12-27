<?php

namespace Tests\Feature\Audit;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Setting as SettingModel;
use App\Models\TrafficTopup;
use App\Models\User;
use App\Services\OrderService;
use App\Services\TrafficTopupService;
use App\Services\UpdateService;
use App\Services\UserService;
use App\Support\AdminSecurePath;
use App\Support\Setting as SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * R2-P2-071 (audit batch P-33, five P2 findings):
 *  F-P-33-01 TrafficTopup per-cycle cap check-then-act gap
 *  F-P-33-07 UpdateService hardcoded third-party update source
 *  F-P-33-08 UpdateService 50-commit window misjudges far-behind
 *  F-P-33-17 UserService::createUser privileged optional fields
 *  F-P-33-26 AdminSecurePath unlocked check-then-act + no read-back
 */
class R2P2071P33RegressionTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1073741824;
    private const TOPUP = 100 * self::GB;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        // R6/F4: reset the scoped Setting instance - it can latch a
        // failed load attempted while RefreshDatabase was still
        // migrating (settings table not yet present), after which the
        // fail-closed traffic-reset policy gate reports unavailable.
        $this->app->forgetScopedInstances();
    }

    private int $seq = 0;

    private function makePlan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'group_id' => null,
            'name' => 'P' . (++$this->seq),
            'transfer_enable' => 200,
            'show' => 1,
            'sort' => 1,
            'renew' => 1,
            'prices' => ['monthly' => 1000],
            'traffic_package_prices' => null,
            'content' => null,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function makeUser(array $overrides = []): User
    {
        $n = ++$this->seq;
        return User::forceCreate(array_merge([
            'email' => "r71-{$n}@example.test",
            'password' => 'password',
            'token' => 'r71-token-' . $n . '-' . bin2hex(random_bytes(4)),
            'uuid' => 'r71-uuid-' . $n . '-' . bin2hex(random_bytes(4)),
            'transfer_enable' => 200 * self::GB,
            'expired_at' => time() + 30 * 86400,
            'banned' => 0,
            'remind_expire' => 1,
            'remind_traffic' => 1,
            'commission_rate' => 0,
            'discount' => null,
            'is_admin' => 0,
            'is_staff' => 0,
            'balance' => 0,
            'commission_balance' => 0,
            'reset_count' => 0,
            'next_reset_at' => time() + 25 * 86400,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function makeBuyer(?Plan $plan = null): User
    {
        $plan = $plan ?? $this->makePlan();
        $user = $this->makeUser(['plan_id' => $plan->id]);
        Order::forceCreate([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'period' => Plan::PERIOD_MONTHLY,
            'type' => Order::TYPE_NEW_PURCHASE,
            'status' => Order::STATUS_COMPLETED,
            'total_amount' => 1000,
            'trade_no' => 'R71' . (++$this->seq) . bin2hex(random_bytes(4)),
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        return $user;
    }

    private function freshUser(User $user): User
    {
        return User::findOrFail($user->id);
    }

    private function forceTopupOrder(User $user, Plan $plan, int $portions, int $status): Order
    {
        return Order::forceCreate([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'period' => Plan::PERIOD_TRAFFIC_TOPUP,
            'type' => Order::TYPE_TRAFFIC_TOPUP,
            'status' => $status,
            'total_amount' => $portions * TrafficTopupService::PRICE_CENTS_PER_PORTION,
            'topup_portions' => $portions,
            'trade_no' => 'R71T' . (++$this->seq) . bin2hex(random_bytes(4)),
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    // ---------------- F-P-33-01: cap counts in-flight orders ----------------

    public function test_in_flight_topup_orders_count_toward_purchase_cap(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeBuyer($plan);
        $max = TrafficTopupService::MAX_PURCHASE_PORTIONS_PER_CYCLE;

        // An in-flight order for 6 portions exists (created outside
        // the guarded creation path, or before the cap filled).
        $this->forceTopupOrder($user, $plan, 6, Order::STATUS_PENDING);

        $service = app(TrafficTopupService::class);
        $this->assertSame(6, $service->inFlightPortions($this->freshUser($user)));
        $this->assertSame(
            'cap_exceeded',
            $service->purchaseEligibilityReason($this->freshUser($user), $max - 6 + 1, true)
        );
        $this->assertNull(
            $service->purchaseEligibilityReason($this->freshUser($user), $max - 6, true)
        );

        // The guarded creation path refuses through the same verdict.
        try {
            OrderService::createTopupOrder($this->freshUser($user), $max - 6 + 1);
            $this->fail('purchase beyond cap incl. in-flight should be refused');
        } catch (ApiException $e) {
            $this->assertStringContainsString('已达上限', $e->getMessage());
        }
    }

    public function test_cancelled_and_granted_orders_do_not_double_count_in_flight(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeBuyer($plan);
        $service = app(TrafficTopupService::class);

        $this->forceTopupOrder($user, $plan, 6, Order::STATUS_CANCELLED);
        $this->assertSame(0, $service->inFlightPortions($this->freshUser($user)));
    }

    public function test_grant_paid_topup_rechecks_cap_and_refuses_over_cap(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeBuyer($plan);
        $max = TrafficTopupService::MAX_PURCHASE_PORTIONS_PER_CYCLE;
        $base = 200 * self::GB;

        // Fill the cap with granted records (6 + 4 portions).
        foreach ([6, 4] as $portions) {
            TrafficTopup::create([
                'user_id' => $user->id,
                'amount_bytes' => $portions * self::TOPUP,
                'status' => TrafficTopup::STATUS_APPLIED,
                'cycle_end_at' => time() + 25 * 86400,
                'cycle_reset_count' => 0,
                'order_id' => null,
            ]);
        }

        // One more paid order arrives at the grant path: it must be
        // refused (false -> order stays PROCESSING), not granted.
        $order = $this->forceTopupOrder($user, $plan, 1, Order::STATUS_PROCESSING);
        $result = \Illuminate\Support\Facades\DB::transaction(function () use ($user, $order) {
            $locked = User::where('id', $user->id)->lockForUpdate()->first();
            return app(TrafficTopupService::class)->grantPaidTopup($locked, $order);
        });
        $this->assertFalse($result);
        $this->assertSame($base, (int) $this->freshUser($user)->transfer_enable);
        $this->assertSame(
            0,
            TrafficTopup::where('order_id', $order->id)->count()
        );
        $this->assertSame($max, app(TrafficTopupService::class)
            ->portionsInCurrentCycle($this->freshUser($user)));
    }

    // ---------------- F-P-33-17: privileged fields in createUser ----------------

    public function test_create_user_ignores_privileged_fields_without_opt_in(): void
    {
        $user = app(UserService::class)->createUser([
            'email' => 'r71-nopriv@example.test',
            'password' => 'secret-password',
            'transfer_enable' => 999 * self::GB,
            'group_id' => 42,
            'speed_limit' => 777,
            'expired_at' => time() + 10 * 365 * 86400,
        ]);
        $this->assertNotSame(999 * self::GB, (int) $user->transfer_enable);
        $this->assertNotSame(42, $user->group_id === null ? null : (int) $user->group_id);
        $this->assertNotSame(777, (int) ($user->speed_limit ?? 0));
    }

    public function test_create_user_applies_privileged_fields_with_explicit_opt_in(): void
    {
        $expiry = time() + 90 * 86400;
        $user = app(UserService::class)->createUser([
            'email' => 'r71-priv@example.test',
            'password' => 'secret-password',
            'privileged_fields' => true,
            'transfer_enable' => 5 * self::GB,
            'speed_limit' => 123,
            'expired_at' => $expiry,
        ]);
        $this->assertSame(5 * self::GB, (int) $user->transfer_enable);
        $this->assertSame(123, (int) $user->speed_limit);
        $this->assertSame($expiry, (int) $user->expired_at);
    }

    // ---------------- F-P-33-07 / F-P-33-08: UpdateService ----------------

    public function test_github_api_url_is_derived_from_own_remote(): void
    {
        $this->assertSame(
            'https://api.github.com/repos/someowner/xboard/commits',
            UpdateService::githubApiUrlForRemote('https://github.com/someowner/xboard.git')
        );
        $this->assertSame(
            'https://api.github.com/repos/someowner/xboard/commits',
            UpdateService::githubApiUrlForRemote('git@github.com:someowner/xboard.git')
        );
        $this->assertSame(
            'https://api.github.com/repos/someowner/xboard/commits',
            UpdateService::githubApiUrlForRemote('ssh://git@github.com/someowner/xboard')
        );
        $this->assertNull(UpdateService::githubApiUrlForRemote('https://example.com/someowner/xboard.git'));
        $this->assertNull(UpdateService::githubApiUrlForRemote(''));
        $this->assertNull(UpdateService::githubApiUrlForRemote(null));
        // The old hardcoded third-party repository is gone.
        $this->assertStringNotContainsString(
            'ziruiya/suzuboard',
            file_get_contents(app_path('Services/UpdateService.php'))
        );
    }

    private function fakeCommit(string $sha, string $message = 'c'): array
    {
        return [
            'sha' => $sha,
            'html_url' => 'https://github.com/x/y/commit/' . $sha,
            'commit' => [
                'message' => $message,
                'author' => ['name' => 'Dev', 'date' => '2026-12-20T00:00:00Z'],
            ],
        ];
    }

    public function test_update_check_pages_beyond_first_window_and_finds_current(): void
    {
        $currentFull = str_repeat('a', 40);
        $currentShort = substr($currentFull, 0, 7);
        Process::fake([
            'git rev-parse HEAD' => Process::result(output: $currentFull),
            'git remote get-url origin' => Process::result(output: "https://github.com/someowner/xboard.git\n"),
            'git log*' => Process::result(output: $currentFull . '||local||Dev||2026-12-01 00:00:00 +0000'),
            'git rev-list*' => Process::result(output: $currentFull),
        ]);

        // Page 1: a full page (100) of newer commits, current absent.
        // Page 2: current appears after 5 newer commits.
        $page1 = [];
        for ($i = 0; $i < 100; $i++) {
            $page1[] = $this->fakeCommit(str_pad(dechex(0x1000 + $i), 40, '0', STR_PAD_LEFT));
        }
        $page2 = [];
        for ($i = 0; $i < 5; $i++) {
            $page2[] = $this->fakeCommit(str_pad(dechex(0x2000 + $i), 40, '0', STR_PAD_LEFT));
        }
        $page2[] = $this->fakeCommit($currentFull);

        $requestedUrls = [];
        Http::fake(function ($request) use (&$requestedUrls, $page1, $page2) {
            $requestedUrls[] = $request->url();
            if (str_contains($request->url(), 'page=2')) {
                return Http::response($page2, 200);
            }
            return Http::response($page1, 200);
        });

        $info = app(UpdateService::class)->checkForUpdates();

        $this->assertTrue($info['has_update']);
        $this->assertFalse($info['is_local_newer']);
        $this->assertSame($currentShort, $info['current_version']);
        $this->assertCount(105, $info['update_logs']);
        // Requests went to the repository derived from origin.
        $this->assertNotEmpty($requestedUrls);
        foreach ($requestedUrls as $url) {
            $this->assertStringStartsWith('https://api.github.com/repos/someowner/xboard/commits', $url);
        }
    }

    public function test_update_check_far_behind_is_not_misjudged_as_local_newer(): void
    {
        $currentFull = str_repeat('b', 40);
        Process::fake([
            'git rev-parse HEAD' => Process::result(output: $currentFull),
            'git remote get-url origin' => Process::result(output: "git@github.com:someowner/xboard.git\n"),
            'git log*' => Process::result(output: $currentFull . '||local||Dev||2026-12-01 00:00:00 +0000'),
            'git rev-list*' => Process::result(output: $currentFull),
        ]);
        // Remote history (short page = exhausted) never contains the
        // current commit, and local history never contains the
        // remote latest: far behind (or diverged) - never "newer".
        $latest = str_repeat('c', 40);
        Http::fake([
            '*' => Http::response([$this->fakeCommit($latest, 'latest')], 200),
        ]);

        $info = app(UpdateService::class)->checkForUpdates();

        $this->assertFalse($info['is_local_newer']);
        $this->assertTrue($info['has_update']);
        $this->assertSame($latest, $info['target_sha']);
    }

    // ---------------- F-P-33-26: AdminSecurePath ----------------

    private function bindSettingsWriter(): void
    {
        // The stock Setting::save() flushes a Redis cache store,
        // which this test environment does not provide (the same
        // environment gap behind the pre-existing baseline failure
        // of P11ConsoleCommandsTest::test_admin_secure_path_*). Bind
        // a writer that persists through the model directly so the
        // path-persistence behaviour itself is what is tested.
        $writer = new class extends SettingService {
            public function save(array $settings): bool
            {
                foreach ($settings as $key => $value) {
                    SettingModel::createOrUpdate(strtolower($key), $value);
                }
                return true;
            }
        };
        $this->app->instance(SettingService::class, $writer);
    }

    public function test_admin_secure_path_is_persisted_and_stable(): void
    {
        $this->bindSettingsWriter();
        $first = AdminSecurePath::ensurePersisted();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first);
        $persisted = SettingModel::query()->where('name', 'secure_path')->value('value');
        $this->assertSame($first, $persisted);
        $this->assertSame($first, AdminSecurePath::ensurePersisted());
    }

    public function test_admin_secure_path_returns_existing_persisted_value(): void
    {
        SettingModel::createOrUpdate('secure_path', 'existing-path-abc');
        $this->assertSame('existing-path-abc', AdminSecurePath::ensurePersisted());
    }

    public function test_admin_secure_path_fails_closed_when_write_does_not_persist(): void
    {
        // A settings service whose save() silently does nothing:
        // the generated path must NOT be handed out as truth.
        $stub = new class extends SettingService {
            public function save(array $settings): bool
            {
                return true; // silently drops the write
            }
        };
        $this->app->instance(SettingService::class, $stub);

        try {
            AdminSecurePath::ensurePersisted();
            $this->fail('ensurePersisted must fail closed when the path is not persisted');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('persist', $e->getMessage());
        }
        $this->assertSame(
            0,
            SettingModel::query()->where('name', 'secure_path')->count()
        );
    }
}

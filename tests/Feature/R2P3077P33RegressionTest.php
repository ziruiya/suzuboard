<?php

namespace Tests\Feature;

use App\Models\BalanceLog;
use App\Models\Order;
use App\Models\Plan;
use App\Models\TrafficTopup;
use App\Models\User;
use App\Services\Shard\ShardAttributionService;
use App\Services\TrafficTopupService;
use App\Services\UpdateService;
use App\Services\UserService;
use App\Support\AbstractProtocol;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class R2P3077P33RegressionTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1073741824;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // F4 preparation (same disposition as PlanCapacity /
        // R2P2071 / R2P3058): SettingServiceProvider registers a
        // scoped Setting instance; if it is first resolved while the
        // settings table does not exist yet (migration window), its
        // load() failure latches and TrafficResetService's fail-closed
        // gate ("Traffic reset policy unavailable") fires for every
        // UserObserver touch in the test. Drop scoped instances once
        // migrations have completed so the next resolution re-reads.
        $this->app->forgetScopedInstances();
    }

    private function makePlan(array $o = []): Plan
    {
        return Plan::create(array_merge([
            'group_id' => null, 'name' => 'P' . (++$this->seq), 'transfer_enable' => 200,
            'show' => 1, 'sort' => 1, 'renew' => 1, 'prices' => ['monthly' => 1000],
            'traffic_package_prices' => null, 'content' => null,
            'created_at' => time(), 'updated_at' => time(),
        ], $o));
    }

    private function makeUser(array $o = []): User
    {
        $n = ++$this->seq;
        return User::forceCreate(array_merge([
            'email' => "r77-{$n}@example.test", 'password' => 'password',
            'token' => 'r77-token-' . $n . '-' . bin2hex(random_bytes(4)),
            'uuid' => 'r77-uuid-' . $n . '-' . bin2hex(random_bytes(4)),
            'transfer_enable' => 200 * self::GB, 'expired_at' => time() + 30 * 86400,
            'banned' => 0, 'remind_expire' => 1, 'remind_traffic' => 1,
            'commission_rate' => 0, 'discount' => null, 'is_admin' => 0, 'is_staff' => 0,
            'balance' => 0, 'commission_balance' => 0, 'reset_count' => 0,
            'next_reset_at' => time() + 25 * 86400, 'created_at' => time(), 'updated_at' => time(),
        ], $o));
    }

    private function topupOrder(User $u, int $portions = 1): Order
    {
        return Order::forceCreate([
            'user_id' => $u->id, 'plan_id' => $u->plan_id, 'period' => Plan::PERIOD_MONTHLY,
            'type' => Order::TYPE_TRAFFIC_TOPUP, 'status' => Order::STATUS_PROCESSING,
            'total_amount' => 1000 * $portions, 'topup_portions' => $portions,
            'trade_no' => 'R77' . (++$this->seq) . bin2hex(random_bytes(4)),
            'created_at' => time(), 'updated_at' => time(),
        ]);
    }

    // ---- F-P-33-04 (red): grant-time live-condition recheck ----
    public function test_grant_refused_when_cycle_already_ended(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['plan_id' => $plan->id]);
        // The User observer recomputes next_reset_at on save; pin the
        // ended cycle through the query builder like the existing
        // topup suites do, then hand grant a fresh row.
        User::where('id', $user->id)->update(['next_reset_at' => time() - 60]);
        $user = User::findOrFail($user->id);
        $order = $this->topupOrder($user);
        $this->assertFalse(app(TrafficTopupService::class)->grantPaidTopup($user, $order));
        $this->assertSame(0, TrafficTopup::where('user_id', $user->id)->count());
    }

    public function test_grant_refused_when_user_banned_or_expired(): void
    {
        $plan = $this->makePlan();
        $banned = $this->makeUser(['plan_id' => $plan->id, 'banned' => 1]);
        $this->assertFalse(app(TrafficTopupService::class)->grantPaidTopup($banned, $this->topupOrder($banned)));
        $expired = $this->makeUser(['plan_id' => $plan->id, 'expired_at' => time() - 60]);
        $this->assertFalse(app(TrafficTopupService::class)->grantPaidTopup($expired, $this->topupOrder($expired)));
        $this->assertSame(0, TrafficTopup::count());
    }

    public function test_grant_still_works_for_live_user(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['plan_id' => $plan->id]);
        $this->assertTrue(app(TrafficTopupService::class)->grantPaidTopup($user, $this->topupOrder($user)));
        $rec = TrafficTopup::where('user_id', $user->id)->first();
        $this->assertNotNull($rec);
        $this->assertGreaterThan(time(), (int) $rec->cycle_end_at);
    }

    // ---- F-P-33-05: base_transfer_enable never negative ----
    public function test_status_base_transfer_enable_is_clamped_at_zero(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['plan_id' => $plan->id, 'transfer_enable' => 10 * self::GB]);
        Order::forceCreate([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'period' => Plan::PERIOD_MONTHLY,
            'type' => Order::TYPE_NEW_PURCHASE, 'status' => Order::STATUS_COMPLETED,
            'total_amount' => 1000, 'trade_no' => 'R77C' . bin2hex(random_bytes(4)),
            'created_at' => time(), 'updated_at' => time(),
        ]);
        TrafficTopup::forceCreate([
            'user_id' => $user->id, 'amount_bytes' => 100 * self::GB,
            'status' => TrafficTopup::STATUS_APPLIED, 'cycle_end_at' => time() + 86400,
            'cycle_reset_count' => 0, 'created_at' => time(), 'updated_at' => time(),
        ]);
        $status = app(TrafficTopupService::class)->status($user);
        $this->assertSame(0, $status['base_transfer_enable']);
    }

    // ---- F-P-33-02/03/06: structural locking/alias discipline ----
    public function test_topup_service_locking_and_alias_discipline(): void
    {
        $src = file_get_contents(app_path('Services/TrafficTopupService.php'));
        $elig = substr($src, strpos($src, 'function eligibilityReason'), 2600);
        $this->assertStringContainsString('lockForUpdate', $elig, 'F-02: eligibilityReason must honor $currentRead');
        $close = substr($src, strpos($src, 'function closeAppliedRecords'), 1200);
        $this->assertStringContainsString('lockForUpdate', $close, 'F-03: closeAppliedRecords must lock records');
        $this->assertStringNotContainsString('\\Illuminate\\Support\\Facades\\Schema::', $src, 'F-06: single Schema alias');
    }

    // ---- F-P-33-09: malformed GitHub payload must not raise TypeError ----
    public function test_update_check_survives_malformed_github_payload(): void
    {
        Http::fake(['api.github.com/*' => Http::response([
            ['sha' => ['malformed' => 'array sha'], 'commit' => ['message' => 'array sha']],
            ['sha' => str_repeat('a', 40), 'commit' => ['message' => 'x', 'author' => ['name' => 'a', 'date' => '2026-01-01']]],
        ], 200)]);
        $info = app(UpdateService::class)->checkForUpdates();
        $this->assertIsArray($info);
        $this->assertArrayHasKey('has_update', $info);
    }

    // ---- F-P-33-10: dead constant removed ----
    public function test_update_check_interval_constant_removed(): void
    {
        $this->assertFalse((new \ReflectionClass(UpdateService::class))->hasConstant('UPDATE_CHECK_INTERVAL'));
    }

    // ---- F-P-33-11: executeUpdate creates the backup dir for its lock ----
    public function test_execute_update_creates_missing_backup_dir(): void
    {
        $tmp = sys_get_temp_dir() . '/r77-storage-' . bin2hex(random_bytes(4));
        mkdir($tmp, 0777, true);
        $this->app->useStoragePath($tmp);
        $dir = $tmp . '/backup';
        $lock = $dir . '/update.lock';
        $this->assertDirectoryDoesNotExist($dir);
        Http::fake(['api.github.com/*' => Http::response([], 500)]);
        $result = app(UpdateService::class)->executeUpdate();
        $this->assertIsArray($result);
        $this->assertFileExists($lock);
        $this->assertStringNotContainsString('Cannot open update lock', (string) ($result['message'] ?? ''));
    }

    // ---- F-P-33-12: version never derived from today's date ----
    public function test_current_version_without_cached_date_uses_config_truth(): void
    {
        Cache::forget(UpdateService::CACHE_VERSION);
        Cache::forget(UpdateService::CACHE_VERSION_DATE);
        config(['app.version' => '9.9.9-r77']);
        $this->assertSame('9.9.9-r77', app(UpdateService::class)->getCurrentVersion());
    }

    // ---- F-P-33-13: artifact discovery + streaming validation (sqlite path) ----
    public function test_backup_database_discovers_artifact_without_localized_text(): void
    {
        $dir = storage_path('backup');
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $artifact = $dir . '/2099-01-01_00-00-00_sqlite_database_backup.sql.gz';
        $sql = "CREATE TABLE t1 (id INTEGER PRIMARY KEY, v TEXT);\nINSERT INTO t1 VALUES (1, 'x');\n";
        file_put_contents($artifact, gzencode($sql));
        touch($artifact, time() - 3600);
        Process::fake(function ($process) use ($artifact) {
            touch($artifact);
            return Process::result(output: '');
        });
        try {
            $m = new \ReflectionMethod(UpdateService::class, 'backupDatabase');
            $m->setAccessible(true);
            $backup = $m->invoke(app(UpdateService::class));
            $this->assertSame('sqlite', $backup['driver']);
            $this->assertSame('ok', $backup['source']->querySingle('PRAGMA integrity_check'));
            $this->assertSame(1, (int) $backup['source']->querySingle('SELECT COUNT(*) FROM t1'));
        } finally {
            if (is_file($artifact)) {
                unlink($artifact);
            }
        }
        $src = file_get_contents(app_path('Services/UpdateService.php'));
        $this->assertStringNotContainsString('数据库成功备份到', $src);
    }

    // ---- F-P-33-14: structural — direct-start fallback exists ----
    public function test_octane_restart_has_direct_start_fallback(): void
    {
        $src = file_get_contents(app_path('Services/UpdateService.php'));
        $seg = substr($src, strpos($src, 'function restartOctane'), 1100);
        $this->assertStringContainsString('octane:start', $seg);
    }

    // ---- F-P-33-15 (red): distinct long idempotency keys must not collide ----
    public function test_distinct_long_idempotency_keys_both_credit(): void
    {
        $user = $this->makeUser();
        $svc = app(UserService::class);
        $prefix = str_repeat('k', 191);
        $this->assertTrue($svc->addBalance((int) $user->id, 100, 'test', 'r1', $prefix . '-AAAA'));
        $this->assertTrue($svc->addBalance((int) $user->id, 100, 'test', 'r2', $prefix . '-BBBB'));
        $this->assertSame(200, (int) User::findOrFail($user->id)->balance);
        $this->assertSame(2, BalanceLog::where('user_id', $user->id)->count());
        // Replay of the first key stays idempotent.
        $this->assertTrue($svc->addBalance((int) $user->id, 100, 'test', 'r1', $prefix . '-AAAA'));
        $this->assertSame(200, (int) User::findOrFail($user->id)->balance);
    }

    // ---- F-P-33-16/18: structural locking reads ----
    public function test_user_service_locking_reads(): void
    {
        $src = file_get_contents(app_path('Services/UserService.php'));
        $this->assertStringContainsString("BalanceLog::where('idempotency_key', \$resolvedIdempotencyKey)->lockForUpdate()", $src);
        $tg = substr($src, strpos($src, "'telegram_id'"), 1400);
        $this->assertStringContainsString('lockForUpdate', $tg);
    }

    // ---- F-P-33-19/20/21 ----
    public function test_unavailable_alias_and_bounded_get_all_and_status_constants(): void
    {
        $svc = app(UserService::class);
        $this->assertTrue(method_exists($svc, 'getUnavailableUsers'));
        $this->makeUser(['expired_at' => time() - 10, 'plan_id' => null, 'transfer_enable' => 0]);
        $this->assertSame($svc->getUnAvailbaleUsers()->count(), $svc->getUnavailableUsers()->count());
        $this->assertSame(1, $svc->getUnavailableUsers()->count());

        $this->makeUser();
        $this->makeUser();
        $this->assertSame(2, $svc->getAllUsers(2)->count());

        $src = file_get_contents(app_path('Services/UserService.php'));
        $seg = substr($src, strpos($src, 'function isNotCompleteOrderByUserId'), 300);
        $this->assertStringContainsString('Order::STATUS_PENDING', $seg);
        $this->assertStringContainsString('Order::STATUS_PROCESSING', $seg);
    }

    public function test_is_not_complete_order_behavior_preserved(): void
    {
        $svc = app(UserService::class);
        $plan = $this->makePlan();
        $user = $this->makeUser(['plan_id' => $plan->id]);
        $this->assertFalse($svc->isNotCompleteOrderByUserId((int) $user->id));
        $this->topupOrder($user); // PROCESSING
        $this->assertTrue($svc->isNotCompleteOrderByUserId((int) $user->id));
    }

    // ---- F-P-33-22: probe-derived guard — caller line is the external call site ----
    public function test_caller_ref_line_points_at_external_call_site(): void
    {
        $user = $this->makeUser();
        $svc = app(UserService::class);
        $callLine = __LINE__ + 1;
        $svc->addBalance((int) $user->id, 100);
        $log = BalanceLog::where('user_id', $user->id)->latest('id')->first();
        $this->assertNotNull($log->source_ref);
        $this->assertStringEndsWith(':' . $callLine, $log->source_ref);
        $this->assertStringContainsString(__CLASS__, $log->source_ref);
    }

    // ---- F-P-33-23: unpersisted assignPlan runs the attribution hook ----
    public function test_unpersisted_assign_plan_runs_attribution_hook(): void
    {
        $plan = Plan::forceCreate([
            'id' => 3, 'group_id' => null, 'name' => 'P3', 'transfer_enable' => 100,
            'show' => 1, 'sort' => 1, 'renew' => 1, 'prices' => ['monthly' => 1000],
            'created_at' => time(), 'updated_at' => time(),
        ]);
        \Illuminate\Support\Facades\Log::spy();
        $user = new User();
        $user->email = 'r77-new@example.test';
        $user->password = 'password';
        $user->uuid = 'r77-uuid-new';
        $user->token = 'r77-token-new';
        app(UserService::class)->assignPlan($user, $plan, 0);
        // The hook's observable trace: either the deferred-warning
        // log (no qualified shard in the test schema) or a written
        // attribution (user shard_id set by the real service).
        $hookRan = false;
        try {
            \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
                ->withArgs(fn ($m, $c = []) => str_contains((string) $m, 'after_plan_change'));
            $hookRan = true;
        } catch (\Throwable $e) {
        }
        if (!$hookRan) {
            $this->assertNotNull(User::findOrFail($user->id)->shard_id, 'F-23: attribution hook did not run');
        } else {
            $this->assertTrue(true);
        }
    }

    // ---- F-P-33-24/25: AbstractProtocol guards ----
    public function test_protocol_filter_strict_and_missing_type_safe(): void
    {
        $proto = new class([], []) extends AbstractProtocol {
            public function handle() {}
            public function exposeSupports(string $n, string $v): bool { return $this->supportsFeature($n, $v); }
            public function setAllowed(array $a): void { $this->allowedProtocols = $a; }
            public function setServers(array $s): void { $this->servers = $s; }
            public function applyFilter(): void { $this->filterByAllowedProtocols(); }
            public function serversOut(): array { return $this->servers; }
            public function setClient(string $n, ?string $v): void { $this->clientName = $n; $this->clientVersion = $v; }
        };
        $proto->setAllowed(['vless']);
        $proto->setServers([
            ['type' => 'vless', 'id' => 1],
            ['type' => 'vmess', 'id' => 2],
            ['id' => 3], // missing type: must be filtered out, not warn
            ['type' => 0, 'id' => 4], // weak type must not loosely match
        ]);
        $proto->applyFilter();
        $this->assertSame([1], array_values(array_map(fn ($s) => $s['id'], $proto->serversOut())));

        $proto->setClient('clash', '1.2-beta');
        $this->assertFalse($proto->exposeSupports('clash', '1.0'), 'F-25: malformed version must not pass');
        $proto->setClient('clash', '2.0');
        $this->assertTrue($proto->exposeSupports('clash', '1.0'));
    }
}

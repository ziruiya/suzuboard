<?php

namespace Tests\Feature\Traffic;

use App\Models\Order;
use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\TrafficTopup;
use App\Models\User;
use App\Services\OrderService;
use App\Services\TrafficResetService;
use App\Services\TrafficTopupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * TRAFFIC-TOPUP-20261208 (SPEC §9, T-01..T-10), as amended by
 * TOPUP-PAID-20261212.
 *
 * The +100 GiB topup is a PAID product now (¥10 per portion):
 * bought through the order + payment chain, granted by
 * OrderService::open(), settled by the §4 formula inside
 * performReset(), invisible to the surplus money path (§5). The
 * free claim is retired; claim() answers 'disabled' and grants
 * nothing.
 *
 * Test-name mapping for the paid amendment (review aid):
 *  - T-01/T-02/T-03/T-09, R2 M-02, R3 M-03R1 x3 were rewritten
 *    around purchases; their method names say so.
 *  - Every other test kept its name and assertions; only the
 *    arrange step changed (claim() -> buyTopup(), the real paid
 *    path with identical postconditions).
 *  - R2 M-06 / R3 M-06 (settle + cache) were re-pointed from the
 *    claim's settle-only branch to the grant-time reconciliation
 *    inside grantPaidTopup().
 *
 * T-03 note (F-TP-24-06): most of this suite runs on a single
 * sqlite connection. The stale-instance interleaving is kept as
 * T-03 (renamed to say exactly what it is), and the true
 * two-connection race is covered separately by
 * test_t03_real_dual_process_concurrent_purchase_admits_one_order,
 * which forks two processes against a shared file database with
 * barrier-synchronised first transactions (the A015 pattern).
 */
class TrafficTopupTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1073741824;
    private const TOPUP = 107374182400; // 100 GiB

    protected function setUp(): void
    {
        try {
            DB::purge();
            DB::disconnect();
        } catch (\Throwable $e) {
            // F-TP-24-09 (DB-10): never swallow silently - a failed connection
            // cleanup must leave a visible trace next to its root cause.
            fwrite(STDERR, 'TrafficTopupTest setUp cleanup failed: ' . $e->getMessage() . PHP_EOL);
        }
        parent::setUp();
    }

    // ---------------- fixtures ----------------

    private function makePlan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'group_id' => null,
            'transfer_enable' => 200,
            'name' => 'Topup Test Plan',
            'speed_limit' => null,
            'show' => 1,
            'sort' => 0,
            'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 29, Plan::PERIOD_RESET_TRAFFIC => 10],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
            'device_limit' => null,
            'machine_region_required' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'topup-' . uniqid() . '@example.com',
            'password' => bcrypt('password'),
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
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

    private function makeOrder(User $user, Plan $plan, array $overrides = []): Order
    {
        return Order::forceCreate(array_merge([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'TOPUPTEST' . uniqid(),
            'total_amount' => 2900,
            'balance_amount' => 0,
            'status' => Order::STATUS_PROCESSING,
            'commission_status' => 0,
            'commission_balance' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    /**
     * A fully eligible buyer: paid plan, completed order, live cycle.
     * next_reset_at is pinned through the query builder so the user
     * observer's recomputation cannot move it mid-test.
     */
    private function makeBuyer(?Plan $plan = null, array $userOverrides = [], bool $withOrder = true): User
    {
        $plan ??= $this->makePlan();
        $base = (int) $plan->transfer_enable * self::GB;
        $user = $this->makeUser(array_merge([
            'plan_id' => $plan->id,
            'group_id' => $plan->group_id,
            'transfer_enable' => $base,
            'expired_at' => time() + 180 * 86400,
        ], $userOverrides));
        DB::table('v2_user')->where('id', $user->id)
            ->update(['next_reset_at' => time() + 20 * 86400]);
        if ($withOrder) {
            $this->makeOrder($user, $plan, ['status' => Order::STATUS_COMPLETED]);
        }
        return User::findOrFail($user->id);
    }

    // ---------- T-11: HTTP layer (route registration is part of the contract)

    public function test_t11_http_endpoints_reachable_and_functional(): void
    {
        // Added after the replica trial caught the SPEC's route-file
        // misattribution (V2 map serves /api/v2; /api/v1 is the V1
        // map): service-level tests alone cannot see a missing route.
        // TOPUP-PAID-20261212: the purchase route joins the contract.
        $plan = $this->makePlan();
        $user = $this->makeBuyer($plan);
        $headers = ['Authorization' => 'Bearer ' . $user->createToken('topup-test')->plainTextToken];

        $this->getJson('/api/v1/user/trafficTopup', $headers)
            ->assertOk()
            ->assertJsonPath('data.state', 'purchasable')
            ->assertJsonPath('data.amount_bytes', self::TOPUP)
            ->assertJsonPath('data.price_cents', TrafficTopupService::PRICE_CENTS_PER_PORTION)
            ->assertJsonPath('data.portions_remaining', TrafficTopupService::MAX_PURCHASE_PORTIONS_PER_CYCLE);

        // The retired free claim: answers, grants nothing.
        $this->postJson('/api/v1/user/trafficTopup/claim', [], $headers)
            ->assertOk()
            ->assertJsonPath('data.state', 'ineligible')
            ->assertJsonPath('data.reason', 'disabled');
        $this->assertSame(200 * self::GB, (int) $this->freshUser($user)->transfer_enable);
        $this->assertSame(0, TrafficTopup::where('user_id', $user->id)->count());

        // Purchase creates the order — and only the order. The
        // grant lands after payment, driven here through the
        // service exactly like checkout's post-payment path.
        $response = $this->postJson('/api/v1/user/trafficTopup/purchase', ['portions' => 2], $headers)
            ->assertOk()
            ->assertJsonPath('data.total_amount', 2000)
            ->assertJsonPath('data.portions', 2);
        $tradeNo = $response->json('data.trade_no');
        $this->assertNotEmpty($tradeNo);
        $this->assertSame(200 * self::GB, (int) $this->freshUser($user)->transfer_enable);
        $this->assertSame(0, TrafficTopup::where('user_id', $user->id)->count());

        $order = Order::where('trade_no', $tradeNo)->firstOrFail();
        $this->assertSame(Order::TYPE_TRAFFIC_TOPUP, (int) $order->type);
        $this->assertTrue((new OrderService($order))->paid('HTTP-CB-1', ['trade_no' => $order->trade_no, 'paid_amount_cents' => (int) $order->total_amount + (int) ($order->handling_amount ?? 0), 'paid_currency' => 'CNY']));

        $this->getJson('/api/v1/user/trafficTopup', $headers)
            ->assertOk()
            ->assertJsonPath('data.state', 'purchasable')
            ->assertJsonPath('data.portions_used', 2)
            ->assertJsonPath('data.transfer_enable', 400 * self::GB);
        $this->assertSame(400 * self::GB, (int) $this->freshUser($user)->transfer_enable);

        // The V2 map carries the same routes.
        $this->getJson('/api/v2/user/trafficTopup', $headers)
            ->assertOk()
            ->assertJsonPath('data.state', 'purchasable');
        $this->postJson('/api/v2/user/trafficTopup/claim', [], $headers)
            ->assertOk()
            ->assertJsonPath('data.reason', 'disabled');
    }
    // F-TP-24-07: T-11 must also pin the HTTP entry's auth and
    // ownership boundaries for these paid endpoints - not only the
    // happy path with the owner's own valid token.
    public function test_t11_http_requires_auth_and_isolates_users(): void
    {
        $plan = $this->makePlan();
        $victim = $this->makeBuyer($plan);
        $this->buyTopup($this->freshUser($victim), 2);

        // No token: every endpoint refuses. (This app's auth
        // layer answers 403 - not 401 - for unauthenticated API
        // requests; measured on the real route stack.)
        $this->getJson('/api/v1/user/trafficTopup')->assertForbidden();
        $this->postJson('/api/v1/user/trafficTopup/claim', [])->assertForbidden();
        $this->postJson('/api/v1/user/trafficTopup/purchase', ['portions' => 1])->assertForbidden();

        // Another user's token sees only their own state and can
        // only create orders owned by themselves.
        $other = $this->makeBuyer($plan);
        $otherHeaders = ['Authorization' => 'Bearer ' . $other->createToken('topup-other')->plainTextToken];
        $this->getJson('/api/v1/user/trafficTopup', $otherHeaders)
            ->assertOk()
            ->assertJsonPath('data.portions_used', 0);
        $response = $this->postJson('/api/v1/user/trafficTopup/purchase', ['portions' => 1], $otherHeaders)
            ->assertOk();
        $otherOrder = Order::where('trade_no', $response->json('data.trade_no'))->firstOrFail();
        $this->assertSame((int) $other->id, (int) $otherOrder->user_id);

        // The victim's account is untouched by all of the above:
        // exactly their own one topup order and their granted bytes.
        $this->assertSame(
            1,
            Order::where('user_id', $victim->id)->where('type', Order::TYPE_TRAFFIC_TOPUP)->count()
        );
        $this->assertSame(200 * self::GB + 2 * self::TOPUP, (int) $this->freshUser($victim)->transfer_enable);
    }

    private function topupService(): TrafficTopupService
    {
        return app(TrafficTopupService::class);
    }

    private function freshUser(User $user): User
    {
        return User::findOrFail($user->id);
    }

    /**
     * TOPUP-PAID-20261212: drive the real paid path — create the
     * topup order, apply its payment (no gateway evidence: the
     * balance/admin caller contract), and let the sync order job
     * open it, which grants. Returns the completed order. This is
     * the paid-era arrange that replaces the free claim() calls of
     * the original suite: postconditions are identical (one applied
     * record of `portions` x 100 GiB, TE incremented).
     */
    private function buyTopup(User $user, int $portions = 1): Order
    {
        $order = OrderService::createTopupOrder($this->freshUser($user), $portions);
        $service = new OrderService($order);
        $this->assertTrue($service->paid('TESTCB-' . $order->trade_no, ['trade_no' => $order->trade_no, 'paid_amount_cents' => (int) $order->total_amount + (int) ($order->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $completed = Order::findOrFail($order->id);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $completed->status);
        return $completed;
    }

    private function assertPurchaseRefused(User $user, string $messagePart): void
    {
        try {
            OrderService::createTopupOrder($this->freshUser($user), 1);
            $this->fail('purchase should have been refused');
        } catch (\App\Exceptions\ApiException $e) {
            $this->assertStringContainsString($messagePart, $e->getMessage());
        }
    }

    // ---------------- T-01: claim success + status block ----------------

    public function test_t01_purchase_success_and_status_block(): void
    {
        $plan = $this->makePlan();
        $base = 200 * self::GB;
        $user = $this->makeBuyer($plan);

        $before = $this->topupService()->status($user);
        $this->assertSame('purchasable', $before['state']);
        $this->assertTrue($before['eligible']);
        $this->assertNull($before['reason']);
        $this->assertFalse($before['claimed']);
        $this->assertSame(0, $before['portions_used']);
        $this->assertSame(
            TrafficTopupService::MAX_PURCHASE_PORTIONS_PER_CYCLE,
            $before['portions_remaining']
        );
        $this->assertSame(TrafficTopupService::PRICE_CENTS_PER_PORTION, $before['price_cents']);
        $this->assertSame($base, $before['transfer_enable']);
        $this->assertSame($base, $before['base_transfer_enable']);
        $this->assertSame(self::TOPUP, $before['amount_bytes']);
        $this->assertSame(100, $before['amount_gb']);
        $this->assertNotNull($before['cycle_end_at']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $before['cycle_end_text']);

        $order = $this->buyTopup($user);

        $after = $this->topupService()->status($this->freshUser($user));
        $this->assertSame('purchasable', $after['state']);
        $this->assertTrue($after['claimed']);
        $this->assertSame(1, $after['portions_used']);
        $this->assertSame(
            TrafficTopupService::MAX_PURCHASE_PORTIONS_PER_CYCLE - 1,
            $after['portions_remaining']
        );
        $this->assertSame($base + self::TOPUP, $after['transfer_enable']);
        $this->assertSame($base, $after['base_transfer_enable']);

        $fresh = $this->freshUser($user);
        $this->assertSame($base + self::TOPUP, (int) $fresh->transfer_enable);

        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(TrafficTopup::STATUS_APPLIED, $record->status);
        $this->assertSame(self::TOPUP, (int) $record->amount_bytes);
        $this->assertSame($before['cycle_end_at'], (int) $record->cycle_end_at);
        $this->assertSame((int) $order->id, (int) $record->order_id);
    }
    public function test_t02_repeat_purchase_and_callback_replay(): void
    {
        $user = $this->makeBuyer();
        $base = 200 * self::GB;

        $first = $this->buyTopup($user);
        // A second purchase in the same cycle is a NEW order and a
        // second portion — repeat purchase is the paid-era norm
        // (the free claim's one-per-cycle block is gone).
        $this->buyTopup($this->freshUser($user));
        $this->assertSame($base + 2 * self::TOPUP, (int) $this->freshUser($user)->transfer_enable);
        $this->assertSame(2, TrafficTopup::where('user_id', $user->id)->count());

        // Replaying the first order's payment callback must not
        // grant again: applyPayment reports the replay and does not
        // re-dispatch the open.
        $replay = (new OrderService($first))->applyPayment('TESTCB-' . $first->trade_no);
        $this->assertSame(OrderService::PAYMENT_REPLAY, $replay);
        $this->assertSame($base + 2 * self::TOPUP, (int) $this->freshUser($user)->transfer_enable);
        $this->assertSame(2, TrafficTopup::where('user_id', $user->id)->count());

        // Even a direct second grant attempt for the same order is
        // a no-op (order_id idempotency in grantPaidTopup).
        DB::transaction(function () use ($user, $first) {
            $locked = User::where('id', $user->id)->lockForUpdate()->first();
            $this->assertTrue($this->topupService()->grantPaidTopup($locked, $first));
        });
        $this->assertSame($base + 2 * self::TOPUP, (int) $this->freshUser($user)->transfer_enable);
        $this->assertSame(2, TrafficTopup::where('user_id', $user->id)->count());
    }

    public function test_t02_free_claim_is_retired_and_grants_nothing(): void
    {
        // TOPUP-PAID-20261212: the free claim endpoint stays
        // registered but is a permanent no-op with the 'disabled'
        // verdict (the source-level landing of the 2026-12-12
        // container hotfix).
        $user = $this->makeBuyer();
        $base = 200 * self::GB;

        $result = $this->topupService()->claim($user);
        $this->assertSame('ineligible', $result['state']);
        $this->assertFalse($result['eligible']);
        $this->assertSame('disabled', $result['reason']);
        $this->assertSame($base, (int) $this->freshUser($user)->transfer_enable);
        $this->assertSame(0, TrafficTopup::where('user_id', $user->id)->count());
    }
    public function test_t03_stale_instance_purchase_attempts_grant_once_per_order(): void
    {
        $user = $this->makeBuyer();
        $base = 200 * self::GB;

        $first = User::findOrFail($user->id);
        $second = User::findOrFail($user->id);

        // F-TP-24-06: this is a SEQUENTIAL stale-instance
        // interleaving on one connection (the first call has fully
        // returned before the second starts) — it is not a true
        // concurrency test and no longer claims to be. Two mutually
        // stale instances attempt to create an order in turn: the
        // incomplete-order guard admits exactly one (the paid-era
        // serialization point — the free claim's applied-status
        // recheck moved to grantPaidTopup's order_id lookup, which
        // T-02 exercises directly). The genuine two-process race
        // lives in the next test.
        $order = OrderService::createTopupOrder($first, 1);
        try {
            OrderService::createTopupOrder($second, 1);
            $this->fail('second concurrent create should have been refused');
        } catch (\App\Exceptions\ApiException $e) {
            $this->assertStringContainsString('未付款或开通中的订单', $e->getMessage());
        }

        // Paying the one admitted order grants exactly one portion.
        $this->assertTrue((new OrderService($order))->paid('TESTCB-' . $order->trade_no, ['trade_no' => $order->trade_no, 'paid_amount_cents' => (int) $order->total_amount + (int) ($order->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame($base + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);
        $this->assertSame(1, TrafficTopup::where('user_id', $user->id)->count());
        $this->assertSame(1, TrafficTopup::where('user_id', $user->id)
            ->where('status', TrafficTopup::STATUS_APPLIED)->count());
    }
    public function test_t03_real_dual_process_concurrent_purchase_admits_one_order(): void
    {
        // F-TP-24-06: a TRUE two-process race for topup order
        // creation. Two OS processes on separate connections to a
        // shared file database, first transactions held at a
        // filesystem barrier until both have arrived (the
        // A015BalanceConcurrencyTest pattern), then both call
        // createTopupOrder for the same user at the same time.
        // The user row lock + incomplete-order guard must admit
        // exactly one order; the loser is refused.
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires pcntl');
        }

        $file = sys_get_temp_dir() . '/panel_test_' . bin2hex(random_bytes(12)) . '.sqlite';
        fclose(fopen($file, 'x'));
        $sideParent = $file . '.parent';
        $sideChild = $file . '.child';

        try {
            // Close the RefreshDatabase wrapping transaction before
            // re-pointing the connection at the file database;
            // leaving it open across the purge would leak its
            // transaction level into the next test's refresh.
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            config([
                'database.connections.sqlite.database' => $file,
                'database.connections.sqlite.transaction_mode' => 'IMMEDIATE',
                'database.connections.sqlite.busy_timeout' => 5000,
                'cache.stores.redis' => ['driver' => 'array'],
            ]);
            DB::purge('sqlite');
            \Tests\DatabaseIsolation::verify(DB::connection());
            $this->artisan('migrate')->assertSuccessful();

            $user = $this->makeBuyer();

            DB::purge('sqlite');
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid);

            $mine = $pid ? $sideParent : $sideChild;
            $peer = $pid ? $sideChild : $sideParent;
            $ready = false;

            try {
                DB::connection()->beforeStartingTransaction(function () use ($mine, $peer, &$ready): void {
                    if (!$ready) {
                        touch($mine);
                        $deadline = microtime(true) + 10;
                        while (!is_file($peer) && microtime(true) < $deadline) {
                            usleep(1000);
                        }
                        if (!is_file($peer)) {
                            throw new \RuntimeException('Barrier failed');
                        }
                        $ready = true;
                    }
                });

                $created = OrderService::createTopupOrder(User::findOrFail($user->id), 1);
                $result = 'created:' . $created->id;
            } catch (\App\Exceptions\ApiException $e) {
                $result = 'refused:' . $e->getMessage();
            } catch (\Throwable $e) {
                $result = 'err:' . $e->getMessage();
            }

            if (!$pid) {
                file_put_contents($mine, json_encode(['ready' => $ready, 'result' => $result]));
                exit(0);
            }

            pcntl_waitpid($pid, $status);
            $childPayload = json_decode((string) file_get_contents($peer), true);

            $this->assertTrue(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0);
            $this->assertTrue($ready);
            $this->assertTrue((bool) ($childPayload['ready'] ?? false));

            $results = [$result, $childPayload['result'] ?? ''];
            $created = array_values(array_filter($results, fn ($r) => str_starts_with($r, 'created:')));
            $refused = array_values(array_filter($results, fn ($r) => str_starts_with($r, 'refused:')));
            $this->assertCount(1, $created, 'exactly one process may create the topup order: ' . json_encode($results));
            $this->assertCount(1, $refused, 'the losing process must be refused: ' . json_encode($results));
            $this->assertStringContainsString('未付款或开通中的订单', $refused[0]);
            $this->assertSame(
                1,
                Order::where('user_id', $user->id)->where('type', Order::TYPE_TRAFFIC_TOPUP)->count()
            );
        } finally {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            DB::purge('sqlite');
            config(['database.connections.sqlite.database' => ':memory:']);
            DB::purge('sqlite');
            @unlink($sideParent);
            @unlink($sideChild);
            @unlink($file);
            @unlink($file . '-wal');
            @unlink($file . '-shm');
        }
    }

    public function test_t04_cron_reset_deducts_topup(): void
    {
        $plan = $this->makePlan();
        $base = 200 * self::GB;
        $user = $this->makeBuyer($plan, ['u' => 5 * self::GB, 'd' => 7 * self::GB]);

        $this->buyTopup($user);
        $this->assertSame($base + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);

        // Make the cycle due and run the real cron command path.
        DB::table('v2_user')->where('id', $user->id)
            ->update(['next_reset_at' => time() - 60]);
        $this->assertSame(0, Artisan::call('reset:traffic'));

        $fresh = $this->freshUser($user);
        $this->assertSame(0, (int) $fresh->u);
        $this->assertSame(0, (int) $fresh->d);
        $this->assertSame($base, (int) $fresh->transfer_enable);
        $this->assertSame(1, (int) $fresh->reset_count);

        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(TrafficTopup::STATUS_DEDUCTED, $record->status);
        $this->assertSame(self::TOPUP, (int) $record->deducted_amount);
        $this->assertSame(TrafficTopup::REASON_RESET, $record->close_reason);
        $this->assertSame(TrafficResetLog::SOURCE_CRON, $record->closed_trigger);
        $this->assertNotNull($record->closed_at);
    }

    // ---------------- T-05: §4 settlement matrix ----------------

    public function test_t05_gift_card_increment_survives_reset(): void
    {
        $base = 200 * self::GB;
        $user = $this->makeBuyer();
        $this->buyTopup($user);
        // GiftCardService adds on top of the live total (its :174 path).
        DB::table('v2_user')->where('id', $user->id)
            ->update(['transfer_enable' => $base + self::TOPUP + 50 * self::GB]);

        // Settle through the same performReset path the cron uses.
        $this->assertTrue(app(TrafficResetService::class)
            ->performReset($this->freshUser($user), TrafficResetLog::SOURCE_CRON));
        $fresh = $this->freshUser($user);
        $this->assertSame($base + 50 * self::GB, (int) $fresh->transfer_enable);
        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(self::TOPUP, (int) $record->deducted_amount);
        $this->assertSame(TrafficTopup::REASON_RESET, $record->close_reason);
    }

    public function test_t05_plan_switch_overwrite_deducts_zero(): void
    {
        $user = $this->makeBuyer();
        $this->buyTopup($user);

        $planB = $this->makePlan(['transfer_enable' => 300, 'name' => 'Topup Plan B']);
        DB::table('v2_user')->where('id', $user->id)->update([
            'plan_id' => $planB->id,
            'transfer_enable' => 300 * self::GB,
        ]);

        $this->assertTrue(app(TrafficResetService::class)
            ->performReset($this->freshUser($user), TrafficResetLog::SOURCE_CRON));
        $fresh = $this->freshUser($user);
        $this->assertSame(300 * self::GB, (int) $fresh->transfer_enable);
        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(0, (int) $record->deducted_amount);
        $this->assertSame(TrafficTopup::REASON_SUPERSEDED, $record->close_reason);
    }

    public function test_t05_switch_to_unlimited_plan_deducts_zero(): void
    {
        $user = $this->makeBuyer();
        $this->buyTopup($user);

        $unlimited = $this->makePlan([
            'transfer_enable' => 0,
            'machine_region_required' => 1,
            'name' => 'Topup Unlimited Plan',
        ]);
        DB::table('v2_user')->where('id', $user->id)->update([
            'plan_id' => $unlimited->id,
            'transfer_enable' => 0,
        ]);

        $this->assertTrue(app(TrafficResetService::class)
            ->performReset($this->freshUser($user), TrafficResetLog::SOURCE_CRON));
        $fresh = $this->freshUser($user);
        $this->assertSame(0, (int) $fresh->transfer_enable);
        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(0, (int) $record->deducted_amount);
        $this->assertSame(TrafficTopup::REASON_SUPERSEDED, $record->close_reason);
    }

    public function test_t05_admin_raise_deducts_only_the_topup(): void
    {
        $base = 200 * self::GB;
        $user = $this->makeBuyer();
        $this->buyTopup($user);
        DB::table('v2_user')->where('id', $user->id)
            ->update(['transfer_enable' => $base + self::TOPUP + 50 * self::GB]);

        $this->assertTrue(app(TrafficResetService::class)
            ->performReset($this->freshUser($user), TrafficResetLog::SOURCE_CRON));
        $fresh = $this->freshUser($user);
        $this->assertSame($base + 50 * self::GB, (int) $fresh->transfer_enable);
        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(self::TOPUP, (int) $record->deducted_amount);
        $this->assertSame(TrafficTopup::REASON_RESET, $record->close_reason);
    }

    public function test_t05_admin_lower_deducts_nothing(): void
    {
        $base = 200 * self::GB;
        $user = $this->makeBuyer();
        $this->buyTopup($user);
        DB::table('v2_user')->where('id', $user->id)
            ->update(['transfer_enable' => $base - 50 * self::GB]);

        $this->assertTrue(app(TrafficResetService::class)
            ->performReset($this->freshUser($user), TrafficResetLog::SOURCE_CRON));
        $fresh = $this->freshUser($user);
        $this->assertSame($base - 50 * self::GB, (int) $fresh->transfer_enable);
        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(0, (int) $record->deducted_amount);
        $this->assertSame(TrafficTopup::REASON_SUPERSEDED, $record->close_reason);
    }

    // ---------------- T-06: eligibility matrix ----------------

    public function test_t06_eligibility_matrix(): void
    {
        $plan = $this->makePlan();

        // unlimited (machine) plan
        $machinePlan = $this->makePlan(['machine_region_required' => 1, 'transfer_enable' => 0]);
        $u = $this->makeBuyer($machinePlan);
        $s = $this->topupService()->status($this->freshUser($u));
        $this->assertSame('ineligible', $s['state']);
        $this->assertSame('unlimited', $s['reason']);
        $this->assertSame(0, $s['base_transfer_enable']);
        $this->assertPurchaseRefused($u, '不限量');

        // expired plan
        $u = $this->makeBuyer($plan, ['expired_at' => time() - 3600]);
        $s = $this->topupService()->status($this->freshUser($u));
        $this->assertSame('expired', $s['reason']);
        $this->assertPurchaseRefused($u, '已过期');

        // banned
        $u = $this->makeBuyer($plan, ['banned' => 1]);
        $s = $this->topupService()->status($this->freshUser($u));
        $this->assertSame('banned', $s['reason']);
        $this->assertPurchaseRefused($u, '封禁');

        // no purchase ever
        $u = $this->makeUser(['plan_id' => $plan->id, 'expired_at' => time() + 30 * 86400]);
        $s = $this->topupService()->status($this->freshUser($u));
        $this->assertSame('no_purchase', $s['reason']);
        $this->assertPurchaseRefused($u, '购买套餐');

        // no reset cycle yet (makeBuyer force-sets the anchor, so
        // null it afterwards)
        $u = $this->makeBuyer($plan);
        DB::table('v2_user')->where('id', $u->id)->update(['next_reset_at' => null]);
        $s = $this->topupService()->status($this->freshUser($u));
        $this->assertSame('no_reset_cycle', $s['reason']);
        $this->assertPurchaseRefused($u, '不支持流量追加');
    }
    public function test_t07_new_purchase_lands_on_new_base_and_closes_topup(): void
    {
        $planA = $this->makePlan();
        $user = $this->makeBuyer($planA);
        $this->buyTopup($user);

        $planB = $this->makePlan(['transfer_enable' => 500, 'name' => 'Topup Plan 500']);
        $order = $this->makeOrder($this->freshUser($user), $planB, [
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
        ]);
        (new OrderService($order))->open();

        $this->assertSame(Order::STATUS_COMPLETED, Order::findOrFail($order->id)->status);
        $fresh = $this->freshUser($user);
        $this->assertSame($planB->id, (int) $fresh->plan_id);
        $this->assertSame(500 * self::GB, (int) $fresh->transfer_enable);
        $this->assertSame(0, (int) $fresh->u);
        $this->assertSame(0, (int) $fresh->d);

        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(TrafficTopup::STATUS_DEDUCTED, $record->status);
        $this->assertSame(TrafficResetLog::SOURCE_ORDER, $record->closed_trigger);
    }

    public function test_t07_new_purchase_coincidence_base_equals_old_total(): void
    {
        // R2 M-01 (GPT verdict TRAFFIC-TOPUP-20261208, KEY-DECISIONS
        // §2 option ③): the R1 outcome pinned here — the buyer
        // landing on 200G after paying for a 300G plan — was the
        // adjudicated defect itself. The order flow now declares its
        // TE-cover intent explicitly, so the new plan's base is
        // authoritative at ANY value, including one numerically equal
        // to the old base + grant. All assertions read the database
        // row, never the caller instance.
        $planA = $this->makePlan();
        $user = $this->makeBuyer($planA);
        $this->buyTopup($user);
        $this->assertSame(300 * self::GB, (int) $this->freshUser($user)->transfer_enable);

        $planB = $this->makePlan(['transfer_enable' => 300, 'name' => 'Topup Plan 300']);
        $order = $this->makeOrder($this->freshUser($user), $planB, [
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
        ]);
        (new OrderService($order))->open();

        $fresh = $this->freshUser($user);
        $this->assertSame($planB->id, (int) $fresh->plan_id);
        $this->assertSame(300 * self::GB, (int) $fresh->transfer_enable);
        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(TrafficTopup::STATUS_DEDUCTED, $record->status);
        $this->assertSame(TrafficTopup::REASON_SUPERSEDED, $record->close_reason);
        $this->assertSame(TrafficResetLog::SOURCE_ORDER, $record->closed_trigger);
    }

    public function test_t07_cover_matrix_new_base_is_authoritative(): void
    {
        // M-01 mandatory matrix: old 200 + 100 grant, new plan base
        // below / equal / above the old total — the database must
        // always land on the NEW base.
        foreach ([100, 200, 500] as $newBaseGb) {
            $planA = $this->makePlan(['name' => 'Cover A ' . $newBaseGb]);
            $user = $this->makeBuyer($planA);
            $this->buyTopup($user);
            $this->assertSame(300 * self::GB, (int) $this->freshUser($user)->transfer_enable);

            $planB = $this->makePlan([
                'transfer_enable' => $newBaseGb,
                'name' => 'Cover B ' . $newBaseGb,
            ]);
            $order = $this->makeOrder($this->freshUser($user), $planB, [
                'type' => Order::TYPE_NEW_PURCHASE,
                'period' => Plan::PERIOD_MONTHLY,
            ]);
            (new OrderService($order))->open();

            $this->assertSame(
                $newBaseGb * self::GB,
                (int) $this->freshUser($user)->transfer_enable,
                "new base {$newBaseGb}G"
            );
            $record = TrafficTopup::where('user_id', $user->id)->sole();
            $this->assertSame(TrafficTopup::STATUS_DEDUCTED, $record->status);
            $this->assertSame(TrafficTopup::REASON_SUPERSEDED, $record->close_reason);
        }
    }

    public function test_t07_onetime_purchase_lands_on_new_base(): void
    {
        // M-01 matrix, one-time cover path: buyByOneTime resets
        // first (ordinary settlement), then overwrites — the final
        // database value is the one-time plan's base.
        $planA = $this->makePlan();
        $user = $this->makeBuyer($planA);
        $this->buyTopup($user);

        $planB = $this->makePlan(['transfer_enable' => 300, 'name' => 'Topup OneTime 300']);
        $order = $this->makeOrder($this->freshUser($user), $planB, [
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_ONETIME,
        ]);
        (new OrderService($order))->open();

        $fresh = $this->freshUser($user);
        $this->assertSame($planB->id, (int) $fresh->plan_id);
        $this->assertSame(300 * self::GB, (int) $fresh->transfer_enable);
        $this->assertNull($fresh->expired_at);
        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(TrafficTopup::STATUS_DEDUCTED, $record->status);
    }

    public function test_t07_renewal_overwrite_closes_topup_then_gift_card_survives_reset(): void
    {
        // M-03: a renewal with a live expiry takes buyByPeriod's
        // no-reset branch — the TE overwrite must still close the
        // grant. Afterwards a gift-card increment is legitimate
        // quota, and the next reset must not eat it via a stale
        // 'applied' record (the R1 defect combination).
        $base = 200 * self::GB;
        $plan = $this->makePlan();
        $user = $this->makeBuyer($plan);
        $this->buyTopup($user);
        $this->assertSame($base + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);

        $renewal = $this->makeOrder($this->freshUser($user), $plan, [
            'type' => Order::TYPE_RENEWAL,
            'period' => Plan::PERIOD_MONTHLY,
        ]);
        (new OrderService($renewal))->open();

        $fresh = $this->freshUser($user);
        $this->assertSame($base, (int) $fresh->transfer_enable);
        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(TrafficTopup::STATUS_DEDUCTED, $record->status);
        $this->assertSame(TrafficTopup::REASON_SUPERSEDED, $record->close_reason);

        // Gift card +50G on the covered quota, then a normal reset:
        // nothing may be deducted — the grant record is closed.
        DB::table('v2_user')->where('id', $user->id)
            ->update(['transfer_enable' => $base + 50 * self::GB]);
        $this->assertTrue(app(TrafficResetService::class)
            ->performReset($this->freshUser($user), TrafficResetLog::SOURCE_CRON));
        $this->assertSame($base + 50 * self::GB, (int) $this->freshUser($user)->transfer_enable);
    }

    public function test_t07_reset_traffic_order_closes_topup_without_resurrection(): void
    {
        $plan = $this->makePlan();
        $base = 200 * self::GB;
        $user = $this->makeBuyer($plan, ['u' => 3 * self::GB, 'd' => 4 * self::GB]);
        $this->buyTopup($user);

        $order = $this->makeOrder($this->freshUser($user), $plan, [
            'period' => Plan::PERIOD_RESET_TRAFFIC,
        ]);
        (new OrderService($order))->open();

        $fresh = $this->freshUser($user);
        $this->assertSame($base, (int) $fresh->transfer_enable);
        $this->assertSame(0, (int) $fresh->u);
        $this->assertSame(0, (int) $fresh->d);
        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(TrafficTopup::STATUS_DEDUCTED, $record->status);
        $this->assertSame(self::TOPUP, (int) $record->deducted_amount);
        $this->assertSame(TrafficResetLog::SOURCE_ORDER, $record->closed_trigger);
    }

    // ---------------- T-08: surplus money-path guard ----------------

    /**
     * F-TP-24-08: surplus is observed through the public legacy
     * path that consumes it - OrderService::open() on a
     * pre-retirement order carrying surplus fields re-verifies the
     * recorded surplus, credits the re-verified amount to the user
     * balance and marks re-verified source orders DISCOUNTED.
     * Returns the balance credit open() applied.
     */
    private function openLegacySurplusOrder(User $user, Plan $plan, array $overrides): int
    {
        $order = $this->makeOrder($this->freshUser($user), $plan, $overrides);
        $before = (int) $this->freshUser($user)->balance;
        (new OrderService($order))->open();
        $this->assertSame(Order::STATUS_COMPLETED, (int) Order::findOrFail($order->id)->status);
        return (int) $this->freshUser($user)->balance - $before;
    }

    public function test_t08_onetime_surplus_excludes_topup(): void
    {
        $plan = $this->makePlan();
        $base = 200 * self::GB;
        $user = $this->makeUser([
            'plan_id' => $plan->id,
            'transfer_enable' => $base,
            'u' => 60 * self::GB,
            'd' => 40 * self::GB,
            'expired_at' => null,
        ]);
        DB::table('v2_user')->where('id', $user->id)
            ->update(['next_reset_at' => time() + 20 * 86400]);
        $onetime = $this->makeOrder($user, $plan, [
            'period' => Plan::PERIOD_ONETIME,
            'status' => Order::STATUS_COMPLETED,
            'total_amount' => 10000,
            'balance_amount' => 0,
        ]);
        $user = $this->freshUser($user);

        // TOPUP-PAID: the purchase must precede the subject orders
        // (an open order blocks topup order creation by design).
        $topup = $this->buyTopup($user);
        $this->assertSame($base + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);

        // Paid 10000 for 200 GiB, 100 GiB unused -> surplus 5000.
        // The legacy order records surplus_amount=5200 with
        // surplus_credit=1000 and total_amount=200, so open() must
        // credit min(1000, min(5200, 5000) - ((5200-1000) + 200))
        // = 600 exactly. Unguarded, the topup grant would enter
        // the valuation (surplus 6666) and the credit would be
        // 800; and the topup order must never be marked DISCOUNTED.
        $credit = $this->openLegacySurplusOrder($this->freshUser($user), $plan, [
            'total_amount' => 200,
            'surplus_amount' => 5200,
            'surplus_credit' => 1000,
            'surplus_order_ids' => [(int) $onetime->id, (int) $topup->id],
        ]);
        $this->assertSame(600, $credit);
        $this->assertSame(Order::STATUS_DISCOUNTED, (int) Order::findOrFail($onetime->id)->status);
        $this->assertSame(Order::STATUS_COMPLETED, (int) Order::findOrFail($topup->id)->status);
    }

    public function test_t08_expired_branch_surplus_unchanged_by_topup(): void
    {
        // Time-based branch, driven through open() like the
        // one-time branch above. Fixture: one backdated COMPLETED
        // monthly order of 1000 created 30 days ago, user expiry
        // +30 days -> re-verified surplus ~500; the legacy order
        // records surplus_amount=800 / surplus_credit=400 /
        // total_amount=0, so the credit must be ~100. If the
        // topup order (2 portions = 2000) leaked into the segment
        // sum, the recomputation would be ~1500 and the credit
        // would jump to the full 400.
        $plan = $this->makePlan();
        $backdated = time() - 30 * 86400;

        $mkSubject = function () use ($plan, $backdated): array {
            $user = $this->makeUser([
                'plan_id' => $plan->id,
                'transfer_enable' => 200 * self::GB,
                'u' => 10 * self::GB,
                'd' => 0,
                'expired_at' => time() + 30 * 86400,
            ]);
            DB::table('v2_user')->where('id', $user->id)
                ->update(['next_reset_at' => time() + 20 * 86400]);
            $source = $this->makeOrder($user, $plan, [
                'status' => Order::STATUS_COMPLETED,
                'total_amount' => 1000,
                'created_at' => $backdated,
                'updated_at' => $backdated,
            ]);
            return [$this->freshUser($user), $source];
        };

        [$control, $controlSource] = $mkSubject();
        $controlCredit = $this->openLegacySurplusOrder($control, $plan, [
            'period' => Plan::PERIOD_QUARTERLY,
            'total_amount' => 0,
            'surplus_amount' => 800,
            'surplus_credit' => 400,
            'surplus_order_ids' => [(int) $controlSource->id],
        ]);
        $this->assertEqualsWithDelta(100, $controlCredit, 3);
        $this->assertSame(Order::STATUS_DISCOUNTED, (int) Order::findOrFail($controlSource->id)->status);

        [$withTopup, $topupSource] = $mkSubject();
        $topup = $this->buyTopup($withTopup, 2);
        $topupCredit = $this->openLegacySurplusOrder($this->freshUser($withTopup), $plan, [
            'period' => Plan::PERIOD_QUARTERLY,
            'total_amount' => 0,
            'surplus_amount' => 800,
            'surplus_credit' => 400,
            'surplus_order_ids' => [(int) $topupSource->id, (int) $topup->id],
        ]);
        $this->assertEqualsWithDelta(100, $topupCredit, 3);
        $this->assertSame(Order::STATUS_DISCOUNTED, (int) Order::findOrFail($topupSource->id)->status);
        $this->assertSame(Order::STATUS_COMPLETED, (int) Order::findOrFail($topup->id)->status);
    }

    public function test_t09_stale_record_reconciled_before_new_purchase(): void
    {
        // Round-2 M-01, paid-era verdict: the anchor move does not
        // change the cycle identity (reset_count), so the stale
        // record still counts toward this cycle's cap — but it no
        // longer BLOCKS anything. The next grant first settles the
        // stale record exactly once (trigger order_reconcile), then
        // lands the new portion.
        $base = 200 * self::GB;
        $user = $this->makeBuyer();
        $this->buyTopup($user);

        $newCycleEnd = time() + 25 * 86400;
        DB::table('v2_traffic_topups')->where('user_id', $user->id)
            ->update(['cycle_end_at' => time() - 3600]);
        DB::table('v2_user')->where('id', $user->id)
            ->update(['next_reset_at' => $newCycleEnd]);

        $this->buyTopup($this->freshUser($user));
        $this->assertSame($base + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);
        $records = TrafficTopup::where('user_id', $user->id)->orderBy('id')->get();
        $this->assertCount(2, $records);
        $old = $records[0];
        $this->assertSame(TrafficTopup::STATUS_DEDUCTED, $old->status);
        $this->assertSame(TrafficTopup::TRIGGER_ORDER_RECONCILE, $old->closed_trigger);
        $this->assertSame(self::TOPUP, (int) $old->deducted_amount);
        $new = $records[1];
        $this->assertSame(TrafficTopup::STATUS_APPLIED, $new->status);
        $this->assertSame($newCycleEnd, (int) $new->cycle_end_at);
        $status = $this->topupService()->status($this->freshUser($user));
        $this->assertSame(2, $status['portions_used']);

        // A real reset opens a genuinely new cycle: the cap resets
        // and a further purchase lands in it.
        $this->assertTrue(app(TrafficResetService::class)->manualReset($this->freshUser($user)));
        $this->buyTopup($this->freshUser($user));
        $records = TrafficTopup::where('user_id', $user->id)->orderBy('id')->get();
        $this->assertCount(3, $records);
        $this->assertSame(
            (int) $this->freshUser($user)->reset_count,
            (int) $records[2]->cycle_reset_count
        );
    }
    public function test_t10_manual_reset_deducts_topup(): void
    {
        $base = 200 * self::GB;
        $user = $this->makeBuyer();
        $this->buyTopup($user);

        $this->assertTrue(app(TrafficResetService::class)
            ->manualReset($this->freshUser($user)));

        $fresh = $this->freshUser($user);
        $this->assertSame($base, (int) $fresh->transfer_enable);
        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(TrafficTopup::STATUS_DEDUCTED, $record->status);
        $this->assertSame(self::TOPUP, (int) $record->deducted_amount);
        $this->assertSame(TrafficTopup::REASON_RESET, $record->close_reason);
        $this->assertSame(TrafficResetLog::SOURCE_MANUAL, $record->closed_trigger);
    }

    // ---------------- R2 M-02: expired cycle cannot be re-claimed ----------------

    public function test_r2_m02_expired_cycle_blocks_purchase_until_reset_reanchors(): void
    {
        // Round-2 M-02, paid-era verdict: an expired-but-unreset
        // cycle refuses purchases with cycle_expired. A refused
        // purchase creates no order, settles nothing and grants
        // nothing — settlement belongs to the reset alone now (the
        // free claim's refuse-and-reconcile died with the claim).
        $base = 200 * self::GB;
        $user = $this->makeBuyer();
        $this->buyTopup($user);
        $this->assertSame($base + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);

        // The anchor lapses without a reset running (stuck reset
        // path): both the user anchor and the record's cycle end
        // are in the past, reset_count unchanged.
        DB::table('v2_user')->where('id', $user->id)
            ->update(['next_reset_at' => time() - 3600]);
        DB::table('v2_traffic_topups')->where('user_id', $user->id)
            ->update(['cycle_end_at' => time() - 3600]);

        $status = $this->topupService()->status($this->freshUser($user));
        $this->assertSame('ineligible', $status['state']);
        $this->assertSame('cycle_expired', $status['reason']);
        $this->assertPurchaseRefused($user, '周期已结束');
        $this->assertSame(
            1,
            Order::where('user_id', $user->id)->where('type', Order::TYPE_TRAFFIC_TOPUP)->count()
        );
        $this->assertSame($base + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);
        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(TrafficTopup::STATUS_APPLIED, $record->status);

        // After a real reset re-anchors the cycle, purchase works.
        $this->assertTrue(app(TrafficResetService::class)->manualReset($this->freshUser($user)));
        $this->buyTopup($this->freshUser($user));
        $this->assertSame($base + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);
        $this->assertSame(2, TrafficTopup::where('user_id', $user->id)->count());
    }
    public function test_r2_m04_zero_and_dangling_plan_defenses(): void
    {
        // Round-2 M-04: zero-traffic and dangling-plan users get
        // distinct, non-crashing refusal reasons (status and order
        // creation agree).
        $base = 200 * self::GB;

        $plan = $this->makePlan();
        $zeroTe = $this->makeBuyer($plan, ['transfer_enable' => 0]);
        $r = $this->topupService()->status($this->freshUser($zeroTe));
        $this->assertSame('ineligible', $r['state']);
        $this->assertSame('zero_traffic', $r['reason']);
        $this->assertSame(0, (int) $this->freshUser($zeroTe)->transfer_enable);
        $this->assertPurchaseRefused($zeroTe, '不支持流量追加');

        $ghost = $this->makeUser(['plan_id' => 999999]);
        $this->makeOrder($ghost, $plan, ['status' => Order::STATUS_COMPLETED]);
        $r = $this->topupService()->status($this->freshUser($ghost));
        $this->assertSame('plan_missing', $r['reason']);
        $this->assertSame(0, (int) $this->freshUser($ghost)->transfer_enable);
        $this->assertPurchaseRefused($ghost, '不支持流量追加');

        // plan_id NULL user with a purchase: the distinct no_plan
        // branch (a dangling non-null reference above is
        // plan_missing; a null reference never reaches it).
        $noPlan = $this->makeUser(['plan_id' => null]);
        $this->makeOrder($noPlan, $plan, ['status' => Order::STATUS_COMPLETED]);
        $r = $this->topupService()->status($this->freshUser($noPlan));
        $this->assertSame('no_plan', $r['reason']);

        // A user with no plan reference at all: the no_plan branch
        // fires before the purchase check — distinct, not a crash.
        // (no_purchase proper is T-06's case: plan set, no orders.)
        $never = $this->makeUser();
        $r = $this->topupService()->status($this->freshUser($never));
        $this->assertSame('no_plan', $r['reason']);
        $this->assertSame(0, (int) $this->freshUser($never)->transfer_enable);
    }
    public function test_r2_m05_surplus_never_negative_when_usage_exceeds_paid(): void
    {
        $plan = $this->makePlan();
        $base = 200 * self::GB;
        $user = $this->makeUser([
            'plan_id' => $plan->id,
            'transfer_enable' => $base,
            'u' => 150 * self::GB,
            'd' => 100 * self::GB, // 250G used > 200G paid
            'expired_at' => null,
        ]);
        DB::table('v2_user')->where('id', $user->id)
            ->update(['next_reset_at' => time() + 20 * 86400]);
        $onetime = $this->makeOrder($user, $plan, [
            'period' => Plan::PERIOD_ONETIME,
            'status' => Order::STATUS_COMPLETED,
            'total_amount' => 10000,
            'balance_amount' => 0,
        ]);

        // F-TP-24-08 (fourth call site): usage (250 GiB) exceeds
        // the paid quota (200 GiB), so the re-verified surplus is
        // 0 - never negative - and open() must apply no credit at
        // all, however large the legacy order's recorded surplus.
        $credit = $this->openLegacySurplusOrder($this->freshUser($user), $plan, [
            'total_amount' => 200,
            'surplus_amount' => 5200,
            'surplus_credit' => 1000,
            'surplus_order_ids' => [(int) $onetime->id],
        ]);
        $this->assertSame(0, $credit);
        $this->assertSame(0, (int) $this->freshUser($user)->balance);
    }

    // ---------------- R2 M-06: cache + vanished user ----------------

    public function test_r2_m06_settle_at_purchase_grant_clears_caches_after_commit(): void
    {
        // Round-3 M-06, paid-era successor of the settle-only claim
        // test: the reconciliation now runs inside grantPaidTopup(),
        // ahead of the new grant. The fixture record is constructed
        // directly (no purchase runs before it), so the only
        // invalidation callbacks in play are the settle's and the
        // grant's. Both must be commit-bound: stale cache entries
        // survive until the OUTERMOST commit and are gone
        // immediately after it.
        $base = 200 * self::GB;
        $user = $this->makeBuyer(null, ['transfer_enable' => $base + self::TOPUP]);
        TrafficTopup::create([
            'user_id' => $user->id,
            'plan_id' => $user->plan_id,
            'amount_bytes' => self::TOPUP,
            'cycle_reset_count' => (int) $user->reset_count,
            'cycle_end_at' => time() - 3600,
            'status' => TrafficTopup::STATUS_APPLIED,
            'closed_trigger' => null,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        DB::table('v2_user')->where('id', $user->id)
            ->update(['next_reset_at' => time() + 25 * 86400]);
        $user = $this->freshUser($user);

        DB::beginTransaction();
        Cache::put("user_traffic_{$user->id}", 'stale', 60);
        Cache::put("user_reset_status_{$user->id}", 'stale', 60);
        Cache::put("user_subscription_{$user->token}", 'stale', 60);

        $this->buyTopup($user);

        $this->assertSame('stale', Cache::get("user_traffic_{$user->id}"));
        $this->assertSame('stale', Cache::get("user_reset_status_{$user->id}"));
        $this->assertSame('stale', Cache::get("user_subscription_{$user->token}"));
        DB::commit();

        $this->assertNull(Cache::get("user_traffic_{$user->id}"));
        $this->assertNull(Cache::get("user_reset_status_{$user->id}"));
        $this->assertNull(Cache::get("user_subscription_{$user->token}"));

        // The stale record was settled by the grant and the new
        // portion landed on top: TE is base + the NEW portion.
        $this->assertSame($base + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);
        $records = TrafficTopup::where('user_id', $user->id)->orderBy('id')->get();
        $this->assertCount(2, $records);
        $this->assertSame(TrafficTopup::STATUS_DEDUCTED, $records[0]->status);
        $this->assertSame(TrafficTopup::TRIGGER_ORDER_RECONCILE, $records[0]->closed_trigger);
        $this->assertSame(self::TOPUP, (int) $records[0]->deducted_amount);
        $this->assertSame(TrafficTopup::STATUS_APPLIED, $records[1]->status);
        $this->assertNotNull($records[1]->order_id);
    }
    public function test_r3_m06_purchase_rollback_keeps_caches_and_record(): void
    {
        // Round-3 M-06 rollback half, paid-era: a purchase that is
        // rolled back at the outermost boundary must leave caches
        // AND the fixture record exactly as they were — the
        // afterCommit invalidations never fire, the settle never
        // persists, and the order creation itself is undone.
        $base = 200 * self::GB;
        $user = $this->makeBuyer(null, ['transfer_enable' => $base + self::TOPUP]);
        TrafficTopup::create([
            'user_id' => $user->id,
            'plan_id' => $user->plan_id,
            'amount_bytes' => self::TOPUP,
            'cycle_reset_count' => (int) $user->reset_count,
            'cycle_end_at' => time() - 3600,
            'status' => TrafficTopup::STATUS_APPLIED,
            'closed_trigger' => null,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        DB::table('v2_user')->where('id', $user->id)
            ->update(['next_reset_at' => time() + 25 * 86400]);
        $user = $this->freshUser($user);

        Cache::put("user_traffic_{$user->id}", 'stale', 60);
        Cache::put("user_reset_status_{$user->id}", 'stale', 60);
        Cache::put("user_subscription_{$user->token}", 'stale', 60);

        DB::beginTransaction();
        $this->buyTopup($user);
        DB::rollBack();

        $this->assertSame('stale', Cache::get("user_traffic_{$user->id}"));
        $this->assertSame('stale', Cache::get("user_reset_status_{$user->id}"));
        $this->assertSame('stale', Cache::get("user_subscription_{$user->token}"));
        $this->assertSame($base + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);
        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(TrafficTopup::STATUS_APPLIED, $record->status);
        $this->assertNull($record->closed_trigger);
        $this->assertSame(
            0,
            Order::where('user_id', $user->id)->where('type', Order::TYPE_TRAFFIC_TOPUP)->count()
        );
    }
    public function test_r2_m06_claim_for_vanished_user_returns_null(): void
    {
        $user = $this->makeBuyer();
        $ghost = $this->freshUser($user);
        DB::table('v2_user')->where('id', $user->id)->delete();

        $this->assertNull($this->topupService()->claim($ghost));
    }

    // ---------------- R2 M-09: migration not run ----------------

    public function test_r2_m09_missing_table_reports_unavailable_not_claimable(): void
    {
        $user = $this->makeBuyer();
        \Illuminate\Support\Facades\Schema::drop('v2_traffic_topups');

        $status = $this->topupService()->status($this->freshUser($user));
        $this->assertSame('ineligible', $status['state']);
        $this->assertSame('unavailable', $status['reason']);
        $this->assertFalse($status['eligible']);

        $result = $this->topupService()->claim($this->freshUser($user));
        $this->assertSame('unavailable', $result['reason']);
        $this->assertSame(200 * self::GB, (int) $this->freshUser($user)->transfer_enable);
    }
    // ---------------- R3: M-03-R1 same-cycle claim fact ----------------

    public function test_r3_m03r1_renewal_cover_closes_record_and_counts_toward_cap(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeBuyer($plan);
        $base = 200 * self::GB;
        $this->buyTopup($user);

        $order = $this->makeOrder($user, $plan, ['type' => Order::TYPE_RENEWAL]);
        (new OrderService($order))->open();

        $fresh = $this->freshUser($user);
        $this->assertSame($base, (int) $fresh->transfer_enable);
        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(TrafficTopup::STATUS_DEDUCTED, $record->status);
        $this->assertSame(TrafficTopup::REASON_SUPERSEDED, $record->close_reason);
        $this->assertSame(self::TOPUP, (int) $record->deducted_amount);
        // Paid-era verdict for the R3 M-03R1 family: a cover CLOSES
        // the paid record (close_reason superseded, no money
        // credited — topups are per-cycle by the product terms and
        // a cover starts a new quota). Bytes come back only to the
        // extent they exceed the new quota: a same-plan renewal
        // deducts the full portion (that is how TE returns to base),
        // an upgrade/assign overwrite absorbs it (deducted 0).
        // COVER-20261221: every repurchase now resets traffic, so the
        // cover also rolls the topup cycle — the closed record falls
        // in the previous cycle and the fresh cycle starts at zero
        // portions used. (The pre-COVER same-cycle cap counting no
        // longer applies: a cover is a newly paid period.)
        $status = $this->topupService()->status($fresh);
        $this->assertSame(0, $status['portions_used']);
        $this->buyTopup($fresh);
        $this->assertSame($base + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);
        $this->assertSame(2, TrafficTopup::where('user_id', $user->id)->count());

        // The gift-survives-reset half of the original verdict is
        // unchanged: after the reset the gifted bytes remain and
        // the second record's portion is deducted.
        DB::table('v2_user')->where('id', $user->id)
            ->update(['transfer_enable' => $base + self::TOPUP + 50 * self::GB]);
        $this->assertTrue(app(TrafficResetService::class)
            ->performReset($this->freshUser($user), TrafficResetLog::SOURCE_CRON));
        $fresh = $this->freshUser($user);
        $this->assertSame($base + 50 * self::GB, (int) $fresh->transfer_enable);

        // The reset opened a new cycle: the cap is fresh again.
        $this->buyTopup($fresh);
        $this->assertSame(
            $base + 50 * self::GB + self::TOPUP,
            (int) $this->freshUser($user)->transfer_enable
        );
        $this->assertSame(3, TrafficTopup::where('user_id', $user->id)->count());
    }
    public function test_r3_m03r1_upgrade_cover_closes_record_and_counts_toward_cap(): void
    {
        $planB = $this->makePlan(['transfer_enable' => 300]);
        $user = $this->makeBuyer();
        $this->buyTopup($user);

        $order = $this->makeOrder($user, $planB, ['type' => Order::TYPE_UPGRADE]);
        (new OrderService($order))->open();

        $fresh = $this->freshUser($user);
        $this->assertSame(300 * self::GB, (int) $fresh->transfer_enable);
        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(TrafficTopup::STATUS_DEDUCTED, $record->status);
        $this->assertSame(TrafficTopup::REASON_SUPERSEDED, $record->close_reason);
        // Paid-era verdict for the R3 M-03R1 family: a cover CLOSES
        // the paid record (superseded, 0 credited — topups are
        // per-cycle by the product terms and a cover starts a new
        // quota). COVER-20261221: the cover's traffic reset rolls the
        // topup cycle, so the closed record belongs to the previous
        // cycle and the fresh cycle starts at zero portions used.
        // Further purchases remain possible; the free-claim
        // one-per-cycle block is gone.
        $status = $this->topupService()->status($fresh);
        $this->assertSame(0, $status['portions_used']);
        $this->buyTopup($fresh);
        $this->assertSame(300 * self::GB + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);
        $this->assertSame(2, TrafficTopup::where('user_id', $user->id)->count());
    }
    public function test_r3_m03r1_admin_assign_closes_record_and_counts_toward_cap(): void
    {
        $planB = $this->makePlan(['transfer_enable' => 300]);
        $user = $this->makeBuyer();
        $this->buyTopup($user);

        app(\App\Services\UserService::class)->assignPlan($this->freshUser($user), $planB, 30);

        $fresh = $this->freshUser($user);
        $this->assertSame(300 * self::GB, (int) $fresh->transfer_enable);
        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(TrafficTopup::STATUS_DEDUCTED, $record->status);
        $this->assertSame(TrafficTopup::REASON_SUPERSEDED, $record->close_reason);
        // Paid-era verdict for the R3 M-03R1 family: a cover CLOSES
        // the paid record (superseded, 0 credited — topups are
        // per-cycle by the product terms and a cover starts a new
        // quota), and the closed record still counts toward this
        // cycle's purchase cap. Further purchases remain possible;
        // the free-claim one-per-cycle block is gone.
        // NOTE (COVER-20261221): an admin assign is not a purchase —
        // it closes the record via supersede without rolling the
        // topup cycle (no purchase traffic reset), so same-cycle cap
        // counting still applies here, unlike order repurchases.
        $status = $this->topupService()->status($fresh);
        $this->assertSame(1, $status['portions_used']);
        $this->buyTopup($fresh);
        $this->assertSame(300 * self::GB + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);
        $this->assertSame(2, TrafficTopup::where('user_id', $user->id)->count());
    }
    public function test_r3_m03r2_assign_plan_failure_rolls_back_close_and_cover(): void
    {
        // Inject a failure at save time — after the grant close,
        // before the cover can commit. M-03-R2: the close and the
        // cover must roll back together.
        $base = 200 * self::GB;
        $user = $this->makeBuyer();
        $this->buyTopup($user);
        $this->assertSame($base + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);

        $planB = $this->makePlan(['transfer_enable' => 500, 'name' => 'Topup Fail 500']);
        User::saving(function ($u) use ($user) {
            if ((int) $u->id === (int) $user->id) {
                throw new \RuntimeException('injected save failure (R3 M-03-R2)');
            }
        });
        try {
            app(\App\Services\UserService::class)
                ->assignPlan($this->freshUser($user), $planB, 30);
            $this->fail('assignPlan should have propagated the injected failure');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('injected save failure', $e->getMessage());
        }

        $fresh = $this->freshUser($user);
        $this->assertSame($base + self::TOPUP, (int) $fresh->transfer_enable);
        $this->assertNotSame($planB->id, (int) $fresh->plan_id);
        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(TrafficTopup::STATUS_APPLIED, $record->status);
    }

    public function test_r3_m02r1_two_resets_same_second_open_two_cycles(): void
    {
        // Acceptance row 4: consecutive legal resets at (nearly) the
        // same timestamp must not be permanently blocked by a
        // timestamp-based cycle identity — reset_count is a counter.
        $base = 200 * self::GB;
        $user = $this->makeBuyer();
        $this->buyTopup($user);
        $this->assertTrue(app(TrafficResetService::class)
            ->manualReset($this->freshUser($user)));
        $this->buyTopup($this->freshUser($user));
        $this->assertSame($base + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);
        $this->assertTrue(app(TrafficResetService::class)
            ->manualReset($this->freshUser($user)));
        $this->buyTopup($this->freshUser($user));
        $status = $this->topupService()->status($this->freshUser($user));
        $this->assertSame('purchasable', $status['state']);
        $this->assertSame(1, $status['portions_used']);
        $this->assertSame(3, TrafficTopup::where('user_id', $user->id)->count());
        $counts = TrafficTopup::where('user_id', $user->id)->orderBy('id')
            ->pluck('cycle_reset_count')->map(fn ($v) => (int) $v)->all();
        $this->assertSame([0, 1, 2], $counts);
    }
    public function test_r4_m02r1b_half_migration_claim_unavailable(): void
    {
        // R4 M-02-R1-B: only the FIRST half of the cycle migration
        // (column, no index) — and then neither half — must leave the
        // feature unavailable, never claimable, and claim() must not
        // attempt to write cycle_reset_count into a missing column.
        $user = $this->makeBuyer();
        $teBefore = (int) $this->freshUser($user)->transfer_enable;

        \Illuminate\Support\Facades\Schema::table('v2_traffic_topups', function ($t) {
            $t->dropIndex('v2_traffic_topups_user_id_cycle_reset_count_index');
        });
        $st = $this->topupService()->status($this->freshUser($user));
        $this->assertSame('unavailable', $st['reason']);
        $this->assertSame('ineligible', $st['state']);
        $cl = $this->topupService()->claim($this->freshUser($user));
        $this->assertSame('unavailable', $cl['reason']);
        $this->assertSame(0, TrafficTopup::where('user_id', $user->id)->count());
        $this->assertSame($teBefore, (int) $this->freshUser($user)->transfer_enable);

        \Illuminate\Support\Facades\Schema::table('v2_traffic_topups', function ($t) {
            $t->dropColumn('cycle_reset_count');
        });
        $st2 = $this->topupService()->status($this->freshUser($user));
        $this->assertSame('unavailable', $st2['reason']);
        $cl2 = $this->topupService()->claim($this->freshUser($user));
        $this->assertSame('unavailable', $cl2['reason']);
        $this->assertSame(0, TrafficTopup::where('user_id', $user->id)->count());
        // Non-topup paths stay normal in the half-migrated state.
        $this->assertSame($teBefore, (int) $this->freshUser($user)->transfer_enable);
        $this->assertNotNull($this->freshUser($user)->plan);
    }

    public function test_r4_m03r2_save_false_rolls_back_close_cover_and_keeps_cache(): void
    {
        // R4 M-03-R2-A: a saving listener returning false cancels the
        // Eloquent save WITHOUT throwing. The cover must abort and
        // roll back as a whole: TE, plan_id, the applied record, the
        // CALLER instance and the caches all keep pre-cover state.
        $base = 200 * self::GB;
        $user = $this->makeBuyer();
        $this->buyTopup($user);
        $this->assertSame($base + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);
        $planB = $this->makePlan(['transfer_enable' => 500, 'name' => 'Topup R4 Fail 500']);

        \Illuminate\Support\Facades\Cache::put("user_traffic_{$user->id}", 'stale', 600);
        \Illuminate\Support\Facades\Cache::put("user_reset_status_{$user->id}", 'stale', 600);
        \Illuminate\Support\Facades\Cache::put("user_subscription_{$user->token}", 'stale', 600);

        User::saving(function ($u) use ($user) {
            if ((int) $u->id === (int) $user->id) {
                return false; // cancel save, no exception
            }
        });
        $caller = $this->freshUser($user);
        try {
            app(\App\Services\UserService::class)->assignPlan($caller, $planB, 30);
            $this->fail('assignPlan should have aborted on save() === false');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('套餐覆盖保存失败', $e->getMessage());
        }
        $fresh = $this->freshUser($user);
        $this->assertSame($base + self::TOPUP, (int) $fresh->transfer_enable);
        $this->assertNotSame($planB->id, (int) $fresh->plan_id);
        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(TrafficTopup::STATUS_APPLIED, $record->status);
        // Caller instance was NOT synced to a cover that never saved.
        $this->assertNotSame($planB->id, (int) $caller->plan_id);
        $this->assertSame($base + self::TOPUP, (int) $caller->transfer_enable);
        // Rolled back: no afterCommit invalidation may have fired.
        $this->assertSame('stale', \Illuminate\Support\Facades\Cache::get("user_traffic_{$user->id}"));
        $this->assertSame('stale', \Illuminate\Support\Facades\Cache::get("user_reset_status_{$user->id}"));
        $this->assertSame('stale', \Illuminate\Support\Facades\Cache::get("user_subscription_{$user->token}"));
    }

    public function test_r4_m06_cover_clears_caches_with_applied_record(): void
    {
        $user = $this->makeBuyer();
        $this->buyTopup($user);
        $planB = $this->makePlan(['transfer_enable' => 500, 'name' => 'Topup R4 Cache 500']);
        \Illuminate\Support\Facades\Cache::put("user_traffic_{$user->id}", 'stale', 600);
        \Illuminate\Support\Facades\Cache::put("user_reset_status_{$user->id}", 'stale', 600);
        \Illuminate\Support\Facades\Cache::put("user_subscription_{$user->token}", 'stale', 600);
        app(\App\Services\UserService::class)->assignPlan($this->freshUser($user), $planB, 30);
        $this->assertNull(\Illuminate\Support\Facades\Cache::get("user_traffic_{$user->id}"));
        $this->assertNull(\Illuminate\Support\Facades\Cache::get("user_reset_status_{$user->id}"));
        $this->assertNull(\Illuminate\Support\Facades\Cache::get("user_subscription_{$user->token}"));
    }

    public function test_r4_m06_cover_clears_caches_without_applied_record(): void
    {
        // R4 M-06-R1-A: closed == 0 (no grant was ever claimed) must
        // NOT suppress invalidation when the cover changed TE/plan.
        $user = $this->makeBuyer();
        $planB = $this->makePlan(['transfer_enable' => 500, 'name' => 'Topup R4 Cache0 500']);
        \Illuminate\Support\Facades\Cache::put("user_traffic_{$user->id}", 'stale', 600);
        \Illuminate\Support\Facades\Cache::put("user_reset_status_{$user->id}", 'stale', 600);
        \Illuminate\Support\Facades\Cache::put("user_subscription_{$user->token}", 'stale', 600);
        app(\App\Services\UserService::class)->assignPlan($this->freshUser($user), $planB, 30);
        $this->assertSame(500 * self::GB, (int) $this->freshUser($user)->transfer_enable);
        $this->assertNull(\Illuminate\Support\Facades\Cache::get("user_traffic_{$user->id}"));
        $this->assertNull(\Illuminate\Support\Facades\Cache::get("user_reset_status_{$user->id}"));
        $this->assertNull(\Illuminate\Support\Facades\Cache::get("user_subscription_{$user->token}"));
    }
    // ---------------- R5 M-05-R1-B ----------------

    public function test_r5_m05r1b_surplus_after_failed_cover_matches_control(): void
    {
        // R5 M-05-R1-B-R4 (evidence completion, no implementation
        // change): a one-time-plan user whose admin plan cover was
        // injected with a save-false failure (and rolled back) must
        // produce, through the REAL public surplus path
        // (OrderService::open() re-verifying a legacy order's
        // recorded surplus), exactly the same applied credit and
        // related balances as an identical control user who never
        // went through the failed cover. (F-TP-24-08: the previous
        // version reached the protected computation through
        // ReflectionMethod; the observable effects of open() -
        // credit applied, source orders discounted - are what is
        // compared now.)
        $mkSubject = function (): User {
            $plan = $this->makePlan();
            $user = $this->makeUser([
                'plan_id' => $plan->id,
                'transfer_enable' => 200 * self::GB,
                'u' => 60 * self::GB,
                'd' => 40 * self::GB,
                'expired_at' => null,
            ]);
            DB::table('v2_user')->where('id', $user->id)
                ->update(['next_reset_at' => time() + 20 * 86400]);
            $this->makeOrder($user, $plan, [
                'period' => Plan::PERIOD_ONETIME,
                'status' => Order::STATUS_COMPLETED,
                'total_amount' => 10000,
                'balance_amount' => 0,
            ]);
            $user = $this->freshUser($user);
            $this->buyTopup($user);
            $this->assertSame(200 * self::GB + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);
            return $this->freshUser($user);
        };

        $surplusOf = function (User $user): array {
            $source = Order::where('user_id', $user->id)
                ->where('period', Plan::PERIOD_ONETIME)
                ->where('status', Order::STATUS_COMPLETED)
                ->firstOrFail();
            $topup = Order::where('user_id', $user->id)
                ->where('type', Order::TYPE_TRAFFIC_TOPUP)
                ->firstOrFail();
            // One-time surplus is a deterministic 5000 (10000 paid
            // for 200 GiB, 100 GiB used); with the legacy record
            // below, open() must apply exactly 600 of credit (see
            // the T-08 one-time arithmetic).
            $credit = $this->openLegacySurplusOrder($this->freshUser($user), $user->plan, [
                'total_amount' => 200,
                'surplus_amount' => 5200,
                'surplus_credit' => 1000,
                'surplus_order_ids' => [(int) $source->id, (int) $topup->id],
            ]);
            $fresh = $this->freshUser($user);
            return [
                'surplus_credit_applied' => $credit,
                'transfer_enable' => (int) $fresh->transfer_enable,
                'balance' => (int) $fresh->balance,
                'record_status' => TrafficTopup::where('user_id', $user->id)->sole()->status,
                'source_status' => (int) Order::findOrFail($source->id)->status,
                'topup_status' => (int) Order::findOrFail($topup->id)->status,
            ];
        };

        // Control: no failed cover.
        $control = $surplusOf($mkSubject());
        $this->assertSame(600, $control['surplus_credit_applied']);

        // Subject: save-false admin cover injection -> rollback.
        $subject = $mkSubject();
        $planB = $this->makePlan(['transfer_enable' => 500, 'name' => 'Topup R5 Fail 500']);
        // One-shot: the injected failure must fire exactly once
        // (the assignPlan save) and then disarm itself, so the
        // legitimate saves later in this test (open()) are not
        // blocked by the injection.
        $saveArmed = true;
        User::saving(function ($u) use ($subject, &$saveArmed) {
            if ($saveArmed && (int) $u->id === (int) $subject->id) {
                $saveArmed = false;
                return false;
            }
        });
        try {
            app(\App\Services\UserService::class)
                ->assignPlan($this->freshUser($subject), $planB, 30);
            $this->fail('assignPlan should have aborted on save() === false');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('套餐覆盖保存失败', $e->getMessage());
        }
        // Rollback confirmed before the surplus run.
        $rolled = $this->freshUser($subject);
        $this->assertSame(200 * self::GB + self::TOPUP, (int) $rolled->transfer_enable);
        $this->assertNotSame($planB->id, (int) $rolled->plan_id);

        $after = $surplusOf($subject);
        $this->assertSame($control, $after);
    }
}

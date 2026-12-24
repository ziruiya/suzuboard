<?php

namespace Tests\Feature\Traffic;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\Plan;
use App\Models\TrafficTopup;
use App\Models\User;
use App\Services\OrderService;
use App\Services\TrafficResetService;
use App\Services\TrafficTopupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * TOPUP-PAID-20261212: the purchase-side contract of the paid
 * traffic topup (¥10 per 100 GiB portion).
 *
 * Covered here (the grant/settle behaviour itself lives in
 * TrafficTopupTest): order shape and pricing, refusal paths,
 * payment-evidence discipline, the per-cycle portion cap, balance
 * coverage, multi-portion settlement, grant-failure behaviour, and
 * the surplus exclusion of the new order type.
 */
class TrafficTopupPurchaseTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1073741824;
    private const TOPUP = 100 * self::GB;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
    }

    private int $seq = 0;

    private function makePlan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            // R2-P2-002 rework (F-D-01-18): pin the reset method
            // explicitly. This helper previously relied on the
            // v2_plan.reset_traffic_method DB default(0); F-D-01-18
            // removed that default because null is the
            // FOLLOW_SYSTEM sentinel, so an unset column now reads
            // back null and TrafficResetService requires a usable
            // system Setting (absent in this test environment) and
            // throws 'Traffic reset policy unavailable'. The old
            // default 0 is exactly Plan::RESET_TRAFFIC_FIRST_DAY_MONTH,
            // so setting it explicitly reproduces the identical
            // scenario this suite always ran; callers may still
            // override it via $overrides.
            'reset_traffic_method' => Plan::RESET_TRAFFIC_FIRST_DAY_MONTH,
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
            'email' => "pp{$n}@example.test",
            'password' => bcrypt('password'),
            'token' => 'pp-token-' . $n . '-' . bin2hex(random_bytes(4)),
            'uuid' => 'pp-uuid-' . $n . '-' . bin2hex(random_bytes(4)),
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

    private function completeOrder(User $user, Plan $plan): Order
    {
        return Order::forceCreate([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'period' => Plan::PERIOD_MONTHLY,
            'type' => Order::TYPE_NEW_PURCHASE,
            'status' => Order::STATUS_COMPLETED,
            'total_amount' => 1000,
            'trade_no' => 'PP' . (++$this->seq) . bin2hex(random_bytes(4)),
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    private function makeBuyer(?Plan $plan = null, array $userOverrides = []): User
    {
        $plan = $plan ?? $this->makePlan();
        $user = $this->makeUser(array_merge(['plan_id' => $plan->id], $userOverrides));
        $this->completeOrder($user, $plan);
        return $user;
    }

    private function freshUser(User $user): User
    {
        return User::findOrFail($user->id);
    }

    private function payInFull(Order $order, string $callback = 'PP-CB'): void
    {
        $this->assertTrue((new OrderService($order))->paid($callback . '-' . $order->trade_no, ['trade_no' => $order->trade_no, 'paid_amount_cents' => (int) $order->total_amount + (int) ($order->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame(
            Order::STATUS_COMPLETED,
            (int) Order::findOrFail($order->id)->status
        );
    }

    // ---------------- order shape ----------------

    public function test_order_shape_price_and_no_grant_before_payment(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeBuyer($plan);
        $base = 200 * self::GB;

        $order = OrderService::createTopupOrder($this->freshUser($user), 3);

        $this->assertSame(Order::TYPE_TRAFFIC_TOPUP, (int) $order->type);
        $this->assertSame(Plan::PERIOD_TRAFFIC_TOPUP, $order->period);
        $this->assertSame(3 * TrafficTopupService::PRICE_CENTS_PER_PORTION, (int) $order->total_amount);
        $this->assertSame(3000, (int) $order->total_amount);
        $this->assertSame(3, (int) $order->topup_portions);
        $this->assertSame((int) $plan->id, (int) $order->plan_id);
        $this->assertSame(Order::STATUS_PENDING, (int) $order->status);
        // Creating the order grants nothing.
        $this->assertSame($base, (int) $this->freshUser($user)->transfer_enable);
        $this->assertSame(0, TrafficTopup::where('user_id', $user->id)->count());
    }

    public function test_portions_must_be_within_bounds(): void
    {
        $user = $this->makeBuyer();
        foreach ([0, -1, TrafficTopupService::MAX_PURCHASE_PORTIONS_PER_CYCLE + 1] as $bad) {
            try {
                OrderService::createTopupOrder($this->freshUser($user), $bad);
                $this->fail("portions={$bad} should have been refused");
            } catch (ApiException $e) {
                $this->assertStringContainsString('份数', $e->getMessage());
            }
        }
        $this->assertSame(
            0,
            Order::where('user_id', $user->id)->where('type', Order::TYPE_TRAFFIC_TOPUP)->count()
        );
    }

    public function test_http_purchase_validates_portions(): void
    {
        $user = $this->makeBuyer();
        $headers = ['Authorization' => 'Bearer ' . $user->createToken('pp-test')->plainTextToken];
        // F-TP-24-02: a 422 alone does not pin the refusal path's
        // no-side-effect property. After every rejected request:
        // no topup order created, no topup record granted, and the
        // user's transfer_enable and balance untouched.
        $assertNoSideEffects = function () use ($user): void {
            $this->assertSame(
                0,
                Order::where('user_id', $user->id)->where('type', Order::TYPE_TRAFFIC_TOPUP)->count()
            );
            $this->assertSame(0, TrafficTopup::where('user_id', $user->id)->count());
            $fresh = $this->freshUser($user);
            $this->assertSame(200 * self::GB, (int) $fresh->transfer_enable);
            $this->assertSame(0, (int) $fresh->balance);
        };
        $assertNoSideEffects();
        $this->postJson('/api/v1/user/trafficTopup/purchase', ['portions' => 0], $headers)
            ->assertStatus(422);
        $assertNoSideEffects();
        $this->postJson('/api/v1/user/trafficTopup/purchase', ['portions' => 11], $headers)
            ->assertStatus(422);
        $assertNoSideEffects();
        $this->postJson('/api/v1/user/trafficTopup/purchase', [], $headers)
            ->assertStatus(422);
        $assertNoSideEffects();
    }

    // ---------------- payment discipline ----------------

    public function test_cancelled_order_never_grants(): void
    {
        $user = $this->makeBuyer();
        $order = OrderService::createTopupOrder($this->freshUser($user), 1);

        $this->assertTrue((new OrderService($order))->cancel());
        $this->assertSame(
            OrderService::PAYMENT_CANCELLED,
            (new OrderService(Order::findOrFail($order->id)))
                ->applyPayment('PP-CB-' . $order->trade_no)
        );
        $this->assertSame(200 * self::GB, (int) $this->freshUser($user)->transfer_enable);
        $this->assertSame(0, TrafficTopup::where('user_id', $user->id)->count());
    }

    public function test_payment_evidence_amount_mismatch_blocks_grant(): void
    {
        $user = $this->makeBuyer();
        $order = OrderService::createTopupOrder($this->freshUser($user), 1);

        // A gateway callback reporting the wrong amount is rejected
        // by the shared payment-evidence contract: the order stays
        // PENDING and nothing is granted.
        $result = (new OrderService($order))->applyPayment('PP-CB-BAD', [
            'trade_no' => $order->trade_no,
            'paid_currency' => 'CNY',
            'paid_amount_cents' => 999,
        ]);
        $this->assertSame(OrderService::PAYMENT_FAILED, $result);
        $this->assertSame(Order::STATUS_PENDING, (int) Order::findOrFail($order->id)->status);
        $this->assertSame(0, TrafficTopup::where('user_id', $user->id)->count());

        // The correct callback afterwards still completes the order
        // and grants exactly one portion.
        $result = (new OrderService($order))->applyPayment('PP-CB-GOOD', [
            'trade_no' => $order->trade_no,
            'paid_currency' => 'CNY',
            'paid_amount_cents' => 1000,
        ]);
        $this->assertSame(OrderService::PAYMENT_APPLIED, $result);
        $this->assertSame(200 * self::GB + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);
        $this->assertSame(1, TrafficTopup::where('user_id', $user->id)->count());
    }

    public function test_balance_covered_purchase_grants_on_paid(): void
    {
        // Balance covers the whole price: creation records the split
        // without deducting (BALANCE-CAP-20261221); checkout settlement
        // takes the money, then the free-process path completes with
        // paid() and no gateway evidence.
        $user = $this->makeBuyer(null, ['balance' => 2500]);
        $order = OrderService::createTopupOrder($this->freshUser($user), 2);
        $this->assertSame(0, (int) $order->total_amount);
        $this->assertSame(2000, (int) $order->balance_amount);
        $this->assertSame(2500, (int) $this->freshUser($user)->balance);

        (new OrderService($order))->settleBalanceAtCheckout();
        $this->assertSame(500, (int) $this->freshUser($user)->balance);

        $this->payInFull($order);
        $this->assertSame(200 * self::GB + 2 * self::TOPUP, (int) $this->freshUser($user)->transfer_enable);
        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(2 * self::TOPUP, (int) $record->amount_bytes);
    }

    // ---------------- cap ----------------

    public function test_cap_enforced_across_orders_and_cycles(): void
    {
        $user = $this->makeBuyer();
        $max = TrafficTopupService::MAX_PURCHASE_PORTIONS_PER_CYCLE;

        $this->payInFull(OrderService::createTopupOrder($this->freshUser($user), 6));
        $this->payInFull(OrderService::createTopupOrder($this->freshUser($user), $max - 6));

        $status = app(TrafficTopupService::class)->status($this->freshUser($user));
        $this->assertSame('cap_reached', $status['state']);
        $this->assertSame($max, $status['portions_used']);
        $this->assertSame(0, $status['portions_remaining']);
        $this->assertTrue($status['claimed']);

        try {
            OrderService::createTopupOrder($this->freshUser($user), 1);
            $this->fail('purchase beyond the cap should have been refused');
        } catch (ApiException $e) {
            $this->assertStringContainsString('已达上限', $e->getMessage());
        }

        // A reset opens a new cycle with a fresh cap.
        $this->assertTrue(app(TrafficResetService::class)->manualReset($this->freshUser($user)));
        $status = app(TrafficTopupService::class)->status($this->freshUser($user));
        $this->assertSame('purchasable', $status['state']);
        $this->assertSame(0, $status['portions_used']);
        $this->payInFull(OrderService::createTopupOrder($this->freshUser($user), 1));
        $this->assertSame(200 * self::GB + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);
    }

    public function test_pending_order_blocks_second_create_until_it_resolves(): void
    {
        $user = $this->makeBuyer();
        $order = OrderService::createTopupOrder($this->freshUser($user), 1);
        try {
            OrderService::createTopupOrder($this->freshUser($user), 1);
            $this->fail('second create with an open order should have been refused');
        } catch (ApiException $e) {
            $this->assertStringContainsString('未付款或开通中的订单', $e->getMessage());
        }
        $this->assertTrue((new OrderService($order))->cancel());
        $this->payInFull(OrderService::createTopupOrder($this->freshUser($user), 1));
        $this->assertSame(200 * self::GB + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);
    }

    // ---------------- settlement & money path ----------------

    public function test_multiportion_record_settles_as_one_at_reset(): void
    {
        $user = $this->makeBuyer();
        $this->payInFull(OrderService::createTopupOrder($this->freshUser($user), 3));

        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(3 * self::TOPUP, (int) $record->amount_bytes);

        $this->assertTrue(app(TrafficResetService::class)
            ->performReset($this->freshUser($user), \App\Models\TrafficResetLog::SOURCE_CRON));
        $this->assertSame(200 * self::GB, (int) $this->freshUser($user)->transfer_enable);
        $record->refresh();
        $this->assertSame(TrafficTopup::STATUS_DEDUCTED, $record->status);
        $this->assertSame(3 * self::TOPUP, (int) $record->deducted_amount);
    }

    public function test_topup_order_is_invisible_to_surplus_valuation(): void
    {
        // F-TP-24-03: this used to call the protected
        // OrderService::getSurplusValue() through ReflectionMethod,
        // coupling the test to a private implementation name. The
        // surplus value is now observed through the public legacy
        // path that actually consumes it: OrderService::open() on
        // a pre-retirement order carrying surplus fields re-verifies
        // the recorded surplus and (a) credits the re-verified
        // amount to the user balance and (b) marks the re-verified
        // source orders DISCOUNTED. Both effects are exact
        // functions of the recomputed surplus.
        //
        // Fixture arithmetic (time-based branch): one backdated
        // COMPLETED monthly order of 1000 created 30 days ago, user
        // expiry +30 days -> ratio ~0.5 -> re-verified surplus ~500.
        // The legacy order records surplus_amount=800 with
        // surplus_credit=400 and total_amount=0, so open() must
        // credit min(400, min(800, ~500) - (800 - 400)) = ~100.
        // If the topup order (2 portions = 2000) leaked into the
        // segment sum, the recomputation would be ~1500 and the
        // credit would jump to the full 400; if it leaked into the
        // re-verified ids, the topup order itself would be marked
        // DISCOUNTED. Both leaks are pinned below.
        $plan = $this->makePlan();
        $backdated = time() - 30 * 86400;

        $mkSubject = function () use ($plan, $backdated) {
            $user = $this->makeUser([
                'plan_id' => $plan->id,
                'u' => 10 * self::GB, 'd' => 0,
            ]);
            $source = Order::forceCreate([
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'period' => Plan::PERIOD_MONTHLY,
                'type' => Order::TYPE_NEW_PURCHASE,
                'status' => Order::STATUS_COMPLETED,
                'total_amount' => 1000,
                'trade_no' => 'PP-BD-' . bin2hex(random_bytes(4)),
                'created_at' => $backdated,
                'updated_at' => $backdated,
            ]);
            return [$user, $source];
        };

        $openLegacy = function (User $user, array $createdIds) use ($plan): int {
            $order = Order::forceCreate([
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'period' => Plan::PERIOD_QUARTERLY,
                'type' => Order::TYPE_UPGRADE,
                'status' => Order::STATUS_PROCESSING,
                'total_amount' => 0,
                'trade_no' => 'PP-LEG-' . bin2hex(random_bytes(4)),
                'surplus_amount' => 800,
                'surplus_credit' => 400,
                'surplus_order_ids' => $createdIds,
                'created_at' => time(),
                'updated_at' => time(),
            ]);
            $before = (int) $this->freshUser($user)->balance;
            (new OrderService($order))->open();
            $this->assertSame(Order::STATUS_COMPLETED, (int) Order::findOrFail($order->id)->status);
            return (int) $this->freshUser($user)->balance - $before;
        };

        [$control, $controlSource] = $mkSubject();
        $controlCredit = $openLegacy($this->freshUser($control), [(int) $controlSource->id]);
        $this->assertEqualsWithDelta(100, $controlCredit, 3);
        $this->assertSame(Order::STATUS_DISCOUNTED, (int) Order::findOrFail($controlSource->id)->status);

        [$withTopup, $topupSource] = $mkSubject();
        $this->payInFull(OrderService::createTopupOrder($this->freshUser($withTopup), 2));
        $topupOrderId = (int) Order::where('user_id', $withTopup->id)
            ->where('type', Order::TYPE_TRAFFIC_TOPUP)->value('id');
        $topupCredit = $openLegacy($this->freshUser($withTopup), [(int) $topupSource->id, $topupOrderId]);
        $this->assertEqualsWithDelta(100, $topupCredit, 3);
        $this->assertSame(Order::STATUS_DISCOUNTED, (int) Order::findOrFail($topupSource->id)->status);
        $this->assertSame(Order::STATUS_COMPLETED, (int) Order::findOrFail($topupOrderId)->status);
    }

    public function test_grant_failure_keeps_order_processing_for_retry(): void
    {
        // A PROCESSING topup order whose snapshot is corrupt
        // (portions 0) must fail the open WITHOUT completing: the
        // order stays PROCESSING (retryable via the processing
        // sweep), no record is written, TE is untouched.
        $user = $this->makeBuyer();
        $order = Order::forceCreate([
            'user_id' => $user->id,
            'plan_id' => $user->plan_id,
            'period' => Plan::PERIOD_TRAFFIC_TOPUP,
            'type' => Order::TYPE_TRAFFIC_TOPUP,
            'status' => Order::STATUS_PROCESSING,
            'total_amount' => 1000,
            'topup_portions' => 0,
            'trade_no' => 'PP-BAD-' . bin2hex(random_bytes(4)),
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        try {
            (new OrderService($order))->open();
            $this->fail('open() should have failed for a zero-portion topup order');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('流量追加发放失败', $e->getMessage());
        }
        $this->assertSame(Order::STATUS_PROCESSING, (int) Order::findOrFail($order->id)->status);
        $this->assertSame(0, TrafficTopup::where('user_id', $user->id)->count());
        $this->assertSame(200 * self::GB, (int) $this->freshUser($user)->transfer_enable);
    }

    // ---------------- cycle-end purchase guard ----------------
    // TOPUP-CYCLE-GUARD-20261212 (owner ruling 2026-12-12, item
    // 5): while the cycle has less than 24h left, order creation
    // is refused server-side with the 'cycle_ending' verdict;
    // exactly 24h remaining is still purchasable ("< 24h" is the
    // ban). The guard judges only the clock: the cycle's records,
    // the cap count and the grant path are untouched by it.

    public function test_cycle_guard_boundary_predicate_is_strictly_less_than_24h(): void
    {
        // The exact boundary cannot be hit through eligibility:
        // the service reads time() itself, and a wall-clock test
        // that sets the anchor to now+24h already stands at
        // 23:59:59.x by the time the check runs. The boundary is
        // therefore probed exactly on the pure predicate the
        // service consults, and end-to-end with slack anchors in
        // the neighbouring tests.
        $now = 1_800_000_000;
        $guard = TrafficTopupService::CYCLE_END_PURCHASE_GUARD_SECONDS;
        $this->assertSame(86400, $guard);
        // Exactly 24h remaining: NOT inside the window — purchasable.
        $this->assertFalse(TrafficTopupService::cycleEndGuardApplies($now + $guard, $now));
        // One second inside the window: banned.
        $this->assertTrue(TrafficTopupService::cycleEndGuardApplies($now + $guard - 1, $now));
        // 23:59 remaining: banned.
        $this->assertTrue(TrafficTopupService::cycleEndGuardApplies($now + 23 * 3600 + 59 * 60, $now));
        // 24h + 1s remaining: purchasable.
        $this->assertFalse(TrafficTopupService::cycleEndGuardApplies($now + $guard + 1, $now));
        // A passed anchor is inside the window too (eligibility
        // reports it as cycle_expired first — ordering lives in
        // eligibilityReason(), probed in TrafficTopupTest T-06).
        $this->assertTrue(TrafficTopupService::cycleEndGuardApplies($now - 1, $now));
    }

    public function test_purchase_refused_inside_cycle_end_guard_window(): void
    {
        $anchor = time() + 3600; // one hour left in the cycle
        $user = $this->makeBuyer();
        // Pin the anchor through the query builder: the user
        // observer recomputes next_reset_at on save, so a
        // creation-time value would not survive (the pinning
        // discipline TrafficTopupTest's makeBuyer documents).
        DB::table('v2_user')->where('id', $user->id)
            ->update(['next_reset_at' => $anchor]);
        $service = app(TrafficTopupService::class);

        // The status block carries the verdict plus the cycle end
        // (the moment the next cycle opens purchasing again) for
        // the frontend card.
        $status = $service->status($this->freshUser($user));
        $this->assertSame('cycle_ending', $status['state']);
        $this->assertFalse($status['eligible']);
        $this->assertSame('cycle_ending', $status['reason']);
        $this->assertSame($anchor, $status['cycle_end_at']);
        $this->assertNotNull($status['cycle_end_text']);
        $this->assertSame(0, $status['portions_used']);
        $this->assertSame(
            TrafficTopupService::MAX_PURCHASE_PORTIONS_PER_CYCLE,
            $status['portions_remaining']
        );

        // The purchase qualification itself refuses — this is the
        // check createTopupOrder() runs under the user row lock,
        // so no caller-supplied value can talk its way past it.
        $this->assertSame(
            'cycle_ending',
            $service->purchaseEligibilityReason($this->freshUser($user), 1)
        );
        try {
            OrderService::createTopupOrder($this->freshUser($user), 1);
            $this->fail('purchase inside the guard window should have been refused');
        } catch (ApiException $e) {
            $this->assertStringContainsString('即将结束', $e->getMessage());
        }

        // The HTTP entry refuses the same way (400 + the refusal
        // message), and nothing was created or granted.
        $headers = ['Authorization' => 'Bearer ' . $user->createToken('cg-test')->plainTextToken];
        $response = $this->postJson('/api/v1/user/trafficTopup/purchase', ['portions' => 1], $headers);
        $response->assertStatus(400);
        $this->assertStringContainsString('即将结束', (string) $response->json('message'));
        $this->assertSame(
            0,
            Order::where('user_id', $user->id)->where('type', Order::TYPE_TRAFFIC_TOPUP)->count()
        );
        $this->assertSame(0, TrafficTopup::where('user_id', $user->id)->count());
        $this->assertSame(200 * self::GB, (int) $this->freshUser($user)->transfer_enable);
    }

    public function test_purchase_allowed_just_outside_guard_window(): void
    {
        // 25h remaining: one hour beyond the boundary. (The exact
        // 24h point itself is probed on the predicate above —
        // wall-clock eligibility cannot land on it, see there.)
        $user = $this->makeBuyer();
        DB::table('v2_user')->where('id', $user->id)
            ->update(['next_reset_at' => time() + 25 * 3600]);
        $service = app(TrafficTopupService::class);

        $status = $service->status($this->freshUser($user));
        $this->assertSame('purchasable', $status['state']);
        $this->assertNull($service->purchaseEligibilityReason($this->freshUser($user), 1));

        $this->payInFull(OrderService::createTopupOrder($this->freshUser($user), 1));
        $this->assertSame(200 * self::GB + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);
        $this->assertSame(1, TrafficTopup::where('user_id', $user->id)->count());
    }

    public function test_purchase_allowed_at_exactly_24h_remaining_end_to_end(): void
    {
        // F-TP-24-01: the exact 24h boundary on the REAL eligibility
        // path — purchaseEligibilityReason() and createTopupOrder()
        // themselves, not only the extracted predicate. The service
        // reads time() itself, so the anchor is pinned relative to
        // a sampled second. Certification argument: the judgement
        // instant t satisfies t >= $now (monotonic clock) while the
        // anchor is $now + 86400, so the remaining time at judgement
        // is at most 86400; a refusal can therefore only be the
        // guard misfiring if it happens while the clock still reads
        // $now, and a success can only have been judged at exactly
        // 86400 remaining (any later judgement would have refused).
        $user = $this->makeBuyer();
        $service = app(TrafficTopupService::class);
        $guard = TrafficTopupService::CYCLE_END_PURCHASE_GUARD_SECONDS;

        $order = null;
        for ($attempt = 0; $attempt < 100 && $order === null; $attempt++) {
            $now = time();
            DB::table('v2_user')->where('id', $user->id)
                ->update(['next_reset_at' => $now + $guard]);
            if (time() !== $now) {
                continue; // ticked during setup: remaining is no longer exact
            }
            $reason = $service->purchaseEligibilityReason($this->freshUser($user), 1);
            if ($reason !== null) {
                if (time() === $now) {
                    $this->fail('exactly 24h remaining must stay purchasable on the real eligibility path, got: ' . $reason);
                }
                continue; // ticked mid-judgement: legitimately inside the window now
            }
            try {
                $order = OrderService::createTopupOrder($this->freshUser($user), 1);
            } catch (ApiException $e) {
                if (time() === $now) {
                    $this->fail('createTopupOrder refused at exactly 24h remaining: ' . $e->getMessage());
                }
                // Ticked before judgement: the refusal is the
                // correct 23:59:59.x verdict, not evidence about
                // the exact point. No order exists; retry.
            }
        }

        $this->assertNotNull($order, 'no exact-24h attempt landed within 100 tries');
        $this->assertSame(Order::TYPE_TRAFFIC_TOPUP, (int) $order->type);
        $this->assertSame(1, (int) $order->topup_portions);
        $this->assertSame(
            1,
            Order::where('user_id', $user->id)->where('type', Order::TYPE_TRAFFIC_TOPUP)->count()
        );
    }

    public function test_purchase_refused_at_24h_minus_one_second_end_to_end(): void
    {
        // F-TP-24-01, the other side of the exact boundary on the
        // real path: 24h minus one second remaining. Judgement can
        // only happen at or after the sampled second, so the
        // remaining time at judgement is at most 86399 — the
        // refusal is deterministic, no tick lottery involved.
        $user = $this->makeBuyer();
        $service = app(TrafficTopupService::class);
        $guard = TrafficTopupService::CYCLE_END_PURCHASE_GUARD_SECONDS;
        DB::table('v2_user')->where('id', $user->id)
            ->update(['next_reset_at' => time() + $guard - 1]);

        $this->assertSame(
            'cycle_ending',
            $service->purchaseEligibilityReason($this->freshUser($user), 1)
        );
        try {
            OrderService::createTopupOrder($this->freshUser($user), 1);
            $this->fail('purchase at 24h minus one second should have been refused');
        } catch (ApiException $e) {
            $this->assertStringContainsString('即将结束', $e->getMessage());
        }
        $this->assertSame(
            0,
            Order::where('user_id', $user->id)->where('type', Order::TYPE_TRAFFIC_TOPUP)->count()
        );
    }

    public function test_cycle_guard_lifts_after_reset_reanchors(): void
    {
        $user = $this->makeBuyer();
        DB::table('v2_user')->where('id', $user->id)
            ->update(['next_reset_at' => time() + 3600]);
        $service = app(TrafficTopupService::class);
        $this->assertSame(
            'cycle_ending',
            $service->purchaseEligibilityReason($this->freshUser($user), 1)
        );

        // The reset closes the old cycle and re-anchors the user
        // into a fresh one: the guard lifts with the new anchor.
        $this->assertTrue(app(TrafficResetService::class)->manualReset($this->freshUser($user)));
        $status = $service->status($this->freshUser($user));
        $this->assertSame('purchasable', $status['state']);
        $this->assertGreaterThan(
            time() + TrafficTopupService::CYCLE_END_PURCHASE_GUARD_SECONDS,
            (int) $status['cycle_end_at']
        );

        $this->payInFull(OrderService::createTopupOrder($this->freshUser($user), 1));
        $this->assertSame(200 * self::GB + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);
    }

    public function test_cycle_guard_does_not_touch_cap_counting(): void
    {
        $user = $this->makeBuyer();
        $service = app(TrafficTopupService::class);

        // Buy 3 portions mid-cycle, then move the anchor into the
        // guard window WITHOUT a reset: the cycle identity
        // (reset_count) is unchanged, so the records still belong
        // to this cycle and the cap count must read exactly as
        // before — the guard neither refunds nor inflates it.
        $this->payInFull(OrderService::createTopupOrder($this->freshUser($user), 3));
        DB::table('v2_user')->where('id', $user->id)
            ->update(['next_reset_at' => time() + 3600]);

        $status = $service->status($this->freshUser($user));
        $this->assertSame('cycle_ending', $status['state']);
        $this->assertSame(3, $status['portions_used']);
        $this->assertSame(
            TrafficTopupService::MAX_PURCHASE_PORTIONS_PER_CYCLE - 3,
            $status['portions_remaining']
        );
        $this->assertSame(3, $service->portionsInCurrentCycle($this->freshUser($user)));
        // Inside the window the refusal is the guard verdict, not
        // the cap's — and outside it the same count still governs
        // (the cap tests above stand unchanged).
        $this->assertSame(
            'cycle_ending',
            $service->purchaseEligibilityReason($this->freshUser($user), 1)
        );
    }

    public function test_cycle_guard_verdict_ignores_free_era_records(): void
    {
        // A free-era record (order_id NULL, still applied) in the
        // current cycle neither opens nor closes the guard: the
        // verdict is the clock's alone, and a refused purchase
        // leaves the record exactly as it was.
        $anchor = time() + 3600;
        $user = $this->makeBuyer(null, [
            'transfer_enable' => 200 * self::GB + self::TOPUP,
        ]);
        DB::table('v2_user')->where('id', $user->id)
            ->update(['next_reset_at' => $anchor]);
        $record = TrafficTopup::create([
            'user_id' => $user->id,
            'plan_id' => $user->plan_id,
            'amount_bytes' => self::TOPUP,
            'cycle_reset_count' => (int) $user->reset_count,
            'cycle_end_at' => $anchor,
            'status' => TrafficTopup::STATUS_APPLIED,
            'closed_trigger' => null,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        $this->assertNull($record->order_id);

        $service = app(TrafficTopupService::class);
        $this->assertSame(
            'cycle_ending',
            $service->purchaseEligibilityReason($this->freshUser($user), 1)
        );
        try {
            OrderService::createTopupOrder($this->freshUser($user), 1);
            $this->fail('purchase inside the guard window should have been refused');
        } catch (ApiException $e) {
            $this->assertStringContainsString('即将结束', $e->getMessage());
        }
        $record->refresh();
        $this->assertSame(TrafficTopup::STATUS_APPLIED, $record->status);
        $this->assertSame(1, TrafficTopup::where('user_id', $user->id)->count());
        $this->assertSame(
            200 * self::GB + self::TOPUP,
            (int) $this->freshUser($user)->transfer_enable
        );
    }

    public function test_order_created_before_window_still_grants_when_paid_inside_it(): void
    {
        // The guard sits at ORDER CREATION only. An order created
        // while the cycle still had more than 24h left is a paid
        // commitment: paying it after the anchor slides into the
        // window still grants — grantPaidTopup() re-checks no
        // eligibility.
        $user = $this->makeBuyer();
        DB::table('v2_user')->where('id', $user->id)
            ->update(['next_reset_at' => time() + 25 * 3600]);
        $order = OrderService::createTopupOrder($this->freshUser($user), 1);

        DB::table('v2_user')->where('id', $user->id)
            ->update(['next_reset_at' => time() + 3600]);
        $this->assertSame(
            'cycle_ending',
            app(TrafficTopupService::class)
                ->purchaseEligibilityReason($this->freshUser($user), 1)
        );

        $this->payInFull($order);
        $this->assertSame(200 * self::GB + self::TOPUP, (int) $this->freshUser($user)->transfer_enable);
        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame((int) $order->id, (int) $record->order_id);
    }
}

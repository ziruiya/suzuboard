<?php

namespace Tests\Feature\Order;

use App\Models\BalanceLog;
use App\Models\Order;
use App\Models\Plan;
use App\Models\TrafficTopup;
use App\Models\User;
use App\Services\OrderService;
use App\Services\UserService;
use App\Support\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\Support\PaysOrderWithReconciledEvidence;
use Tests\TestCase;

/**
 * BALANCE-CAP-20261221 — the order balance money path after the
 * 2026-12-21 owner ruling, plus SURPLUS-RETIRED-20261221 and
 * COVER-20261221 regression coverage.
 *
 * Incident being closed: an order recorded a balance_amount
 * larger than the user's standing balance with total_amount 0,
 * so the panel offered a ¥0 checkout the user's balance never
 * covered. (The production order number and its exact amounts
 * are deliberately not reproduced here; the fixtures below use
 * synthetic values with the same shape.) Root causes fixed in
 * this batch:
 *  - creation deducted immediately, so a cancel-refund of a previous
 *    order could transiently inflate the balance the creation check
 *    read, and the recorded split drifted from the user's real funds;
 *  - checkout's free process (OrderService::paid() with
 *    total_amount == 0) re-verified nothing.
 *
 * New contract under test:
 *  - creation records the split only: balance_amount =
 *    min(current balance, payable), no money moves;
 *  - checkout settles atomically: re-read balance under lock,
 *    deduct min(current balance, recorded balance_amount), move any
 *    shortfall back to the gateway side, fail closed on error;
 *  - cancel refunds only a verifiably deducted balance portion;
 *  - the evidence-less free path refuses an unsettled balance order;
 *  - surplus （折抵） is never computed for new orders;
 *  - every period purchase covers: plan replaced, traffic reset,
 *    expiry = purchase time + period (no stacking).
 */
class BalanceCapCheckoutTest extends TestCase
{
    use RefreshDatabase;
    use PaysOrderWithReconciledEvidence;

    private const GB = 1073741824;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(Setting::class);
    }

    // ---------------- creation: split only, no money moves ----------------

    public function test_creation_caps_split_at_balance_and_moves_no_money(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['balance' => 25000]);

        $order = OrderService::createFromRequest($user, $plan, Plan::PERIOD_YEARLY)->refresh();

        // Fixture numbers: payable 28800 (the fixture plan's yearly
        // price) against a standing balance of 25000.
        $this->assertSame(25000, (int) $order->balance_amount);
        $this->assertSame(3800, (int) $order->total_amount);
        $this->assertNull($order->balance_deducted_at);
        // No deduction at creation any more.
        $this->assertSame(25000, (int) $user->fresh()->balance);
        $this->assertSame(0, BalanceLog::where('user_id', $user->id)->count());
    }

    public function test_creation_split_balance_zero_and_balance_over(): void
    {
        $plan = $this->makePlan();

        $broke = $this->makeUser(['balance' => 0]);
        $order = OrderService::createFromRequest($broke, $plan, Plan::PERIOD_YEARLY)->refresh();
        $this->assertSame(0, (int) ($order->balance_amount ?? 0));
        $this->assertSame(28800, (int) $order->total_amount);

        $rich = $this->makeUser(['balance' => 999999]);
        $order = OrderService::createFromRequest($rich, $plan, Plan::PERIOD_YEARLY)->refresh();
        $this->assertSame(28800, (int) $order->balance_amount);
        $this->assertSame(0, (int) $order->total_amount);
        $this->assertSame(999999, (int) $rich->fresh()->balance);
    }

    public function test_cancel_then_recreate_cannot_recycle_balance(): void
    {
        // The incident sequence: create, cancel, create again. The
        // cancelled order held no deducted money, so its cancellation
        // credits nothing and the second order faces the same
        // standing balance as the first.
        $plan = $this->makePlan();
        $user = $this->makeUser(['balance' => 25000]);

        $first = OrderService::createFromRequest($user, $plan, Plan::PERIOD_YEARLY)->refresh();
        $this->assertTrue((new OrderService($first))->cancel());
        $this->assertSame(25000, (int) $user->fresh()->balance);

        $second = OrderService::createFromRequest($user->fresh(), $plan, Plan::PERIOD_YEARLY)->refresh();
        $this->assertSame(25000, (int) $second->balance_amount);
        $this->assertSame(3800, (int) $second->total_amount);
    }

    // ---------------- checkout settlement ----------------

    public function test_checkout_settles_full_balance_and_order_completes(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['balance' => 28800]);

        $order = OrderService::createFromRequest($user, $plan, Plan::PERIOD_YEARLY)->refresh();
        $service = new OrderService($order);
        $this->assertTrue($service->settleBalanceAtCheckout());

        $order->refresh();
        $this->assertSame(28800, (int) $order->balance_amount);
        $this->assertSame(0, (int) $order->total_amount);
        $this->assertNotNull($order->balance_deducted_at);
        $this->assertSame(0, (int) $user->fresh()->balance);

        $this->assertTrue($service->paid($order->trade_no));
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->fresh()->status);
        $this->assertSame($plan->id, (int) $user->fresh()->plan_id);
    }

    public function test_checkout_shortfall_moves_back_to_gateway(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['balance' => 25000]);

        $order = OrderService::createFromRequest($user, $plan, Plan::PERIOD_YEARLY)->refresh();
        $this->assertSame(25000, (int) $order->balance_amount);
        $this->assertSame(3800, (int) $order->total_amount);

        // The user spends ¥150 of balance elsewhere before checkout.
        $this->assertTrue(app(UserService::class)->addBalance($user->id, -15000));

        $service = new OrderService($order);
        $this->assertTrue($service->settleBalanceAtCheckout());

        $order->refresh();
        // Only the ¥100 actually present is taken from balance; the
        // missing ¥150 returns to the gateway side (3800 + 15000).
        $this->assertSame(10000, (int) $order->balance_amount);
        $this->assertSame(18800, (int) $order->total_amount);
        $this->assertSame(0, (int) $user->fresh()->balance);

        // No free completion while a gateway remainder stands...
        $this->assertFalse($service->paid($order->trade_no));
        $this->assertSame(Order::STATUS_PENDING, (int) $order->fresh()->status);
        // ...and the gateway remainder completes it with evidence.
        $this->assertTrue($service->paid('GW-CB-1', [
            'trade_no' => $order->trade_no,
            'paid_currency' => 'CNY',
            'paid_amount_cents' => 18800,
        ]));
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->fresh()->status);
    }

    /**
     * DB-07 (F-TP-12-15): the evidence gate's rejection side. Until
     * now the only evidence-bearing paid() in this file was the fully
     * correct positive case, so a regression that made paid() check
     * only the trade_no (or only the callback number) would have
     * passed the whole file. Amount, currency and trade_no mismatches
     * must each be rejected with the order left pending.
     */
    public function test_gateway_evidence_mismatch_is_rejected(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['balance' => 0]);
        $order = OrderService::createFromRequest($user, $plan, Plan::PERIOD_YEARLY)->refresh();
        $this->assertSame(28800, (int) $order->total_amount);

        $good = $this->reconciledEvidenceFor($order);
        $this->assertEvidenceRejected($order, array_merge($good, [
            'paid_amount_cents' => $good['paid_amount_cents'] - 1,
        ]));
        $this->assertEvidenceRejected($order, array_merge($good, [
            'paid_currency' => 'USD',
        ]));
        $this->assertEvidenceRejected($order, array_merge($good, [
            'trade_no' => 'SOMEONE-ELSES-ORDER',
        ]));

        // Control: the exact evidence completes the order.
        $this->payOrderWithReconciledEvidence($order);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->fresh()->status);
        $this->assertSame($plan->id, (int) $user->fresh()->plan_id);
    }

    public function test_checkout_settlement_is_idempotent(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['balance' => 28800]);

        $order = OrderService::createFromRequest($user, $plan, Plan::PERIOD_YEARLY)->refresh();
        $service = new OrderService($order);
        $this->assertTrue($service->settleBalanceAtCheckout());
        $this->assertTrue($service->settleBalanceAtCheckout());

        $this->assertSame(0, (int) $user->fresh()->balance);
        $this->assertSame(
            1,
            BalanceLog::where('idempotency_key', 'order-balance:' . $order->trade_no)->count()
        );
    }

    public function test_free_path_rejects_unsettled_balance_order(): void
    {
        // Synthetic unsettled claim, isolated: a pending order whose
        // fields claim full balance coverage (total 0, balance_amount
        // above the standing balance) but for which no deduction ever
        // happened must not complete for free. The claimed amount is
        // a synthetic fixture value, not a production order's amount.
        $plan = $this->makePlan();
        $user = $this->makeUser(['balance' => 25000]);
        $order = $this->craftPendingOrder($user, $plan, [
            'total_amount' => 0,
            'balance_amount' => 31234,
        ]);

        $this->assertFalse((new OrderService($order))->paid($order->trade_no));
        $this->assertSame(Order::STATUS_PENDING, (int) $order->fresh()->status);
        $this->assertSame(25000, (int) $user->fresh()->balance);
    }

    public function test_legacy_creation_deduction_is_recognised_not_doubled(): void
    {
        // An order created by the pre-fix code WAS deducted at
        // creation (ledger evidence). Recognition keys on the caller
        // name inside source_ref (plus exact amount and creation-time
        // window) — never on a source line number, which drifts as the
        // file is edited; the fixture therefore carries no line suffix.
        // Settlement must recognise that
        // and never deduct again — even though the user's current
        // balance (1000) is below the recorded portion (2900).
        $plan = $this->makePlan();
        $user = $this->makeUser(['balance' => 1000]);
        $order = $this->craftPendingOrder($user, $plan, [
            'total_amount' => 0,
            'balance_amount' => 2900,
        ]);
        BalanceLog::forceCreate([
            'user_id' => $user->id,
            'delta' => -2900,
            'balance_after' => 1000,
            'source_type' => BalanceLog::SOURCE_UNREGISTERED_CALLER,
            'source_ref' => 'App\\Services\\OrderService::handleUserBalance',
            'idempotency_key' => 'auto:legacy-evidence',
            'created_at' => (int) $order->getRawOriginal('created_at'),
        ]);

        $service = new OrderService($order);
        $this->assertTrue($service->settleBalanceAtCheckout());
        $this->assertSame(1000, (int) $user->fresh()->balance);
        $this->assertNotNull($order->fresh()->balance_deducted_at);

        $this->assertTrue($service->paid($order->trade_no));
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->fresh()->status);
    }

    public function test_checkout_settlement_error_fails_closed_with_no_partial_deduction(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['balance' => 28800]);

        $order = OrderService::createFromRequest($user, $plan, Plan::PERIOD_YEARLY)->refresh();
        $this->assertSame(28800, (int) $order->balance_amount);
        $this->assertSame(0, (int) $order->total_amount);

        // Inject a mid-settlement failure: the balance ledger write
        // blows up inside the settlement transaction.
        $injected = false;
        $failingLedger = \Mockery::mock(UserService::class);
        $failingLedger->shouldReceive('addBalance')
            ->andReturnUsing(function () use (&$injected) {
                $injected = true;
                throw new \RuntimeException('injected settlement failure');
            });
        app()->instance(UserService::class, $failingLedger);

        $service = new OrderService($order);
        $this->assertFalse($service->settleBalanceAtCheckout());
        // Guard against a false green: the injected failure must
        // actually have been reached inside the settlement.
        $this->assertTrue($injected, 'Settlement never reached the balance ledger write.');

        // Fail closed: no money moved, no ledger row, and the order
        // keeps its pre-settlement split and pending state.
        $this->assertSame(28800, (int) $user->fresh()->balance);
        $this->assertSame(0, BalanceLog::where('user_id', $user->id)->count());
        $order->refresh();
        $this->assertSame(28800, (int) $order->balance_amount);
        $this->assertSame(0, (int) $order->total_amount);
        $this->assertNull($order->balance_deducted_at);
        $this->assertSame(Order::STATUS_PENDING, (int) $order->status);
        $this->assertFalse($service->paid($order->trade_no));
    }

    // ---------------- cancel refunds ----------------

    public function test_cancel_after_settlement_refunds_exactly_the_settled_amount(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['balance' => 28800]);

        $order = OrderService::createFromRequest($user, $plan, Plan::PERIOD_YEARLY)->refresh();
        $service = new OrderService($order);
        $this->assertTrue($service->settleBalanceAtCheckout());
        $this->assertSame(0, (int) $user->fresh()->balance);

        $this->assertTrue($service->cancel());
        $this->assertSame(28800, (int) $user->fresh()->balance);
    }

    // ---------------- topup orders share the same settlement ----------------

    public function test_topup_balance_is_settled_at_checkout_not_creation(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['balance' => 10000]);

        // Become a plan holder first (full balance purchase, settled
        // at checkout, completed through the free path).
        $planOrder = OrderService::createFromRequest($user, $plan, Plan::PERIOD_MONTHLY)->refresh();
        $planService = new OrderService($planOrder);
        $this->assertTrue($planService->settleBalanceAtCheckout());
        $this->assertTrue($planService->paid($planOrder->trade_no));
        $this->assertSame(7100, (int) $user->fresh()->balance);

        $topup = OrderService::createTopupOrder($user->fresh(), 2)->refresh();
        $this->assertSame(2000, (int) $topup->balance_amount);
        $this->assertSame(0, (int) $topup->total_amount);
        // Creation moved nothing.
        $this->assertSame(7100, (int) $user->fresh()->balance);

        $topupService = new OrderService($topup);
        $this->assertTrue($topupService->settleBalanceAtCheckout());
        $this->assertSame(5100, (int) $user->fresh()->balance);
        $this->assertTrue($topupService->paid($topup->trade_no));

        $record = TrafficTopup::where('user_id', $user->id)->sole();
        $this->assertSame(2 * 100 * self::GB, (int) $record->amount_bytes);
    }

    // ---------------- surplus retired ----------------

    public function test_upgrade_no_longer_computes_surplus(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser([
            'balance' => 0,
            'plan_id' => $this->makePriorPlan()->id,
            'expired_at' => now()->addDays(60)->timestamp,
            'transfer_enable' => 100 * self::GB,
        ]);

        $order = OrderService::createFromRequest($user, $plan, Plan::PERIOD_YEARLY)->refresh();

        $this->assertSame(Order::TYPE_UPGRADE, (int) $order->type);
        $this->assertSame(0, (int) ($order->surplus_amount ?? 0));
        $this->assertSame(0, (int) ($order->surplus_credit ?? 0));
        $this->assertEmpty($order->surplus_order_ids);
        // Full price stands: no offset was netted out of the total.
        $this->assertSame(28800, (int) $order->total_amount);
    }

    // ---------------- repurchase covers ----------------

    public function test_renewal_covers_instead_of_stacking(): void
    {
        $plan = $this->makePlan();
        $oldExpiry = now()->addDays(60)->timestamp;
        $user = $this->makeUser([
            'plan_id' => $plan->id,
            'expired_at' => $oldExpiry,
            'transfer_enable' => 200 * self::GB,
            'u' => 5 * self::GB,
            'd' => 3 * self::GB,
        ]);

        $this->createPaidAndOpened($user, $plan, Plan::PERIOD_MONTHLY);

        $fresh = $user->fresh();
        // Expiry is purchase time + one month, NOT old expiry + month.
        $this->assertGreaterThan(time() + 27 * 86400, (int) $fresh->expired_at);
        $this->assertLessThan(time() + 40 * 86400, (int) $fresh->expired_at);
        // Traffic usage reset, quota is the plan base.
        $this->assertSame(0, (int) $fresh->u);
        $this->assertSame(0, (int) $fresh->d);
        $this->assertSame(200 * self::GB, (int) $fresh->transfer_enable);
    }

    public function test_upgrade_covers_plan_traffic_and_expiry(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser([
            'plan_id' => $this->makePriorPlan()->id,
            'expired_at' => now()->addDays(60)->timestamp,
            'transfer_enable' => 100 * self::GB,
            'u' => 9 * self::GB,
            'd' => 1 * self::GB,
        ]);

        $this->createPaidAndOpened($user, $plan, Plan::PERIOD_MONTHLY);

        $fresh = $user->fresh();
        $this->assertSame($plan->id, (int) $fresh->plan_id);
        $this->assertGreaterThan(time() + 27 * 86400, (int) $fresh->expired_at);
        $this->assertLessThan(time() + 40 * 86400, (int) $fresh->expired_at);
        $this->assertSame(0, (int) $fresh->u);
        $this->assertSame(0, (int) $fresh->d);
        $this->assertSame(200 * self::GB, (int) $fresh->transfer_enable);
    }

    public function test_expired_repurchase_covers(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser([
            'plan_id' => $plan->id,
            'expired_at' => now()->subDays(10)->timestamp,
            'transfer_enable' => 200 * self::GB,
            'u' => 7 * self::GB,
            'd' => 2 * self::GB,
        ]);

        $this->createPaidAndOpened($user, $plan, Plan::PERIOD_MONTHLY);

        $fresh = $user->fresh();
        $this->assertGreaterThan(time() + 27 * 86400, (int) $fresh->expired_at);
        $this->assertLessThan(time() + 40 * 86400, (int) $fresh->expired_at);
        $this->assertSame(0, (int) $fresh->u);
        $this->assertSame(0, (int) $fresh->d);
    }

    // ---------------- fixtures ----------------

    /**
     * DB-07 (F-TP-12-20): open through the real paid() gate instead of
     * hand-writing STATUS_PROCESSING + paid_at and calling open()
     * directly — the hand-written state bypassed paid()'s evidence
     * reconciliation entirely, so the renewal/upgrade cover semantics
     * below were only ever verified against the internal open() step,
     * never against the path production actually takes
     * (paid() -> OrderHandleJob -> open()).
     */
    private function createPaidAndOpened(User $user, Plan $plan, string $period): Order
    {
        $order = OrderService::createFromRequest($user, $plan, $period)->refresh();
        $opened = $this->payOrderWithReconciledEvidence($order);
        $this->assertSame(
            Order::STATUS_COMPLETED,
            (int) $opened->status,
            'paid() must run the order through open() to completion'
        );
        return $opened;
    }

    private function craftPendingOrder(User $user, Plan $plan, array $amounts): Order
    {
        $order = new Order();
        $order->forceFill([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'TEST' . Str::upper(Str::random(20)),
            'type' => Order::TYPE_NEW_PURCHASE,
            'status' => Order::STATUS_PENDING,
        ] + $amounts);
        $order->save();
        return $order->refresh();
    }

    private function makePlan(): Plan
    {
        return Plan::forceCreate([
            'group_id' => null,
            'transfer_enable' => 200,
            'name' => 'Balance cap test plan',
            'show' => 1,
            'sort' => 0,
            'renew' => 1,
            'prices' => [
                Plan::PERIOD_MONTHLY => 29,
                Plan::PERIOD_YEARLY => 288,
            ],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
        ]);
    }

    // A real, distinct plan row used as the user's pre-existing plan
    // in upgrade scenarios (replaces the former dangling plan_id=5,
    // which pointed at no fixture row at all).
    private function makePriorPlan(): Plan
    {
        return Plan::forceCreate([
            'group_id' => null,
            'transfer_enable' => 100,
            'name' => 'Balance cap prior plan',
            'show' => 1,
            'sort' => 0,
            'renew' => 1,
            'prices' => [
                Plan::PERIOD_MONTHLY => 10,
                Plan::PERIOD_YEARLY => 100,
            ],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
        ]);
    }

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_replace([
            'email' => 'balance-cap-' . Str::uuid() . '@example.com',
            'password' => bcrypt('password'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0,
            'transfer_enable' => 0,
            'banned' => 0,
            'expired_at' => 0,
        ], $overrides));
    }
}

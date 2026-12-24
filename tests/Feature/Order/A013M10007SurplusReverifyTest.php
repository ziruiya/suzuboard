<?php

namespace Tests\Feature\Order;

use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

class A013M10007SurplusReverifyTest extends TestCase
{
    use RefreshDatabase;

    /**
     * F-TP-11-22: the proration in getSurplusValue() divides by the
     * remaining seconds until user expiry, computed from now(). On the
     * real clock, the seconds elapsed between creating an order and
     * opening it shrink the reverified credit, so exact-value assertions
     * could go red with no code change (and day-boundary crossings shift
     * the ratio further). Freeze now() at the test's start instant:
     * fixture timestamps are stored values built from time() offsets
     * around that same instant, so create-time and open-time prorations
     * divide over identical windows.
     */
    protected function setUp(): void
    {
        parent::setUp();
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::now());
    }

    protected function tearDown(): void
    {
        \Carbon\Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_clock_is_frozen_for_proration(): void
    {
        $this->assertNotNull(\Carbon\Carbon::getTestNow());
        $first = now()->timestamp;
        usleep(20000);
        $this->assertSame($first, now()->timestamp);
    }

    private function makePlan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'group_id' => null,
            'transfer_enable' => 200,
            'name' => 'Plan ' . Str::random(5),
            'speed_limit' => null,
            'show' => 1,
            'sort' => 0,
            'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 100],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
            'device_limit' => null,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'm007-' . Str::random(8) . '@example.com',
            'password' => bcrypt('password'),
            'uuid' => Str::uuid()->toString(),
            'token' => Str::random(32),
            'balance' => 0,
            'commission_balance' => 0,
            'transfer_enable' => 200 * 1073741824,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'is_admin' => 0,
            'is_staff' => 0,
            'expired_at' => time() + 20 * 86400,
            'remind_expire' => 1,
            'remind_traffic' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function makeCompletedPeriodOrder(User $user, Plan $plan, int $amountCents, int $createdOffset = -10 * 86400): Order
    {
        $ts = time() + $createdOffset;
        return Order::forceCreate([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'SRC007-' . Str::random(10),
            'total_amount' => $amountCents,
            'balance_amount' => 0,
            'surplus_amount' => 0,
            'surplus_credit' => 0,
            'status' => Order::STATUS_COMPLETED,
            'paid_at' => $ts,
            'created_at' => $ts,
            'updated_at' => $ts,
        ]);
    }


    /**
     * SURPLUS-RETIRED-20261221: order creation no longer computes the
     * legacy subscription surplus (user ruling 2026-12-21). These tests
     * guard the still-live open-time handling of pre-retirement orders
     * that carry surplus fields, so the legacy creation-time state is
     * reproduced here by running the retained legacy computation and
     * applying the former setOrderType netting to the created order.
     */
    private function stampLegacySurplus(Order $order, User $user): Order
    {
        $service = new class($order) extends OrderService {
            public function applyLegacySurplus(User $user, Order $order): void
            {
                // DB-06 note: the surplus VALUE comes from the retained
                // production computation (getSurplusValue above). The
                // netting below is not a mirror of live code — setOrderType
                // was retired by the 2026-12-21 ruling, so this is the
                // frozen historical record shape (fixture data definition).
                // It is pinned by a conservation invariant asserted on
                // every stamp: credit + total_before - total_after ==
                // surplus when surplus covers the total, and
                // total_after + surplus == total_before otherwise.
                $this->getSurplusValue($user, $order);
                $totalBefore = (int) $order->total_amount;
                $surplus = (int) $order->surplus_amount;
                if ($surplus >= $totalBefore) {
                    $order->surplus_credit = $surplus - $totalBefore;
                    $order->total_amount = 0;
                } else {
                    $order->surplus_credit = 0;
                    $order->total_amount = $totalBefore - $surplus;
                }
                if ($surplus >= $totalBefore) {
                    \PHPUnit\Framework\Assert::assertSame($surplus, (int) $order->surplus_credit + $totalBefore - (int) $order->total_amount, 'legacy netting: credit + total_before - total_after == surplus');
                } else {
                    \PHPUnit\Framework\Assert::assertSame($totalBefore, (int) $order->total_amount + $surplus, 'legacy netting: total_after + surplus == total_before');
                }
            }
        };
        $service->applyLegacySurplus($user, $order);
        $order->save();
        return $order;
    }

    public function test_source_order_cancelled_or_status_changed_reduces_credit_and_skips_ineligible_discounted_marking(): void
    {
        $oldPlan = $this->makePlan(['prices' => [Plan::PERIOD_MONTHLY => 100]]);
        $newPlan = $this->makePlan(['prices' => [Plan::PERIOD_MONTHLY => 20]]); // 2000 cents
        $user = $this->makeUser(['plan_id' => $oldPlan->id, 'expired_at' => time() + 20 * 86400]);

        // Two completed orders in the same continuous segment: 6000 + 6000 = 12000 cents,
        // ~20/30 remaining -> ~8000 surplus -> surplus_credit ~6000.
        $srcA = $this->makeCompletedPeriodOrder($user, $oldPlan, 6000, -10 * 86400);
        $srcB = $this->makeCompletedPeriodOrder($user, $oldPlan, 6000, -9 * 86400);

        $upgrade = $this->stampLegacySurplus(OrderService::createFromRequest($user, $newPlan, Plan::PERIOD_MONTHLY), $user);
        $this->assertGreaterThan(0, (int) $upgrade->surplus_credit);
        $this->assertSame([$srcA->id, $srcB->id], array_map('intval', $upgrade->surplus_order_ids));
        $createdCredit = (int) $upgrade->surplus_credit;
        $createdSurplusAmount = (int) $upgrade->surplus_amount;

        // Before open(): cancel srcA so only srcB remains COMPLETED.
        $srcA->status = Order::STATUS_CANCELLED;
        $srcA->save();

        $logs = [];
        Log::listen(function (MessageLogged $event) use (&$logs) {
            if ($event->message === 'order.open.surplus_credit_reverified') {
                $logs[] = $event->context;
            }
        });

        // Exact oracle (replaces the former interval-only assertion and the
        // dead $expectedProbe): replicate the production probe exactly as
        // applyReverifiedSurplusOnOpen() builds it - same replica, same
        // cleared fields, same getSurplusValue() - with the clock frozen so
        // the probe and open() observe the same instant, then derive the
        // expected effective credit with the production formula
        // (min(created, reverified) - pre-surplus price, capped at created).
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::createFromTimestamp(time()));
        try {
            $probe = $upgrade->replicate();
            $probe->id = $upgrade->id;
            $probe->surplus_amount = 0;
            $probe->surplus_credit = 0;
            $probe->surplus_order_ids = [];
            $probeService = new class($probe) extends OrderService {
                public function probeSurplusValue(User $user, Order $order): void
                {
                    $this->getSurplusValue($user, $order);
                }
            };
            $probeService->probeSurplusValue($user, $probe);
            $reverifiedSurplusAmount = (int) $probe->surplus_amount;
            $preSurplusOrderAmount = max(0, $createdSurplusAmount - $createdCredit) + (int) $upgrade->total_amount;
            $expectedCredit = min(
                $createdCredit,
                max(0, min($createdSurplusAmount, $reverifiedSurplusAmount) - $preSurplusOrderAmount)
            );
            // Sanity: srcB alone must still yield a positive, reduced credit.
            $this->assertGreaterThan(0, $expectedCredit);
            $this->assertLessThan($createdCredit, $expectedCredit);

            $this->assertTrue((new OrderService($upgrade))->paid('CB-007A-' . $upgrade->trade_no, ['trade_no' => $upgrade->trade_no, 'paid_amount_cents' => (int) $upgrade->total_amount + (int) ($upgrade->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        } finally {
            \Carbon\Carbon::setTestNow();
        }

        $userFresh = $user->fresh();
        $this->assertSame($expectedCredit, (int) $userFresh->balance);

        // Structured discrepancy log emitted with required fields.
        $this->assertCount(1, $logs);
        $this->assertSame($upgrade->id, $logs[0]['order_id']);
        $this->assertSame($createdCredit, $logs[0]['created_credit']);
        $this->assertSame((int) $userFresh->balance, $logs[0]['effective_credit']);
        $this->assertSame((int) $userFresh->balance - $createdCredit, $logs[0]['diff']);

        // Only srcB (the intersection) is marked DISCOUNTED; cancelled srcA stays CANCELLED.
        $this->assertSame(Order::STATUS_CANCELLED, (int) $srcA->fresh()->status);
        $this->assertSame(Order::STATUS_DISCOUNTED, (int) $srcB->fresh()->status);

        // Creation-period fields on the upgrade order were not tampered with.
        $upgradeFresh = $upgrade->fresh();
        $this->assertSame($createdSurplusAmount, (int) $upgradeFresh->surplus_amount);
        $this->assertSame($createdCredit, (int) $upgradeFresh->surplus_credit);
        $this->assertSame(0, (int) $upgradeFresh->total_amount);
    }

    public function test_user_expiry_shortened_between_create_and_open_reduces_credit(): void
    {
        $oldPlan = $this->makePlan(['prices' => [Plan::PERIOD_MONTHLY => 100]]);
        $newPlan = $this->makePlan(['prices' => [Plan::PERIOD_MONTHLY => 30]]); // 3000 cents
        $user = $this->makeUser(['plan_id' => $oldPlan->id, 'expired_at' => time() + 20 * 86400]);
        $src = $this->makeCompletedPeriodOrder($user, $oldPlan, 10000, -10 * 86400);

        $upgrade = $this->stampLegacySurplus(OrderService::createFromRequest($user, $newPlan, Plan::PERIOD_MONTHLY), $user);
        $createdCredit = (int) $upgrade->surplus_credit;
        $this->assertGreaterThan(3000, $createdCredit);

        // User expiry shortened so remaining surplus (~2000) < newPlan price (3000) -> effective_credit = 0.
        DB::table('v2_user')->where('id', $user->id)->update(['expired_at' => time() + 3 * 86400]);

        $logs = [];
        Log::listen(function (MessageLogged $event) use (&$logs) {
            if ($event->message === 'order.open.surplus_credit_reverified') {
                $logs[] = $event->context;
            }
        });

        $this->assertTrue((new OrderService($upgrade))->paid('CB-007B-' . $upgrade->trade_no, ['trade_no' => $upgrade->trade_no, 'paid_amount_cents' => (int) $upgrade->total_amount + (int) ($upgrade->handling_amount ?? 0), 'paid_currency' => 'CNY']));

        $this->assertSame(0, (int) $user->fresh()->balance);
        $this->assertSame(Order::STATUS_DISCOUNTED, (int) $src->fresh()->status);
        $this->assertCount(1, $logs);
        $this->assertSame(0, $logs[0]['effective_credit']);
        $this->assertSame(-$createdCredit, $logs[0]['diff']);
    }

    public function test_plan_price_change_and_unchanged_state_keep_created_credit_without_overcrediting(): void
    {
        // (c) Plan price changed after order creation -> neither total_amount nor credit changes.
        $oldPlan = $this->makePlan(['prices' => [Plan::PERIOD_MONTHLY => 100]]);
        $newPlan = $this->makePlan(['prices' => [Plan::PERIOD_MONTHLY => 30]]);
        $userC = $this->makeUser(['plan_id' => $oldPlan->id, 'expired_at' => time() + 20 * 86400]);
        $this->makeCompletedPeriodOrder($userC, $oldPlan, 10000, -10 * 86400);

        $upgradeC = $this->stampLegacySurplus(OrderService::createFromRequest($userC, $newPlan, Plan::PERIOD_MONTHLY), $userC);
        $createdCreditC = (int) $upgradeC->surplus_credit;
        $newPlan->update(['prices' => [Plan::PERIOD_MONTHLY => 10]]); // lowered after purchase

        $logs = [];
        Log::listen(function (MessageLogged $event) use (&$logs) {
            if ($event->message === 'order.open.surplus_credit_reverified') {
                $logs[] = $event->context;
            }
        });

        $this->assertTrue((new OrderService($upgradeC))->paid('CB-007C-' . $upgradeC->trade_no, ['trade_no' => $upgradeC->trade_no, 'paid_amount_cents' => (int) $upgradeC->total_amount + (int) ($upgradeC->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame($createdCreditC, (int) $userC->fresh()->balance);
        $this->assertCount(0, $logs);

        // (d) Unchanged state (and even if user expiry extended so reverified > created) -> capped at created_credit.
        $userD = $this->makeUser(['plan_id' => $oldPlan->id, 'expired_at' => time() + 20 * 86400]);
        $this->makeCompletedPeriodOrder($userD, $oldPlan, 10000, -10 * 86400);

        $upgradeD = $this->stampLegacySurplus(OrderService::createFromRequest($userD, $newPlan, Plan::PERIOD_MONTHLY), $userD);
        $createdCreditD = (int) $upgradeD->surplus_credit;
        DB::table('v2_user')->where('id', $userD->id)->update(['expired_at' => time() + 40 * 86400]);

        $this->assertTrue((new OrderService($upgradeD))->paid('CB-007D-' . $upgradeD->trade_no, ['trade_no' => $upgradeD->trade_no, 'paid_amount_cents' => (int) $upgradeD->total_amount + (int) ($upgradeD->handling_amount ?? 0), 'paid_currency' => 'CNY']));
        $this->assertSame($createdCreditD, (int) $userD->fresh()->balance);
        $this->assertCount(0, $logs);
    }

    public function test_reverification_exception_rolls_back_open_and_keeps_order_processing(): void
    {
        $oldPlan = $this->makePlan(['prices' => [Plan::PERIOD_MONTHLY => 100]]);
        $newPlan = $this->makePlan(['prices' => [Plan::PERIOD_MONTHLY => 30]]);
        $user = $this->makeUser(['plan_id' => $oldPlan->id, 'expired_at' => time() + 20 * 86400]);
        $src = $this->makeCompletedPeriodOrder($user, $oldPlan, 10000, -10 * 86400);

        $upgrade = $this->stampLegacySurplus(OrderService::createFromRequest($user, $newPlan, Plan::PERIOD_MONTHLY), $user);
        $upgrade->status = Order::STATUS_PROCESSING;
        $upgrade->save();

        // Subclass OrderService to inject an exception inside getSurplusValue() during open().
        $faulty = new class($upgrade) extends OrderService {
            protected function getSurplusValue(User $user, Order $order)
            {
                throw new \RuntimeException('injected surplus reverification error');
            }
        };

        try {
            $faulty->open();
            $this->fail('open() should rethrow reverification exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('injected surplus reverification error', $e->getMessage());
        }

        $this->assertSame(Order::STATUS_PROCESSING, (int) $upgrade->fresh()->status);
        $this->assertSame(0, (int) $user->fresh()->balance);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $src->fresh()->status);
    }

    public function test_segment_shift_between_create_and_open_excludes_prior_segment_from_discounted_marking(): void
    {
        $oldPlan = $this->makePlan(['prices' => [Plan::PERIOD_MONTHLY => 100]]);
        $newPlan = $this->makePlan(['prices' => [Plan::PERIOD_MONTHLY => 20]]);
        $user = $this->makeUser(['plan_id' => $oldPlan->id, 'expired_at' => time() + 30 * 86400]);

        // Initial completed order in segment 1.
        $oldSrc = $this->makeCompletedPeriodOrder($user, $oldPlan, 10000, -90 * 86400);

        $upgrade = $this->stampLegacySurplus(OrderService::createFromRequest($user, $newPlan, Plan::PERIOD_MONTHLY), $user);
        $this->assertSame([$oldSrc->id], array_map('intval', $upgrade->surplus_order_ids));

        // A new completed order paid after oldSrc's 1-month window starts a new continuous segment.
        $newerSrc = $this->makeCompletedPeriodOrder($user, $oldPlan, 4000, -5 * 86400);

        $this->assertTrue((new OrderService($upgrade))->paid('CB-007E-' . $upgrade->trade_no, ['trade_no' => $upgrade->trade_no, 'paid_amount_cents' => (int) $upgrade->total_amount + (int) ($upgrade->handling_amount ?? 0), 'paid_currency' => 'CNY']));

        // oldSrc is no longer in the current continuous segment -> NOT marked DISCOUNTED.
        // newerSrc was not in creation surplus_order_ids -> also NOT marked DISCOUNTED (intersection is empty).
        $this->assertSame(Order::STATUS_COMPLETED, (int) $oldSrc->fresh()->status);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $newerSrc->fresh()->status);
    }
}

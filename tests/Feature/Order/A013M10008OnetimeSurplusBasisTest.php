<?php

namespace Tests\Feature\Order;

use App\Models\Order;
use App\Models\Plan;
use App\Models\TrafficTopup;
use App\Models\User;
use App\Services\OrderService;
use App\Services\TrafficTopupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

class A013M10008OnetimeSurplusBasisTest extends TestCase
{
    use RefreshDatabase;

    private const GB = 1073741824;

    private function makePlan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'group_id' => null,
            'transfer_enable' => 200,
            'name' => 'Onetime Plan ' . Str::random(5),
            'speed_limit' => null,
            'show' => 1,
            'sort' => 0,
            'renew' => 1,
            'prices' => [
                Plan::PERIOD_ONETIME => 100, // 10000 cents
                Plan::PERIOD_MONTHLY => 50,
            ],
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
            'email' => 'm008-' . Str::random(8) . '@example.com',
            'password' => bcrypt('password'),
            'uuid' => Str::uuid()->toString(),
            'token' => Str::random(32),
            'balance' => 0,
            'commission_balance' => 0,
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'is_admin' => 0,
            'is_staff' => 0,
            'expired_at' => null,
            'remind_expire' => 1,
            'remind_traffic' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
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
                $this->getSurplusValue($user, $order);
                if ((int) $order->surplus_amount >= (int) $order->total_amount) {
                    $order->surplus_credit = (int) $order->surplus_amount - (int) $order->total_amount;
                    $order->total_amount = 0;
                } else {
                    $order->total_amount = (int) $order->total_amount - (int) $order->surplus_amount;
                }
            }
        };
        $service->applyLegacySurplus($user, $order);
        $order->save();
        return $order;
    }

    public function test_onetime_surplus_uses_source_snapshot_quota_when_plan_quota_increases_or_decreases(): void
    {
        $oldPlan = $this->makePlan(['transfer_enable' => 200, 'prices' => [Plan::PERIOD_ONETIME => 100]]);
        $newPlan = $this->makePlan(['transfer_enable' => 500, 'prices' => [Plan::PERIOD_MONTHLY => 200]]);
        $user = $this->makeUser(['expired_at' => 0]);

        // Purchase 200 GiB one-time plan for 10000 cents (freezes plan_snapshot.transfer_enable = 200).
        $oneTimeOrder = OrderService::createFromRequest($user, $oldPlan, Plan::PERIOD_ONETIME);
        $this->assertTrue((new OrderService($oneTimeOrder))->paid('CB-008-SRC-' . $oneTimeOrder->trade_no, ['trade_no' => $oneTimeOrder->trade_no, 'paid_amount_cents' => (int) $oneTimeOrder->total_amount + (int) ($oneTimeOrder->handling_amount ?? 0), 'paid_currency' => 'CNY']));

        // User consumed 100 GiB of the original 200 GiB -> 100 GiB unused -> 5000 surplus.
        DB::table('v2_user')->where('id', $user->id)->update([
            'u' => 60 * self::GB,
            'd' => 40 * self::GB,
        ]);

        // Case 1: plan transfer_enable is increased to 400 GiB after purchase -> surplus must still price at 200 GiB (5000).
        $oldPlan->update(['transfer_enable' => 400]);
        $upgradeUp = $this->stampLegacySurplus(OrderService::createFromRequest($user->fresh(), $newPlan, Plan::PERIOD_MONTHLY), $user->fresh());
        $this->assertSame(5000, (int) $upgradeUp->surplus_amount);
        $this->assertTrue((new OrderService($upgradeUp))->cancel());

        // Case 2: plan transfer_enable is decreased to 100 GiB after purchase -> surplus must still price at 200 GiB (5000).
        $oldPlan->update(['transfer_enable' => 100]);
        $upgradeDown = $this->stampLegacySurplus(OrderService::createFromRequest($user->fresh(), $newPlan, Plan::PERIOD_MONTHLY), $user->fresh());
        $this->assertSame(5000, (int) $upgradeDown->surplus_amount);
    }

    public function test_legacy_onetime_order_without_snapshot_falls_back_to_current_plan_and_logs(): void
    {
        $oldPlan = $this->makePlan(['transfer_enable' => 200, 'prices' => [Plan::PERIOD_ONETIME => 100]]);
        $newPlan = $this->makePlan(['transfer_enable' => 500, 'prices' => [Plan::PERIOD_MONTHLY => 200]]);
        $user = $this->makeUser([
            'plan_id' => $oldPlan->id,
            'transfer_enable' => 200 * self::GB,
            'u' => 50 * self::GB,
            'd' => 50 * self::GB,
            'expired_at' => null,
        ]);

        // Legacy completed order with SQL NULL plan_snapshot.
        $legacyOrder = Order::forceCreate([
            'user_id' => $user->id,
            'plan_id' => $oldPlan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_ONETIME,
            'trade_no' => 'LEG008-' . Str::random(8),
            'total_amount' => 10000,
            'balance_amount' => 0,
            'plan_snapshot' => null,
            'status' => Order::STATUS_COMPLETED,
            'created_at' => time() - 3600,
            'updated_at' => time() - 3600,
        ]);

        $logs = [];
        Log::listen(function (MessageLogged $event) use (&$logs) {
            if ($event->message === 'order.surplus.legacy_plan_fallback') {
                $logs[] = $event->context;
            }
        });

        $upgrade = $this->stampLegacySurplus(OrderService::createFromRequest($user->fresh(), $newPlan, Plan::PERIOD_MONTHLY), $user->fresh());

        // 100 GiB unused out of 200 GiB fallback -> 5000 cents.
        $this->assertSame(5000, (int) $upgrade->surplus_amount);
        $this->assertCount(1, $logs);
        $this->assertSame($legacyOrder->id, $logs[0]['source_order_id']);
        $this->assertSame($user->id, $logs[0]['user_id']);
        $this->assertTrue($logs[0]['missing_plan_snapshot']);
        $this->assertSame('current', $logs[0]['plan_source']);
    }

    public function test_active_topup_grant_does_not_enter_onetime_surplus_basis(): void
    {
        $oldPlan = $this->makePlan(['transfer_enable' => 200, 'prices' => [Plan::PERIOD_ONETIME => 100]]);
        $newPlan = $this->makePlan(['transfer_enable' => 500, 'prices' => [Plan::PERIOD_MONTHLY => 200]]);
        $user = $this->makeUser(['expired_at' => 0]);

        $oneTimeOrder = OrderService::createFromRequest($user, $oldPlan, Plan::PERIOD_ONETIME);
        $this->assertTrue((new OrderService($oneTimeOrder))->paid('CB-008-TOP-' . $oneTimeOrder->trade_no, ['trade_no' => $oneTimeOrder->trade_no, 'paid_amount_cents' => (int) $oneTimeOrder->total_amount + (int) ($oneTimeOrder->handling_amount ?? 0), 'paid_currency' => 'CNY']));

        // Simulate an active 100 GiB topup grant added to user.transfer_enable (now 300 GiB)
        // plus a completed topup order and 100 GiB used.
        DB::table('v2_user')->where('id', $user->id)->update([
            'transfer_enable' => 300 * self::GB,
            'u' => 60 * self::GB,
            'd' => 40 * self::GB,
            'next_reset_at' => time() + 20 * 86400,
        ]);
        $topupOrder = Order::forceCreate([
            'user_id' => $user->id,
            'plan_id' => $oldPlan->id,
            'type' => Order::TYPE_TRAFFIC_TOPUP,
            'period' => Plan::PERIOD_TRAFFIC_TOPUP,
            'trade_no' => 'TOP008-' . Str::random(8),
            'total_amount' => 1000,
            'balance_amount' => 0,
            'topup_portions' => 1,
            'status' => Order::STATUS_COMPLETED,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        TrafficTopup::create([
            'user_id' => $user->id,
            'order_id' => $topupOrder->id,
            'cycle_end_at' => time() + 20 * 86400,
            'cycle_reset_count' => 0,
            'amount_bytes' => 100 * self::GB,
            'status' => TrafficTopup::STATUS_APPLIED,
        ]);

        // Even if the plan's transfer_enable was also changed to 400 GiB and user has +100 GiB topup,
        // surplus prices strictly off origin_quota_gb = 200 GiB -> 100 GiB unused -> 5000 cents,
        // and topupOrder is excluded from surplus_order_ids.
        $oldPlan->update(['transfer_enable' => 400]);
        $upgrade = $this->stampLegacySurplus(OrderService::createFromRequest($user->fresh(), $newPlan, Plan::PERIOD_MONTHLY), $user->fresh());
        $this->assertSame(5000, (int) $upgrade->surplus_amount);
        $this->assertSame([$oneTimeOrder->id], array_map('intval', $upgrade->surplus_order_ids));
        $this->assertTrue((new OrderService($upgrade))->cancel());

        // When usage exceeds origin_quota_gb (250 GiB used > 200 GiB paid, inside the +100 GiB topup),
        // surplus_amount must clamp to 0 and never monetize the topup bytes.
        DB::table('v2_user')->where('id', $user->id)->update([
            'u' => 150 * self::GB,
            'd' => 100 * self::GB,
        ]);
        $upgradeOverused = $this->stampLegacySurplus(OrderService::createFromRequest($user->fresh(), $newPlan, Plan::PERIOD_MONTHLY), $user->fresh());
        $this->assertSame(0, (int) $upgradeOverused->surplus_amount);
    }

    public function test_onetime_basis_flows_into_open_period_balance_credit(): void
    {
        // F-TP-11-24: the cases above stop at creation-time stamping (or
        // cancel). This one opens the upgrade for real: the onetime basis
        // must survive open-period reverification and land in the user's
        // balance as surplus_credit, with the source order marked.
        $oldPlan = $this->makePlan(['transfer_enable' => 200, 'prices' => [Plan::PERIOD_ONETIME => 100]]);
        $newPlan = $this->makePlan(['transfer_enable' => 500, 'prices' => [Plan::PERIOD_MONTHLY => 20]]); // 2000 cents
        $user = $this->makeUser(['expired_at' => 0]);

        $oneTimeOrder = OrderService::createFromRequest($user, $oldPlan, Plan::PERIOD_ONETIME);
        $this->assertTrue((new OrderService($oneTimeOrder))->paid('CB-008-OPEN-' . $oneTimeOrder->trade_no, ['trade_no' => $oneTimeOrder->trade_no, 'paid_amount_cents' => (int) $oneTimeOrder->total_amount + (int) ($oneTimeOrder->handling_amount ?? 0), 'paid_currency' => 'CNY']));

        // 100 GiB used of the 200 GiB snapshot quota -> 5000 surplus.
        DB::table('v2_user')->where('id', $user->id)->update([
            'u' => 60 * self::GB,
            'd' => 40 * self::GB,
        ]);

        $upgrade = $this->stampLegacySurplus(OrderService::createFromRequest($user->fresh(), $newPlan, Plan::PERIOD_MONTHLY), $user->fresh());
        $this->assertSame(5000, (int) $upgrade->surplus_amount);
        $this->assertSame(3000, (int) $upgrade->surplus_credit);
        $this->assertSame(0, (int) $upgrade->total_amount);

        // Shrink the source plan's CURRENT quota after creation: an
        // open-period re-price off the current plan (100 GiB, fully used)
        // would find zero surplus. The snapshot basis must still win.
        $oldPlan->update(['transfer_enable' => 100]);

        $balanceBefore = (int) $user->fresh()->balance;
        $this->assertTrue((new OrderService($upgrade))->paid('CB-008-OPENUP-' . $upgrade->trade_no, ['trade_no' => $upgrade->trade_no, 'paid_amount_cents' => (int) $upgrade->total_amount + (int) ($upgrade->handling_amount ?? 0), 'paid_currency' => 'CNY']));

        $this->assertSame(Order::STATUS_COMPLETED, (int) $upgrade->fresh()->status);
        $this->assertSame($balanceBefore + 3000, (int) $user->fresh()->balance);
        $this->assertSame(Order::STATUS_DISCOUNTED, (int) $oneTimeOrder->fresh()->status);
        // Creation-period fields were not rewritten by open().
        $this->assertSame(5000, (int) $upgrade->fresh()->surplus_amount);
        $this->assertSame(3000, (int) $upgrade->fresh()->surplus_credit);
    }
}

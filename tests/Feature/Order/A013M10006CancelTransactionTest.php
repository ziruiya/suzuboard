<?php

namespace Tests\Feature\Order;

use App\Models\Coupon;
use App\Models\EnterpriseInventoryKit;
use App\Models\EnterpriseOrderIntent;
use App\Models\MachineFulfillment;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\Enterprise\EnterpriseAssignmentService;
use App\Services\Enterprise\EnterpriseGroupMembershipService;
use App\Services\Enterprise\EnterpriseInventoryService;
use App\Services\Enterprise\EnterpriseReplenishmentService;
use App\Services\Machine\MachineFulfillmentService;
use App\Services\Machine\MachineNodeProbe;
use App\Services\Machine\MachineNodeProvisioner;
use App\Services\Machine\MachineNotificationService;
use App\Services\OrderService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Enterprise\EnterpriseTestCase;

class A013M10006CancelTransactionTest extends EnterpriseTestCase
{
    private function makeDualPlanWithCoupon(): array
    {
        $kit = $this->buildReadyKit();
        $plan = Plan::create([
            'group_id' => $this->templateGroup->id,
            'transfer_enable' => 500,
            'name' => '业务-双面取消测试套餐',
            'speed_limit' => null,
            'show' => 1,
            'sort' => 9,
            'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 200],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
            'device_limit' => 2,
            'enterprise_purpose_required' => 1,
            'machine_region_required' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        $coupon = Coupon::create([
            'code' => 'CANCEL006-' . uniqid(),
            'name' => 'Test Coupon',
            'type' => 1, // amount discount
            'value' => 1000,
            'limit_use' => 5,
            'started_at' => time() - 60,
            'ended_at' => time() + 3600,
            'show' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        return [$kit, $plan, $coupon];
    }

    public function test_cancel_failure_in_release_hold_rolls_back_order_coupon_balance_and_fulfillment(): void
    {
        [$kit, $plan, $coupon] = $this->makeDualPlanWithCoupon();
        $user = $this->makeUser(['balance' => 5000]);

        $order = OrderService::createFromRequest(
            $user,
            $plan,
            Plan::PERIOD_MONTHLY,
            $coupon->code,
            'JP_TIKTOK',
            'JP'
        );

        // BALANCE-CAP-20261221: creation now only records the balance
        // split; the deduction lands at checkout settlement. Settle to
        // reach the state this test exercises (balance actually taken).
        (new OrderService($order))->settleBalanceAtCheckout();

        $this->assertSame(0, (int) $user->fresh()->balance);
        $this->assertSame(4, (int) $coupon->fresh()->limit_use);
        $this->assertSame(EnterpriseInventoryKit::STATUS_HELD, $kit->fresh()->status);
        $intent = EnterpriseOrderIntent::where('order_id', $order->id)->firstOrFail();
        $this->assertSame(EnterpriseOrderIntent::STATUS_HELD, $intent->status);
        $fulfillment = MachineFulfillment::where('order_id', $order->id)->firstOrFail();
        $this->assertSame(MachineFulfillment::STATUS_WAITING_PAYMENT, $fulfillment->status);

        // Inject failure inside releaseHold's nested DB::transaction (savepoint).
        $this->app->instance(
            EnterpriseAssignmentService::class,
            new class(
                app(EnterpriseInventoryService::class),
                app(EnterpriseGroupMembershipService::class),
                app(EnterpriseReplenishmentService::class),
            ) extends EnterpriseAssignmentService {
                // R2-P3-063 (F-P-19-21): signature synced to the bool-returning releaseHold; body unchanged (still throws).
                public function releaseHold(EnterpriseOrderIntent $intent, string $reason): bool
                {
                    DB::transaction(function () {
                        throw new \RuntimeException('injected releaseHold failure');
                    });
                }
            }
        );

        $result = (new OrderService($order))->cancel();

        $this->assertFalse($result);
        $this->assertSame(Order::STATUS_PENDING, (int) $order->fresh()->status);
        $this->assertSame(0, (int) $user->fresh()->balance);
        $this->assertSame(4, (int) $coupon->fresh()->limit_use);
        $this->assertSame(EnterpriseOrderIntent::STATUS_HELD, $intent->fresh()->status);
        $this->assertSame(EnterpriseInventoryKit::STATUS_HELD, $kit->fresh()->status);
        $this->assertSame(MachineFulfillment::STATUS_WAITING_PAYMENT, $fulfillment->fresh()->status);
    }

    public function test_cancel_failure_in_cancel_for_order_rolls_back_release_hold_and_order(): void
    {
        [$kit, $plan, $coupon] = $this->makeDualPlanWithCoupon();
        $user = $this->makeUser(['balance' => 5000]);

        $order = OrderService::createFromRequest(
            $user,
            $plan,
            Plan::PERIOD_MONTHLY,
            $coupon->code,
            'JP_TIKTOK',
            'JP'
        );

        // BALANCE-CAP-20261221: creation now only records the balance
        // split; the deduction lands at checkout settlement. Settle to
        // reach the state this test exercises (balance actually taken).
        (new OrderService($order))->settleBalanceAtCheckout();

        $intent = EnterpriseOrderIntent::where('order_id', $order->id)->firstOrFail();
        $fulfillment = MachineFulfillment::where('order_id', $order->id)->firstOrFail();

        // releaseHold() runs first (with nested savepoint) and succeeds locally,
        // then cancelForOrder() throws -> outer transaction must roll back EVERYTHING
        // including releaseHold()'s kit/intent changes.
        $this->app->instance(
            MachineFulfillmentService::class,
            new class(
                app(MachineNodeProvisioner::class),
                app(MachineNodeProbe::class),
                app(EnterpriseGroupMembershipService::class),
                app(MachineNotificationService::class),
            ) extends MachineFulfillmentService {
                public function cancelForOrder(Order $order): void
                {
                    throw new \RuntimeException('injected cancelForOrder failure');
                }
            }
        );

        $result = (new OrderService($order))->cancel();

        $this->assertFalse($result);
        $this->assertSame(Order::STATUS_PENDING, (int) $order->fresh()->status);
        $this->assertSame(0, (int) $user->fresh()->balance);
        $this->assertSame(4, (int) $coupon->fresh()->limit_use);
        $this->assertSame(EnterpriseOrderIntent::STATUS_HELD, $intent->fresh()->status);
        $this->assertSame(EnterpriseInventoryKit::STATUS_HELD, $kit->fresh()->status);
        $this->assertSame(MachineFulfillment::STATUS_WAITING_PAYMENT, $fulfillment->fresh()->status);
    }

    public function test_cancel_normal_commits_all_four_surfaces_atomically(): void
    {
        [$kit, $plan, $coupon] = $this->makeDualPlanWithCoupon();
        $user = $this->makeUser(['balance' => 5000]);

        $order = OrderService::createFromRequest(
            $user,
            $plan,
            Plan::PERIOD_MONTHLY,
            $coupon->code,
            'JP_TIKTOK',
            'JP'
        );

        // BALANCE-CAP-20261221: creation now only records the balance
        // split; the deduction lands at checkout settlement. Settle to
        // reach the state this test exercises (balance actually taken).
        (new OrderService($order))->settleBalanceAtCheckout();

        $intent = EnterpriseOrderIntent::where('order_id', $order->id)->firstOrFail();
        $fulfillment = MachineFulfillment::where('order_id', $order->id)->firstOrFail();

        $result = (new OrderService($order))->cancel();

        $this->assertTrue($result);
        $this->assertSame(Order::STATUS_CANCELLED, (int) $order->fresh()->status);
        $this->assertSame(5000, (int) $user->fresh()->balance);
        $this->assertSame(5, (int) $coupon->fresh()->limit_use);
        $this->assertSame(EnterpriseOrderIntent::STATUS_FAILED, $intent->fresh()->status);
        $this->assertSame(EnterpriseInventoryKit::STATUS_READY, $kit->fresh()->status);
        $this->assertNull($kit->fresh()->held_order_id);
        $this->assertSame(MachineFulfillment::STATUS_CANCELLED, $fulfillment->fresh()->status);
    }

    public function test_cancel_is_idempotent_second_cancel_refunds_nothing_twice(): void
    {
        [$kit, $plan, $coupon] = $this->makeDualPlanWithCoupon();
        $user = $this->makeUser(['balance' => 5000]);

        $order = OrderService::createFromRequest(
            $user,
            $plan,
            Plan::PERIOD_MONTHLY,
            $coupon->code,
            'JP_TIKTOK',
            'JP'
        );
        (new OrderService($order))->settleBalanceAtCheckout();
        $this->assertSame(0, (int) $user->fresh()->balance);
        $this->assertSame(4, (int) $coupon->fresh()->limit_use);

        $intent = EnterpriseOrderIntent::where('order_id', $order->id)->firstOrFail();
        $fulfillment = MachineFulfillment::where('order_id', $order->id)->firstOrFail();

        $this->assertTrue((new OrderService($order))->cancel());
        $this->assertSame(Order::STATUS_CANCELLED, (int) $order->fresh()->status);
        $this->assertSame(5000, (int) $user->fresh()->balance);
        $this->assertSame(5, (int) $coupon->fresh()->limit_use);

        // Second cancel on the same (now CANCELLED) order must be a no-op:
        // no second balance refund, no second coupon limit_use release,
        // no state drift on any of the four surfaces.
        $this->assertFalse((new OrderService($order->fresh()))->cancel());
        $this->assertSame(Order::STATUS_CANCELLED, (int) $order->fresh()->status);
        $this->assertSame(5000, (int) $user->fresh()->balance);
        $this->assertSame(5, (int) $coupon->fresh()->limit_use);
        $this->assertSame(EnterpriseOrderIntent::STATUS_FAILED, $intent->fresh()->status);
        $this->assertSame(EnterpriseInventoryKit::STATUS_READY, $kit->fresh()->status);
        $this->assertNull($kit->fresh()->held_order_id);
        $this->assertSame(MachineFulfillment::STATUS_CANCELLED, $fulfillment->fresh()->status);

        // Third cancel: still nothing moves.
        $this->assertFalse((new OrderService($order->fresh()))->cancel());
        $this->assertSame(5000, (int) $user->fresh()->balance);
        $this->assertSame(5, (int) $coupon->fresh()->limit_use);
    }

    public function test_cancel_noop_branches_without_intent_or_without_waiting_fulfillment(): void
    {
        $plainPlan = Plan::create([
            'group_id' => $this->ordinaryGroup->id,
            'transfer_enable' => 100,
            'name' => '普通套餐',
            'speed_limit' => null,
            'show' => 1,
            'sort' => 1,
            'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 50],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
            'device_limit' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        // Case 1: ordinary order with no intent and no fulfillment -> releaseHold not called.
        $spy = new class(
            app(EnterpriseInventoryService::class),
            app(EnterpriseGroupMembershipService::class),
            app(EnterpriseReplenishmentService::class),
        ) extends EnterpriseAssignmentService {
            public int $releaseCalls = 0;
            // R2-P3-063 (F-P-19-21): signature synced to the bool-returning releaseHold; spy behaviour unchanged.
            public function releaseHold(EnterpriseOrderIntent $intent, string $reason): bool
            {
                $this->releaseCalls++;
                return parent::releaseHold($intent, $reason);
            }
        };
        $this->app->instance(EnterpriseAssignmentService::class, $spy);

        $user1 = $this->makeUser();
        $ordinaryOrder = OrderService::createFromRequest($user1, $plainPlan, Plan::PERIOD_MONTHLY);
        $this->assertTrue((new OrderService($ordinaryOrder))->cancel());
        $this->assertSame(Order::STATUS_CANCELLED, (int) $ordinaryOrder->fresh()->status);
        $this->assertSame(0, $spy->releaseCalls);

        // Case 2: non-HELD intent and non-WAITING_PAYMENT fulfillment remain untouched (no-op).
        $user2 = $this->makeUser();
        $order2 = OrderService::createFromRequest($user2, $plainPlan, Plan::PERIOD_MONTHLY);
        $intent2 = EnterpriseOrderIntent::create([
            'user_id' => $user2->id,
            'order_id' => $order2->id,
            'purpose_id' => $this->purpose->id,
            'status' => EnterpriseOrderIntent::STATUS_DELIVERED,
        ]);
        $fulfillment2 = MachineFulfillment::forceCreate([
            'order_id' => $order2->id,
            'user_id' => $user2->id,
            'plan_id' => $plainPlan->id,
            'region_code' => 'JP',
            'region_name' => '日本',
            'status' => MachineFulfillment::STATUS_PAID_PENDING_PURCHASE,
        ]);

        $this->assertTrue((new OrderService($order2))->cancel());
        $this->assertSame(Order::STATUS_CANCELLED, (int) $order2->fresh()->status);
        $this->assertSame(1, $spy->releaseCalls);
        $this->assertSame(EnterpriseOrderIntent::STATUS_DELIVERED, $intent2->fresh()->status);
        $this->assertSame(MachineFulfillment::STATUS_PAID_PENDING_PURCHASE, $fulfillment2->fresh()->status);
    }
}

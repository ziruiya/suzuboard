<?php

namespace Tests\Feature\Machine;

use App\Exceptions\ApiException;
use App\Models\EnterpriseInventoryAlert;
use App\Models\MachineFulfillment;
use App\Models\MachineFulfillmentLog;
use App\Models\Order;
use App\Services\Machine\MachineFulfillmentService;
use App\Services\OrderService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class Plan7LaunchCapTest extends MachineTestCase
{
    private function setCap(int $cap): void
    {
        admin_setting([MachineFulfillmentService::LAUNCH_CAP_SETTING => $cap]);
    }

    public function test_default_cap_rejects_second_checkout_without_creating_rows(): void
    {
        $this->assertSame(1, $this->service()->launchCap());
        $this->buyMachinePlan($this->makeUser());
        try {
            $this->buyMachinePlan($this->makeUser());
            $this->fail('second checkout must be rejected while the first occupies the launch slot');
        } catch (ApiException $e) {
            $this->assertStringContainsString('同时仅接受一笔订单', $e->getMessage());
        }
        $this->assertSame(1, Order::count());
        $this->assertSame(1, MachineFulfillment::count());
    }

    public function test_cancelled_and_reclaimed_fulfillments_release_the_launch_slot(): void
    {
        $first = $this->buyMachinePlan($this->makeUser());
        (new OrderService($first))->cancel();
        $second = $this->buyMachinePlan($this->makeUser());
        $this->assertSame(2, MachineFulfillment::count());

        $secondFulfillment = MachineFulfillment::where('order_id', $second->id)->firstOrFail();
        $secondFulfillment->status = MachineFulfillment::STATUS_RECLAIMED;
        $secondFulfillment->save();
        $third = $this->buyMachinePlan($this->makeUser());
        $this->assertNotNull(MachineFulfillment::where('order_id', $third->id)->first());
        $this->assertSame(3, MachineFulfillment::count());
    }

    public function test_mark_paid_rechecks_cap_and_tick_promotes_after_slot_is_released(): void
    {
        $this->setCap(0);
        $userA = $this->makeUser();
        $userB = $this->makeUser();
        $orderA = $this->buyMachinePlan($userA);
        $orderB = $this->buyMachinePlan($userB);
        $fulfillmentA = MachineFulfillment::where('order_id', $orderA->id)->firstOrFail();
        $fulfillmentB = MachineFulfillment::where('order_id', $orderB->id)->firstOrFail();

        $this->setCap(1);
        $fulfillmentB->status = MachineFulfillment::STATUS_CANCELLED;
        $fulfillmentB->save();
        $this->payOrder($orderA);
        $this->assertSame(MachineFulfillment::STATUS_PAID_PENDING_PURCHASE, $fulfillmentA->fresh()->status);

        $fulfillmentB->status = MachineFulfillment::STATUS_WAITING_PAYMENT;
        $fulfillmentB->save();
        $orderB->status = Order::STATUS_PROCESSING;
        $orderB->paid_at = time();
        $orderB->save();
        $this->service()->tick();
        $this->assertSame(MachineFulfillment::STATUS_WAITING_PAYMENT, $fulfillmentB->fresh()->status);
        $this->assertTrue(MachineFulfillmentLog::where('fulfillment_id', $fulfillmentB->id)
            ->where('event', 'fulfillment.launch_cap_blocked')->exists());
        $this->assertTrue(EnterpriseInventoryAlert::where('alert_type', 'machine_launch_cap_blocked')->exists());

        $fulfillmentA->status = MachineFulfillment::STATUS_CANCELLED;
        $fulfillmentA->save();
        $this->service()->tick();
        $this->assertSame(MachineFulfillment::STATUS_PAID_PENDING_PURCHASE, $fulfillmentB->fresh()->status);
    }

    public function test_delivered_renewal_folds_without_consuming_another_slot(): void
    {
        $user = $this->makeUser();
        $fulfillment = $this->deliverFor($user);
        $renewal = $this->buyMachinePlan($user->fresh(), null);

        $this->assertSame(1, MachineFulfillment::count());
        $this->assertSame((int) $fulfillment->id, (int) MachineFulfillment::firstOrFail()->id);
        $this->assertSame($fulfillment->region_code, $renewal->machine_region_code);
    }

    public function test_zero_cap_allows_multiple_orders(): void
    {
        $this->setCap(0);
        $this->buyMachinePlan($this->makeUser());
        $this->buyMachinePlan($this->makeUser());
        $this->assertSame(2, MachineFulfillment::count());
    }

    public function test_reclaim_pending_counts_for_same_user_repurchase_at_default_cap(): void
    {
        $userA = $this->makeUser();
        $userB = $this->makeUser();
        $fulfillmentA = $this->deliverFor($userA);

        $userA->expired_at = time() - 60;
        $userA->save();
        $this->service()->tick();
        Carbon::setTestNow(now()->addHours(49));
        $this->service()->tick();
        Carbon::setTestNow();
        $fulfillmentA = $fulfillmentA->fresh();
        $this->assertSame(MachineFulfillment::STATUS_RECLAIM_PENDING, $fulfillmentA->status);

        try {
            $this->buyMachinePlan($userB);
            $this->fail('another user must remain blocked by the reclaim-pending launch slot');
        } catch (ApiException $e) {
            $this->assertStringContainsString('同时仅接受一笔订单', $e->getMessage());
        }

        try {
            $this->buyMachinePlan($userA->fresh());
            $this->fail('same user repurchase must be rejected while its reclaim-pending fulfilment occupies the launch slot');
        } catch (ApiException $e) {
            $this->assertStringContainsString('同时仅接受一笔订单', $e->getMessage());
        }
        $this->assertSame(1, MachineFulfillment::count());
    }

    public function test_reclaim_pending_is_not_excluded_at_zero_cap_and_stays_reclaim_pending(): void
    {
        $this->setCap(0);
        $user = $this->makeUser();
        $fulfillmentA = $this->deliverFor($user);

        $user->expired_at = time() - 60;
        $user->save();
        $this->service()->tick();
        Carbon::setTestNow(now()->addHours(49));
        $this->service()->tick();
        Carbon::setTestNow();
        $fulfillmentA = $fulfillmentA->fresh();
        $this->assertSame(MachineFulfillment::STATUS_RECLAIM_PENDING, $fulfillmentA->status);

        $order = $this->buyMachinePlan($user->fresh());
        $this->payOrder($order);
        $fulfillmentB = MachineFulfillment::where('order_id', $order->id)->firstOrFail();
        $this->assertNotSame($fulfillmentA->id, $fulfillmentB->id);
        $this->assertSame(MachineFulfillment::STATUS_PAID_PENDING_PURCHASE, $fulfillmentB->fresh()->status);
        $this->assertSame(MachineFulfillment::STATUS_RECLAIM_PENDING, $fulfillmentA->fresh()->status);
    }

    /**
     * F-TP-09-36: this is NOT a cross-connection race test, and no
     * longer claims to be one. Both createForOrder() calls run on the
     * same connection, so the inner DB::beginTransaction() is only a
     * savepoint and the second call necessarily sees the first call's
     * uncommitted fulfilment. What is pinned here is the cap-counting
     * behaviour itself: an in-flight (uncommitted) fulfilment already
     * occupies the launch slot for a nested caller, and rolling the
     * nested unit back leaves exactly the outer fulfilment. Genuine
     * two-process contention for the slot (the InnoDB plan-row lock
     * taken by lockForUpdate()) is covered only by
     * Plan7LaunchCapMysqlRaceTest, gated on an isolated MySQL 5.7
     * instance (P7_MYSQL_RACE) — lockForUpdate() is a no-op on
     * SQLite, so the production guarantee cannot be reproduced in
     * this default suite.
     */
    public function test_launch_cap_counts_uncommitted_fulfillment_within_nested_savepoints(): void
    {
        $this->setCap(0);
        $userA = $this->makeUser();
        $userB = $this->makeUser();
        $orderA = $this->buyMachinePlan($userA);
        $orderB = $this->buyMachinePlan($userB);
        MachineFulfillment::query()->delete();
        $this->setCap(1);

        DB::beginTransaction();
        $this->service()->createForOrder($orderA, $this->machinePlan, 'JP', $userA);

        DB::beginTransaction();
        try {
            $this->service()->createForOrder($orderB, $this->machinePlan, 'JP', $userB);
            $this->fail('second checkout must be rejected while the first occupies the launch slot');
        } catch (ApiException $e) {
            $this->assertStringContainsString('同时仅接受一笔订单', $e->getMessage());
        }
        DB::rollBack();
        DB::commit();

        $this->assertSame(1, MachineFulfillment::count());
        $this->assertSame((int) $orderA->id, (int) MachineFulfillment::firstOrFail()->order_id);
    }
}

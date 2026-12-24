<?php

namespace Tests\Feature\Enterprise;

use App\Models\EnterpriseOrderIntent;
use App\Models\MachineFulfillment;
use App\Models\Order;
use App\Models\Plan;
use App\Services\OrderService;

class OrderPlanGroupTest extends EnterpriseTestCase
{
    public function test_first_purchase_without_stock_restores_no_group(): void
    {
        $user = $this->makeUser(['group_id' => null]);
        $order = OrderService::createFromRequest(
            $user, $this->enterprisePlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK'
        );
        $this->payOrderWithReconciledEvidence($order);
        $this->assertSame(EnterpriseOrderIntent::STATUS_PAID_WAITING_INVENTORY,
            EnterpriseOrderIntent::where('order_id', $order->id)->firstOrFail()->status);
        $this->assertNull($user->fresh()->group_id);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->fresh()->status);
    }

    private function longPlan(bool $machine = false): Plan
    {
        $plan = $this->enterprisePlan->replicate();
        $plan->id = 3;
        $plan->enterprise_purpose_required = !$machine;
        $plan->machine_region_required = $machine;
        $plan->prices = [Plan::PERIOD_YEARLY => 199];
        $plan->save();
        // DB-06: override map is test-controlled input keyed by the actual
        // fixture plan id, not a production-config readback (see Gate E-4).
        config(['plan_period_groups.overrides' => [$plan->id => [
            Plan::PERIOD_HALF_YEARLY => 2, Plan::PERIOD_YEARLY => 2,
            Plan::PERIOD_TWO_YEARLY => 2, Plan::PERIOD_THREE_YEARLY => 2,
        ]]]);
        return $plan;
    }

    public function test_long_period_preserves_restored_group_including_null(): void
    {
        $plan = $this->longPlan();
        foreach ([null, 4] as $previous) {
            $user = $this->makeUser(['group_id' => $previous]);
            $order = OrderService::createFromRequest($user, $plan, Plan::PERIOD_YEARLY, null, 'JP_TIKTOK');
            $this->payOrderWithReconciledEvidence($order);
            $this->assertSame(EnterpriseOrderIntent::STATUS_PAID_WAITING_INVENTORY,
                EnterpriseOrderIntent::where('order_id', $order->id)->firstOrFail()->status);
            $this->assertSame($previous, $user->fresh()->group_id);
        }
    }

    public function test_long_period_preserves_delivered_kit_group(): void
    {
        $kit = $this->buildReadyKit();
        $this->registerRulePair();
        $user = $this->makeUser();
        $order = OrderService::createFromRequest($user, $this->longPlan(), Plan::PERIOD_YEARLY, null, 'JP_TIKTOK');
        $this->payOrderWithReconciledEvidence($order);
        $intent = EnterpriseOrderIntent::where('order_id', $order->id)->firstOrFail();
        $this->assertSame(EnterpriseOrderIntent::STATUS_DELIVERED, $intent->status);
        $this->assertSame($kit->id, $intent->kit_id);
        $this->assertNotSame(2, (int) $kit->stock_group_id);
        $this->assertSame((int) $kit->stock_group_id, $user->fresh()->group_id);

        $renewal = OrderService::createFromRequest(
            $user->fresh(), $order->plan, Plan::PERIOD_YEARLY, null, 'JP_TIKTOK'
        );
        $this->payOrderWithReconciledEvidence($renewal);
        $renewed = EnterpriseOrderIntent::where('order_id', $renewal->id)->firstOrFail();
        $this->assertSame(EnterpriseOrderIntent::STATUS_DELIVERED, $renewed->status);
        $this->assertSame($kit->id, $renewed->kit_id);
        $this->assertSame((int) $kit->stock_group_id, $user->fresh()->group_id);
    }

    public function test_long_period_preserves_machine_group_using_frozen_region_flag(): void
    {
        $plan = $this->longPlan(true);
        $user = $this->makeUser();
        $order = OrderService::createFromRequest($user, $plan, Plan::PERIOD_YEARLY, null, null, 'JP');
        $row = MachineFulfillment::where('order_id', $order->id)->firstOrFail();
        $row->status = MachineFulfillment::STATUS_DELIVERED;
        $deliveredGroup = $this->makeGroup('机器交付分组');
        $row->group_id = $deliveredGroup->id;
        $row->save();
        // Isolate the snapshot trigger from the independent region-code trigger.
        $order->machine_region_code = null;
        $order->save();
        $plan->update(['machine_region_required' => false]);
        $this->assertTrue($order->fresh()->plan_snapshot['machine_region_required']);
        $this->payOrderWithReconciledEvidence($order);
        $this->assertSame($deliveredGroup->id, (int) $user->fresh()->group_id);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->fresh()->status);
        $this->assertSame(MachineFulfillment::STATUS_DELIVERED, $row->fresh()->status);
    }
}

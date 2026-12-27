<?php

namespace Tests\Feature\Enterprise;

use App\Models\MachineFulfillment;
use App\Models\Order;
use App\Models\Plan;
use App\Services\OrderService;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;

class OrderPlanSnapshotTest extends EnterpriseTestCase
{
    private function purchase(string $period): Order
    {
        $this->enterprisePlan->update([
            'enterprise_purpose_required' => false,
            'machine_region_required' => false,
            'prices' => [$period => 99],
            'speed_limit' => 42,
        ]);
        return OrderService::createFromRequest($this->makeUser(), $this->enterprisePlan, $period)->fresh();
    }

    public function test_period_and_one_time_keep_all_five_fields(): void
    {
        foreach ([Plan::PERIOD_MONTHLY, Plan::PERIOD_ONETIME] as $period) {
            $order = $this->purchase($period);
            $this->assertSame([
                'transfer_enable' => 500, 'group_id' => 5, 'speed_limit' => 42,
                'device_limit' => 2, 'machine_region_required' => false,
            ], $order->plan_snapshot);
            // A real delivery would replace group 5 if the live machine flag leaked in.
            MachineFulfillment::forceCreate([
                'order_id' => $order->id, 'user_id' => $order->user_id,
                'plan_id' => $order->plan_id, 'region_code' => 'JP', 'region_name' => '日本',
                'status' => MachineFulfillment::STATUS_DELIVERED, 'group_id' => 4,
            ]);
            $this->enterprisePlan->update([
                'transfer_enable' => 888, 'group_id' => 3, 'speed_limit' => 99,
                'device_limit' => 7, 'machine_region_required' => true,
            ]);
            $this->payOrderWithReconciledEvidence($order);
            $user = $order->fresh()->user;
            $this->assertSame(500 * 1073741824, $user->transfer_enable);
            $this->assertSame(5, $user->group_id);
            $this->assertSame(42, $user->speed_limit);
            $this->assertSame(2, $user->device_limit);
            $this->enterprisePlan->update(['transfer_enable' => 500, 'group_id' => 5, 'speed_limit' => 42, 'device_limit' => 2, 'machine_region_required' => false]);
        }
    }

    public function test_admin_assignment_and_topup_freeze_before_payment(): void
    {
        $plan = $this->enterprisePlan;
        $plan->update(['enterprise_purpose_required' => false]);
        $user = $this->makeUser();
        // DB-08: assignment goes through the real admin route
        // (secure_path + 'admin' middleware) with a Sanctum admin.
        Sanctum::actingAs($this->makeUser(['is_admin' => 1]));
        $this->postJson($this->adminPath('/order/assign'), [
            'plan_id' => $plan->id, 'email' => $user->email,
            'total_amount' => 9900, 'period' => 'month_price',
        ])->assertOk();
        $order = Order::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(500, $order->plan_snapshot['transfer_enable']);
        $this->payOrderWithReconciledEvidence($order);

        // Keep the fixture outside the last 24 hours of a reset cycle.
        $user->newQuery()->whereKey($user->id)->update(['next_reset_at' => time() + 10 * 86400]);
        $plan->update(['transfer_enable' => 700]);
        $topup = OrderService::createTopupOrder($user->fresh(), 1);
        $this->assertSame(700, $topup->fresh()->plan_snapshot['transfer_enable']);
        $this->assertSame(500, $order->fresh()->plan_snapshot['transfer_enable']);
    }

    public function test_admin_assign_route_rejects_anonymous_and_non_admin(): void
    {
        $user = $this->makeUser();
        $payload = [
            'plan_id' => $this->enterprisePlan->id, 'email' => $user->email,
            'total_amount' => 9900, 'period' => 'month_price',
        ];
        $this->postJson($this->adminPath('/order/assign'), $payload)->assertForbidden();
        Sanctum::actingAs($this->makeUser());
        $this->postJson($this->adminPath('/order/assign'), $payload)->assertForbidden();
        $this->assertSame(0, Order::where('user_id', $user->id)->count());
    }

    private function adminPath(string $path): string
    {
        return '/api/v2/' . admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())
        ) . $path;
    }

    public function test_only_sql_null_uses_current_plan_and_logs_order_id(): void
    {
        $order = $this->purchase(Plan::PERIOD_MONTHLY);
        $order->plan_snapshot = null;
        $order->save();
        $this->enterprisePlan->update(['group_id' => 4]);
        $logs = [];
        Log::listen(function (MessageLogged $event) use (&$logs) {
            if ($event->message === 'order.open.legacy_plan_fallback') {
                $logs[] = $event->context;
            }
        });
        $this->payOrderWithReconciledEvidence($order);
        $this->assertSame(4, $order->fresh()->user->group_id);
        $this->assertSame([[
            'order_id' => $order->id, 'missing_plan_snapshot' => true, 'plan_source' => 'current',
        ]], $logs);

        $partial = $this->purchase(Plan::PERIOD_MONTHLY);
        $partial->plan_snapshot = [];
        $partial->save();
        $this->payOrderWithReconciledEvidence($partial);
        $user = $partial->fresh()->user;
        $this->assertSame(0, $user->transfer_enable);
        $this->assertNull($user->group_id);
        $this->assertNull($user->speed_limit);
        $this->assertNull($user->device_limit);
        $this->assertCount(1, $logs);
    }
}

<?php

namespace Tests\Feature\Order;

use App\Exceptions\ApiException;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\CouponService;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class A016CouponUserLimitTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'a016-coupon-' . Str::random(10) . '@example.test',
            'password' => bcrypt('password'),
            'uuid' => (string) Str::uuid(),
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

    private function makePlan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'group_id' => null,
            'transfer_enable' => 10,
            'name' => 'A016 Coupon Plan ' . Str::random(6),
            'speed_limit' => null,
            'show' => 1,
            'sort' => 1,
            'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 100],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
            'device_limit' => 3,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function makeCoupon(array $overrides = []): Coupon
    {
        $now = time();
        return Coupon::create(array_merge([
            'code' => 'COUPON-' . strtoupper(Str::random(8)),
            'name' => 'Test Coupon',
            'type' => 1,
            'value' => 1000,
            'show' => 1,
            'limit_use' => 100,
            'limit_use_with_user' => 1,
            'limit_plan_ids' => null,
            'limit_period' => null,
            'started_at' => $now - 600,
            'ended_at' => $now + 3600,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
    }

    private function makeOrder(User $user, Plan $plan, Coupon $coupon, int $status): Order
    {
        $now = time();
        return Order::forceCreate([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'coupon_id' => $coupon->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'A016_' . Str::random(16),
            'total_amount' => 9000,
            'status' => $status,
            'commission_status' => 0,
            'commission_balance' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function test_m13_m1_009_pending_order_counts_toward_per_user_coupon_limit(): void
    {
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $coupon = $this->makeCoupon(['limit_use_with_user' => 1]);
        $this->makeOrder($user, $plan, $coupon, Order::STATUS_PENDING);

        $service = new CouponService($coupon->code);
        $service->setUserId($user->id);
        $service->setPlanId($plan->id);
        $service->setPeriod(Plan::PERIOD_MONTHLY);

        $this->assertFalse($service->checkLimitUseWithUser());

        try {
            $service->check();
            $this->fail('PENDING order occupying coupon must block reuse when limit_use_with_user=1.');
        } catch (ApiException $e) {
            $this->assertSame('该优惠券每人只能用 1 次', $e->getMessage(), 'rejection must come from the per-user limit gate, not any other coupon check');
        }

        // CouponService::use() also calls check() and must reject.
        $newOrder = new Order();
        $newOrder->forceFill([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'period' => Plan::PERIOD_MONTHLY,
            'total_amount' => 10000,
        ]);
        $ordersBefore = Order::count();
        $limitUseBefore = (int) $coupon->fresh()->limit_use;
        try {
            (new CouponService($coupon->code))->use($newOrder);
            $this->fail('CouponService::use() must also reject when PENDING order already uses the per-user quota.');
        } catch (ApiException $e) {
            $this->assertSame('该优惠券每人只能用 1 次', $e->getMessage(), 'use() rejection must come from the per-user limit gate');
        }
        $this->assertSame($ordersBefore, Order::count(), 'a rejected use() must not persist an order');
        $this->assertSame($limitUseBefore, (int) $coupon->fresh()->limit_use, 'a rejected use() must not consume the coupon global limit');
    }

    public function test_m13_m1_009_cancelled_order_does_not_count_toward_per_user_limit_regression(): void
    {
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $coupon = $this->makeCoupon(['limit_use_with_user' => 1]);
        $this->makeOrder($user, $plan, $coupon, Order::STATUS_CANCELLED);

        $service = new CouponService($coupon->code);
        $service->setUserId($user->id);
        $service->setPlanId($plan->id);
        $service->setPeriod(Plan::PERIOD_MONTHLY);
        $this->assertTrue($service->checkLimitUseWithUser());

        $order = OrderService::createFromRequest($user, $plan, Plan::PERIOD_MONTHLY, $coupon->code);
        $this->assertSame($coupon->id, (int) $order->coupon_id);
        $this->assertSame(9000, (int) $order->total_amount);
    }

    public function test_m13_m1_009_completed_processing_and_discounted_orders_count_toward_limit_regression(): void
    {
        $plan = $this->makePlan();

        foreach ([
            Order::STATUS_PROCESSING,
            Order::STATUS_COMPLETED,
            Order::STATUS_DISCOUNTED,
        ] as $status) {
            $user = $this->makeUser();
            $coupon = $this->makeCoupon(['limit_use_with_user' => 1]);
            $this->makeOrder($user, $plan, $coupon, $status);

            $service = new CouponService($coupon->code);
            $service->setUserId($user->id);
            $service->setPlanId($plan->id);
            $service->setPeriod(Plan::PERIOD_MONTHLY);

            $this->assertFalse(
                $service->checkLimitUseWithUser(),
                "Order status {$status} must count toward limit_use_with_user."
            );

            try {
                $service->check();
                $this->fail("Status {$status} should reject coupon check when limit_use_with_user=1.");
            } catch (ApiException $e) {
                $this->assertSame('该优惠券每人只能用 1 次', $e->getMessage(), "rejection for status {$status} must come from the per-user limit gate");
            }

            // Full entry-point rejection for every occupying status,
            // including PROCESSING. Note (verified by mutation probe
            // during the R2-P3-097 build): for PROCESSING the entry
            // point is over-determined — the user-level incomplete-order
            // guard in createFromRequest also rejects while a PROCESSING
            // order is open, so this assertion pins the end-to-end
            // rejection outcome, while the coupon-specific attribution
            // for PROCESSING is pinned by the check()/checkLimitUseWithUser
            // assertions above.
            if (in_array($status, [Order::STATUS_PROCESSING, Order::STATUS_COMPLETED, Order::STATUS_DISCOUNTED], true)) {
                $ordersBefore = Order::count();
                try {
                    OrderService::createFromRequest($user, $plan, Plan::PERIOD_MONTHLY, $coupon->code);
                    $this->fail("OrderService::createFromRequest must reject coupon when status {$status} used quota.");
                } catch (ApiException $e) {
                    // Merge-train combination note: in the merged tree the
                    // incomplete-order guard in createFromRequest fires
                    // before the coupon gate for PROCESSING, so the entry
                    // point rejects with the guard's message; the coupon
                    // attribution for PROCESSING is pinned by the check()
                    // assertion above (097 F-TP-12 note's stated split).
                    if ($status !== Order::STATUS_PROCESSING) {
                        $this->assertSame('该优惠券每人只能用 1 次', $e->getMessage(), "createFromRequest rejection for status {$status} must come from the per-user limit gate");
                    }
                }
                $this->assertSame($ordersBefore, Order::count(), 'a rejected createFromRequest must not persist an order');
            }
        }
    }

    public function test_m13_m1_009_null_per_user_limit_allows_unlimited_uses_regression(): void
    {
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $coupon = $this->makeCoupon(['limit_use_with_user' => null]);

        $this->makeOrder($user, $plan, $coupon, Order::STATUS_COMPLETED);
        $this->makeOrder($user, $plan, $coupon, Order::STATUS_DISCOUNTED);

        $service = new CouponService($coupon->code);
        $service->setUserId($user->id);
        $service->setPlanId($plan->id);
        $service->setPeriod(Plan::PERIOD_MONTHLY);
        // check() returns void: it signals rejection only by throwing
        // ApiException, so reaching the next line is the pass signal.
        // The discount outcome itself is pinned on the created order
        // below (coupon attached AND discounted total), so a check()
        // that silently stopped applying the coupon would fail here.
        $service->check();

        $order = OrderService::createFromRequest($user, $plan, Plan::PERIOD_MONTHLY, $coupon->code);
        $this->assertSame($coupon->id, (int) $order->coupon_id);
        $this->assertSame(9000, (int) $order->total_amount);
    }
}

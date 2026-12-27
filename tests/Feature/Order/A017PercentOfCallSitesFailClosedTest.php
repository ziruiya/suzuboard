<?php

namespace Tests\Feature\Order;

use App\Console\Commands\CheckCommission;
use App\Exceptions\ApiException;
use App\Http\Controllers\V2\Admin\OrderController as AdminOrderController;
use App\Http\Requests\Admin\OrderAssign;
use App\Models\CommissionLog;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\CouponService;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A01-7 (M16-002 / M16-003): verifies all 5 MoneyAmount::percentOf() call sites
 * fail closed (abort + structured error log + zero persisted bad write) when
 * percentOf returns null.
 */
class A017PercentOfCallSitesFailClosedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('cache.stores.redis', ['driver' => 'array']);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
    }

    private function makePlan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'group_id' => null,
            'transfer_enable' => 200,
            'name' => 'A017 Plan ' . Str::random(5),
            'speed_limit' => null,
            'show' => 1,
            'sort' => 0,
            'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 29],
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
            'email' => 'a017-' . Str::random(8) . '@example.test',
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

    public function test_call_site_1_vip_discount_above_100_fails_closed_and_rolls_back(): void
    {
        $plan = $this->makePlan(['prices' => [Plan::PERIOD_MONTHLY => 100]]);
        $coupon = Coupon::create([
            'code' => 'A017VIPCOUPON',
            'name' => 'fixed 500',
            'type' => 1,
            'value' => 500,
            'limit_use' => 1,
            'show' => 1,
            'started_at' => time() - 100,
            'ended_at' => time() + 86400,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        $user = $this->makeUser(['discount' => 150]);

        $logs = [];
        Log::listen(function (MessageLogged $event) use (&$logs) {
            if ($event->message === 'order.vip_discount.invalid_percent') {
                $logs[] = $event;
            }
        });

        try {
            OrderService::createFromRequest($user, $plan, Plan::PERIOD_MONTHLY, $coupon->code);
            $this->fail('VIP discount > 100 must abort order creation');
        } catch (ApiException $e) {
            $this->assertStringContainsString('Invalid discount', $e->getMessage());
        }

        $this->assertSame(0, Order::where('user_id', $user->id)->count());
        $this->assertSame(1, (int) $coupon->fresh()->limit_use);
        $this->assertCount(1, $logs);
        $this->assertSame('error', $logs[0]->level);
        $this->assertSame(150, $logs[0]->context['discount']);

        // Direct setVipDiscount call also leaves order amounts untouched.
        $order = new Order();
        $order->forceFill([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'DIRECT-VIP-' . Str::random(6),
            'total_amount' => 10000,
            'discount_amount' => 500,
        ]);
        try {
            (new OrderService($order))->setVipDiscount($user);
            $this->fail('Direct setVipDiscount must fail closed');
        } catch (ApiException $e) {
            $this->assertSame(500, (int) $order->discount_amount);
            $this->assertSame(10000, (int) $order->total_amount);
            // The direct path must honour the full fail-closed contract:
            // abort AND a structured error log (the createFromRequest
            // path above logged once, so the direct call brings it to 2).
            $this->assertCount(2, $logs);
            $this->assertSame('error', $logs[1]->level);
            $this->assertSame(150, $logs[1]->context['discount']);
        }
    }

    public function test_call_site_2_inviter_commission_rate_above_100_fails_closed(): void
    {
        $plan = $this->makePlan(['prices' => [Plan::PERIOD_MONTHLY => 50]]);
        $inviter = $this->makeUser(['commission_rate' => 150]);
        $buyer = $this->makeUser(['invite_user_id' => $inviter->id, 'balance' => 1000]);

        $logs = [];
        Log::listen(function (MessageLogged $event) use (&$logs) {
            if ($event->message === 'order.invite_commission.invalid_percent') {
                $logs[] = $event;
            }
        });

        // Path A: OrderService::createFromRequest
        try {
            OrderService::createFromRequest($buyer, $plan, Plan::PERIOD_MONTHLY);
            $this->fail('inviter.commission_rate > 100 must abort order creation');
        } catch (ApiException $e) {
            $this->assertStringContainsString('Invalid commission rate', $e->getMessage());
        }

        $this->assertSame(0, Order::where('user_id', $buyer->id)->count());
        $this->assertSame(1000, (int) $buyer->fresh()->balance);
        $this->assertCount(1, $logs);
        $this->assertSame('error', $logs[0]->level);
        $this->assertSame('inviter.commission_rate', $logs[0]->context['source']);
        $this->assertSame(150.0, (float) $logs[0]->context['percent']);

        // Path B: Admin\OrderController::assign (also calls setInvite inside transaction)
        // DB-08: exercised through the real admin route + middleware chain.
        $response = $this->assignViaHttp($buyer, $plan);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(0, Order::where('user_id', $buyer->id)->count());
        $this->assertSame(1000, (int) $buyer->fresh()->balance, 'Path B must leave the buyer balance untouched');
        $this->assertStringContainsString('Invalid commission rate', (string) $response->json('message'));
        $this->assertCount(2, $logs);
    }

    private function assignViaHttp(User $buyer, Plan $plan): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($this->makeUser(['is_admin' => 1]));
        return $this->postJson($this->adminPath('/order/assign'), [
            'plan_id' => $plan->id,
            'email' => $buyer->email,
            'total_amount' => 5000,
            'period' => 'month_price',
        ]);
    }

    private function adminPath(string $path): string
    {
        return '/api/v2/' . admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())
        ) . $path;
    }


    public function test_assign_route_rejects_anonymous_and_non_admin(): void
    {
        $plan = $this->makePlan();
        $buyer = $this->makeUser();
        $payload = ['plan_id' => $plan->id, 'email' => $buyer->email, 'total_amount' => 5000, 'period' => 'month_price'];
        $this->postJson($this->adminPath('/order/assign'), $payload)->assertForbidden();
        Sanctum::actingAs($this->makeUser());
        $this->postJson($this->adminPath('/order/assign'), $payload)->assertForbidden();
        $this->assertSame(0, Order::where('user_id', $buyer->id)->count());
    }

    public function test_call_site_3_system_invite_commission_above_100_fails_closed(): void
    {
        admin_setting(['invite_commission' => 150]);
        $plan = $this->makePlan(['prices' => [Plan::PERIOD_MONTHLY => 50]]);
        $inviter = $this->makeUser(['commission_rate' => null]);
        $buyer = $this->makeUser(['invite_user_id' => $inviter->id, 'balance' => 1000]);

        $logs = [];
        Log::listen(function (MessageLogged $event) use (&$logs) {
            if ($event->message === 'order.invite_commission.invalid_percent') {
                $logs[] = $event;
            }
        });

        try {
            OrderService::createFromRequest($buyer, $plan, Plan::PERIOD_MONTHLY);
            $this->fail('invite_commission setting > 100 must abort order creation');
        } catch (ApiException $e) {
            $this->assertStringContainsString('Invalid commission rate', $e->getMessage());
        }

        $this->assertSame(0, Order::where('user_id', $buyer->id)->count());
        $this->assertSame(1000, (int) $buyer->fresh()->balance);
        $this->assertCount(1, $logs);
        $this->assertSame('error', $logs[0]->level);
        $this->assertSame('admin_setting.invite_commission', $logs[0]->context['source']);
        $this->assertSame(150, (int) $logs[0]->context['percent']);

        // Admin\OrderController::assign path as well (DB-08: real route)
        $response = $this->assignViaHttp($buyer, $plan);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(0, Order::where('user_id', $buyer->id)->count());
        $this->assertSame(1000, (int) $buyer->fresh()->balance, 'Path B must leave the buyer balance untouched');
        $this->assertStringContainsString('Invalid commission rate', (string) $response->json('message'));
        $this->assertCount(2, $logs);
    }

    public function test_call_site_4_percentage_coupon_above_100_fails_closed(): void
    {
        $plan = $this->makePlan(['prices' => [Plan::PERIOD_MONTHLY => 50]]);
        $user = $this->makeUser();
        $coupon = Coupon::create([
            'code' => 'A017BADCOUPON',
            'name' => '150% off',
            'type' => 2,
            'value' => 150,
            'limit_use' => 1,
            'show' => 1,
            'started_at' => time() - 100,
            'ended_at' => time() + 86400,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        $logs = [];
        Log::listen(function (MessageLogged $event) use (&$logs) {
            if ($event->message === 'coupon.use.invalid_percent') {
                $logs[] = $event;
            }
        });

        // Path A: OrderService::createFromRequest
        try {
            OrderService::createFromRequest($user, $plan, Plan::PERIOD_MONTHLY, $coupon->code);
            $this->fail('Percentage coupon > 100 must abort order creation');
        } catch (ApiException $e) {
            $this->assertStringContainsString('Invalid coupon discount rate', $e->getMessage());
        }

        $this->assertSame(0, Order::where('user_id', $user->id)->count());
        $this->assertSame(1, (int) $coupon->fresh()->limit_use);
        $this->assertCount(1, $logs);
        $this->assertSame('error', $logs[0]->level);
        $this->assertSame(150, $logs[0]->context['percent']);

        // Path B: direct CouponService::use()
        $order = new Order();
        $order->forceFill([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'DIRECT-CPN-' . Str::random(6),
            'total_amount' => 5000,
            'discount_amount' => 0,
        ]);

        try {
            (new CouponService($coupon->code))->use($order);
            $this->fail('Direct CouponService::use must fail closed');
        } catch (ApiException $e) {
            $this->assertSame(0, (int) $order->discount_amount);
            $this->assertSame(5000, (int) $order->total_amount);
            $this->assertSame(1, (int) $coupon->fresh()->limit_use);
            $this->assertCount(2, $logs);
        }
    }

    public function test_call_site_5_commission_distribution_above_100_fails_closed_and_rolls_back(): void
    {
        admin_setting([
            'commission_distribution_enable' => 1,
            'commission_distribution_l1' => 50,
            'commission_distribution_l2' => 150,
            'commission_distribution_l3' => 10,
        ]);

        $plan = $this->makePlan();
        $inviterL2 = $this->makeUser();
        $inviterL1 = $this->makeUser(['invite_user_id' => $inviterL2->id]);
        $buyer = $this->makeUser(['invite_user_id' => $inviterL1->id]);

        $order = Order::forceCreate([
            'user_id' => $buyer->id,
            'plan_id' => $plan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'A017COMM' . Str::random(8),
            'total_amount' => 10000,
            'balance_amount' => 0,
            'status' => Order::STATUS_COMPLETED,
            'invite_user_id' => $inviterL1->id,
            'commission_status' => 1,
            'commission_balance' => 1000,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        $logs = [];
        Log::listen(function (MessageLogged $event) use (&$logs) {
            if ($event->message === 'commission.payout.invalid_share_percent') {
                $logs[] = $event;
            }
        });

        (new CheckCommission())->autoPayCommission();

        // L1 (50%) must also be rolled back when L2 (150%) fails closed.
        $orderFresh = Order::findOrFail($order->id);
        $this->assertSame(1, (int) $orderFresh->commission_status);
        $this->assertNull($orderFresh->actual_commission_balance);
        $this->assertSame(0, (int) $inviterL1->fresh()->commission_balance);
        $this->assertSame(0, (int) $inviterL2->fresh()->commission_balance);
        $this->assertSame(0, CommissionLog::where('trade_no', $order->trade_no)->count());
        $this->assertCount(1, $logs);
        $this->assertSame('error', $logs[0]->level);
        $this->assertSame(1, $logs[0]->context['level']);
        $this->assertSame(150, $logs[0]->context['share_percent']);
    }

    public function test_overflow_returns_null_and_fails_closed_at_call_site(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['discount' => 100]);

        $order = new Order();
        $order->forceFill([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'OVERFLOW-' . Str::random(6),
            'total_amount' => PHP_INT_MAX,
            'discount_amount' => 0,
        ]);

        $logs = [];
        Log::listen(function (MessageLogged $event) use (&$logs) {
            if ($event->message === 'order.vip_discount.invalid_percent') {
                $logs[] = $event;
            }
        });

        try {
            (new OrderService($order))->setVipDiscount($user);
            $this->fail('percentOf overflow must fail closed at call site');
        } catch (ApiException $e) {
            $this->assertSame(0, (int) $order->discount_amount);
            $this->assertSame(PHP_INT_MAX, (int) $order->total_amount);
            $this->assertCount(1, $logs);
            $this->assertSame('error', $logs[0]->level);
        }
    }
}

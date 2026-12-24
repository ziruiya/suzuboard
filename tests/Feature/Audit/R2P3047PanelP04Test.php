<?php

namespace Tests\Feature\Audit;

use App\Http\Controllers\V1\User\OrderController;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use ReflectionMethod;
use Tests\TestCase;

/**
 * R2-P3-047 — P-04 singles 40/41/42 (V1 User OrderController).
 */
class R2P3047PanelP04Test extends TestCase
{
    use RefreshDatabase;

    private function makePlan(): Plan
    {
        return Plan::forceCreate([
            'id' => 3,
            'group_id' => 1,
            'transfer_enable' => 200,
            'name' => 'P04-47 test plan',
            'show' => 1,
            'sort' => 0,
            'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 29],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
        ]);
    }

    private function makeUser(): User
    {
        return User::forceCreate([
            'email' => 'p0447-' . Str::uuid() . '@example.com',
            'password' => 'password',
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0,
            'transfer_enable' => 0,
            'banned' => 0,
            'expired_at' => 0,
        ]);
    }

    private function makeOrder(User $user, string $tradeNo, array $extra = []): Order
    {
        return Order::forceCreate(array_replace([
            'user_id' => $user->id,
            'plan_id' => 3,
            'type' => 1,
            'period' => 'month_price',
            'trade_no' => $tradeNo,
            'total_amount' => 100,
            'status' => 0,
        ], $extra));
    }

    // F-P-04-40: the controller's divergent dead coupon copy is gone;
    // the live OrderService path is untouched.
    public function test_40_controller_coupon_copy_removed_live_path_intact(): void
    {
        $this->assertFalse(method_exists(OrderController::class, 'applyCoupon'));
        $src = file_get_contents(base_path('app/Http/Controllers/V1/User/OrderController.php'));
        $this->assertStringNotContainsString('CouponService', $src);
        $this->assertTrue(method_exists(OrderService::class, 'applyCoupon'));
        $m = new ReflectionMethod(OrderService::class, 'applyCoupon');
        $this->assertTrue($m->isProtected());
    }

    // F-P-04-41: detail() surplus lookup must not leak another user's order.
    public function test_41_detail_surplus_orders_scoped_to_owner(): void
    {
        $this->makePlan();
        $owner = $this->makeUser();
        $other = $this->makeUser();
        $ownSurplus = $this->makeOrder($owner, 'own-surplus');
        $foreignSurplus = $this->makeOrder($other, 'foreign-surplus');
        $main = $this->makeOrder($owner, 'main-order', [
            'surplus_order_ids' => [$ownSurplus->id, $foreignSurplus->id],
        ]);

        Sanctum::actingAs($owner);
        $res = $this->getJson('/api/v1/user/order/detail?trade_no=' . $main->trade_no);
        $res->assertOk();
        $surplus = $res->json('data.surplus_orders');
        $this->assertIsArray($surplus);
        $tradeNos = array_column($surplus, 'trade_no');
        $this->assertSame(['own-surplus'], $tradeNos);
    }

    // F-P-04-42: fetch() honours and bounds pagination parameters.
    public function test_42_fetch_is_bounded_and_paginates(): void
    {
        $this->makePlan();
        $user = $this->makeUser();
        for ($i = 0; $i < 105; $i++) {
            $this->makeOrder($user, 'bulk-' . $i, ['created_at' => now()->subSeconds(200 - $i)]);
        }
        Sanctum::actingAs($user);

        $page1 = $this->getJson('/api/v1/user/order/fetch?current=1&pageSize=100')->assertOk();
        $this->assertCount(100, $page1->json('data'));

        $page2 = $this->getJson('/api/v1/user/order/fetch?current=2&pageSize=100')->assertOk();
        $this->assertCount(5, $page2->json('data'));

        // default request is bounded at the same cap the live client uses
        $default = $this->getJson('/api/v1/user/order/fetch')->assertOk();
        $this->assertCount(100, $default->json('data'));

        // snake_case alias works too
        $alias = $this->getJson('/api/v1/user/order/fetch?current=2&page_size=100')->assertOk();
        $this->assertCount(5, $alias->json('data'));

        // oversized page size is rejected, not silently honoured
        $this->getJson('/api/v1/user/order/fetch?pageSize=101')->assertStatus(422);
        $this->getJson('/api/v1/user/order/fetch?current=0')->assertStatus(422);
    }
}

<?php

namespace Tests\Feature\Order;

use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use App\Support\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class HumanServiceOrderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(Setting::class);
    }

    public function test_vip_monthly_order_applies_human_service_surcharge(): void
    {
        $order = $this->createHumanServiceOrder($this->makeVipPlan(), 'month_price');

        $this->assertSame(7900, $order->total_amount);
        $this->assertTrue($order->human_service);
    }

    public function test_vip_quarterly_order_applies_human_service_surcharge(): void
    {
        $order = $this->createHumanServiceOrder($this->makeVipPlan(), 'quarter_price');

        $this->assertSame(22800, $order->total_amount);
        $this->assertTrue($order->human_service);
    }

    public function test_vip_monthly_order_uses_standard_price_when_flag_is_omitted(): void
    {
        $order = OrderService::createFromRequest($this->makeUser(), $this->makeVipPlan(), 'month_price')->refresh();

        $this->assertSame(2900, $order->total_amount);
        $this->assertFalse($order->human_service);
    }

    public function test_other_plan_uses_standard_price_when_human_service_is_requested(): void
    {
        $plan = $this->makePlan([Plan::PERIOD_MONTHLY => 99]);
        $order = $this->createHumanServiceOrder($plan, 'month_price');

        $this->assertSame(9900, $order->total_amount);
        $this->assertFalse($order->human_service);
    }

    public function test_traffic_reset_uses_standard_price_when_human_service_is_requested(): void
    {
        $plan = $this->makeVipPlan();
        $user = $this->makeUser([
            'plan_id' => $plan->id,
            'transfer_enable' => 200,
            'expired_at' => now()->addMonth()->timestamp,
        ]);
        $order = $this->createHumanServiceOrder($plan, 'reset_price', $user);

        $this->assertSame(1200, $order->total_amount);
        $this->assertFalse($order->human_service);
    }

    public function test_human_service_flag_is_in_order_output(): void
    {
        $order = $this->createHumanServiceOrder($this->makeVipPlan(), 'month_price');
        $output = OrderResource::make($order)->resolve(Request::create('/'));

        $this->assertSame(true, $output['human_service']);
        $this->assertSame(true, $order->toArray()['human_service']);
    }

    public function test_human_service_column_migration_can_be_reversed(): void
    {
        $migration = require database_path('migrations/2026_12_03_000001_add_human_service_to_v2_order_table.php');
        // RefreshDatabase has already run the migration.
        $migration->down();
        $this->assertFalse(Schema::hasColumn('v2_order', 'human_service'));

        $migration->up();
        $this->assertTrue(Schema::hasColumn('v2_order', 'human_service'));

        $migration->down();
        $this->assertFalse(Schema::hasColumn('v2_order', 'human_service'));
        $migration->up();
    }

    private function createHumanServiceOrder(Plan $plan, string $period, ?User $user = null): Order
    {
        return OrderService::createFromRequest(
            $user ?? $this->makeUser(),
            $plan,
            $period,
            humanService: true,
        )->refresh();
    }

    private function makeVipPlan(): Plan
    {
        $plan = $this->makePlan([
            Plan::PERIOD_MONTHLY => 29,
            Plan::PERIOD_QUARTERLY => 79,
            Plan::PERIOD_RESET_TRAFFIC => 12,
        ]);
        // The human-service surcharge keys on config('human_service.plan_id');
        // point it at this synthetic fixture plan instead of relying on
        // the fixture carrying the production plan's id.
        config()->set('human_service.plan_id', $plan->id);

        return $plan;
    }

    private function makePlan(array $prices): Plan
    {
        return Plan::forceCreate([
            'transfer_enable' => 200,
            'name' => 'Human service test plan ' . Str::random(6),
            'show' => 1,
            'sort' => 0,
            'renew' => 1,
            'prices' => $prices,
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
        ]);
    }

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_replace([
            'email' => 'human-service-' . Str::uuid() . '@example.com',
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

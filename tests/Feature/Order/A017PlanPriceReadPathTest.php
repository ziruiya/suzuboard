<?php

namespace Tests\Feature\Order;

use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use App\Utils\MoneyAmount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A01-7 (M07-C-001): verifies the dead Plan legacy period-price getter is
 * removed while the active MoneyAmount::priceToCents() checkout path and
 * remaining Plan price helpers continue to work identically.
 */
class A017PlanPriceReadPathTest extends TestCase
{
    use RefreshDatabase;

    public function test_dead_plan_period_price_getter_is_removed_and_main_price_read_path_works(): void
    {
        $removedMethod = 'getPriceByPeriod';
        $this->assertFalse(method_exists(Plan::class, $removedMethod));
        $this->assertFalse((new \ReflectionClass(Plan::class))->hasMethod($removedMethod));

        $plan = Plan::create([
            'group_id' => null,
            'transfer_enable' => 200,
            'name' => 'M07-C-001 Plan',
            'speed_limit' => null,
            'show' => 1,
            'sort' => 0,
            'renew' => 1,
            'prices' => [
                Plan::PERIOD_MONTHLY => 19.99,
                Plan::PERIOD_YEARLY => 199,
            ],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
            'device_limit' => null,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        $this->assertSame(1999, MoneyAmount::priceToCents($plan->prices[Plan::PERIOD_MONTHLY]));
        $this->assertSame(19900, MoneyAmount::priceToCents($plan->prices[Plan::PERIOD_YEARLY]));
        $this->assertArrayHasKey(Plan::PERIOD_MONTHLY, $plan->getActivePeriods());
        $this->assertArrayHasKey(Plan::PERIOD_YEARLY, $plan->getPriceList());
        // Keys alone are a weak oracle: pin the price VALUES each helper
        // returns, so a helper that maps a period to the wrong price
        // (e.g. yearly returning the monthly price) fails here.
        $priceList = $plan->getPriceList();
        $this->assertSame(19.99, (float) $priceList[Plan::PERIOD_MONTHLY]['price']);
        $this->assertSame(199.0, (float) $priceList[Plan::PERIOD_YEARLY]['price']);
        $this->assertSame(
            [Plan::PERIOD_MONTHLY, Plan::PERIOD_YEARLY],
            array_keys($plan->getActivePeriods())
        );

        $user = User::forceCreate([
            'email' => 'm07c001-' . Str::random(8) . '@example.test',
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
        ]);

        $order = OrderService::createFromRequest($user, $plan, Plan::PERIOD_MONTHLY);
        $this->assertSame(1999, (int) $order->total_amount);
    }
}

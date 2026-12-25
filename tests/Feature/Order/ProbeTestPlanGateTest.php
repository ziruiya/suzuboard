<?php

namespace Tests\Feature\Order;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PlanService;
use App\Support\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\DatabaseIsolation;
use Tests\TestCase;

class ProbeTestPlanGateTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = sys_get_temp_dir() . '/panel_test_' . bin2hex(random_bytes(12)) . '.sqlite';
        fclose(fopen($this->file, 'x'));
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $this->file,
            'database.connections.sqlite.transaction_mode' => 'IMMEDIATE',
            'database.connections.sqlite.busy_timeout' => 5000,
            'cache.stores.redis' => ['driver' => 'array'],
        ]);
        DB::purge('sqlite');
        DatabaseIsolation::verify(DB::connection());
        $this->artisan('migrate')->assertSuccessful();
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');
        if (isset($this->file) && is_file($this->file)) {
            unlink($this->file);
        }
        parent::tearDown();
    }

    /** "plan 9 type": hidden, sellable, renewable, probe-marked, monthly price present. */
    private function markedPlan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'name' => 'ProbeTarget', 'transfer_enable' => 200, 'show' => 0,
            'sell' => 1, 'renew' => 1, 'capacity_limit' => null,
            'prices' => [Plan::PERIOD_MONTHLY => 1],
            'tags' => ['probe_test_only'],
        ], $overrides));
    }

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => Str::random(16) . '@example.com', 'password' => 'test',
            'uuid' => (string) Str::uuid(), 'token' => Str::random(32),
            'plan_id' => null, 'expired_at' => null,
        ], $overrides));
    }

    private function probe(): User
    {
        return $this->makeUser(['id' => 451]);
    }

    private function setProbeConfig(string $value = '[451]'): void
    {
        admin_setting(['probe_purchase_user_ids' => $value]);
    }

    private function assertSoldOut(callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('Expected sold-out ApiException');
        } catch (ApiException $e) {
            $this->assertSame(
                __('This subscription has been sold out, please choose another subscription'),
                $e->getMessage()
            );
        }
    }

    private function assertApiException(string $message, callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('Expected ApiException: ' . $message);
        } catch (ApiException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    // T1: non-probe user buying a hidden plan is still refused (unmarked and marked variants).
    public function test_t1_non_probe_user_cannot_buy_hidden_plan_marked_or_unmarked(): void
    {
        $this->setProbeConfig();
        $unmarked = $this->markedPlan(['name' => 'UnmarkedHidden', 'tags' => []]);
        $marked = $this->markedPlan(['name' => 'MarkedHidden']);
        $buyer = $this->makeUser();

        $this->assertSoldOut(fn () => OrderService::createFromRequest($buyer, $unmarked, Plan::PERIOD_MONTHLY));
        $this->assertSoldOut(fn () => OrderService::createFromRequest($buyer, $marked, Plan::PERIOD_MONTHLY));
        $this->assertSame(0, Order::count());
    }

    // T2: probe 451 buys the marked hidden plan through the full order service (E2+E3).
    public function test_t2_probe_user_buys_marked_hidden_plan_via_order_service(): void
    {
        $this->setProbeConfig('[451]');
        $plan = $this->markedPlan();
        $probe = $this->probe();

        $order = OrderService::createFromRequest($probe, $plan, Plan::PERIOD_MONTHLY);

        $this->assertTrue($order->exists);
        $this->assertSame(451, (int) $order->user_id);
        $this->assertSame($plan->id, (int) $order->plan_id);
        $this->assertSame(100, (int) $order->total_amount);
        $this->assertSame(Order::STATUS_PENDING, (int) $order->status);
        $this->assertSame(Order::TYPE_NEW_PURCHASE, (int) $order->type);
    }

    // T3: visible plan regression — new purchase and holder renewal both succeed.
    public function test_t3_visible_plan_purchase_and_renewal_regression(): void
    {
        $plan = $this->markedPlan([
            'name' => 'Visible', 'show' => 1, 'tags' => [],
            'prices' => [Plan::PERIOD_MONTHLY => 29],
        ]);

        $order = OrderService::createFromRequest($this->makeUser(), $plan, Plan::PERIOD_MONTHLY);
        $this->assertTrue($order->exists);
        $this->assertSame(Order::TYPE_NEW_PURCHASE, (int) $order->type);

        $holder = $this->makeUser(['plan_id' => $plan->id, 'transfer_enable' => 200]);
        $renewal = OrderService::createFromRequest($holder, $plan, Plan::PERIOD_MONTHLY);
        $this->assertTrue($renewal->exists);
        $this->assertSame(Order::TYPE_RENEWAL, (int) $renewal->type);
    }

    // T4: probe 451 buying an UNMARKED hidden plan is still refused.
    public function test_t4_probe_user_cannot_buy_unmarked_hidden_plan(): void
    {
        $this->setProbeConfig();
        $plan = $this->markedPlan(['tags' => []]);
        $probe = $this->probe();

        $this->assertSoldOut(fn () => OrderService::createFromRequest($probe, $plan, Plan::PERIOD_MONTHLY));
        $this->assertSame(0, Order::count());
    }

    // T5: cleared/invalid probe config fails closed, including mixed all-or-nothing forms.
    public function test_t5_invalid_or_cleared_probe_config_fails_closed(): void
    {
        $plan = $this->markedPlan();
        $probe = $this->probe();
        $attempt = fn () => (new PlanService($plan))->validatePurchase($probe, Plan::PERIOD_MONTHLY);

        // Key missing entirely.
        app(Setting::class)->remove('probe_purchase_user_ids');
        $this->assertSoldOut($attempt);

        foreach (['', '[]', 'not-json', '[0,-1,"x"]', '["x",451]', '[451,0]'] as $form) {
            $this->setProbeConfig($form);
            $this->assertSoldOut($attempt);
        }
        $this->assertSame(0, Order::count());
    }

    // T6: holder renewal semantics unchanged; holders never bypass even when listed as probes.
    public function test_t6_holder_renewal_semantics_unchanged(): void
    {
        $plan = $this->markedPlan();

        // Holder, available -> passes.
        $available = $this->makeUser(['plan_id' => $plan->id, 'transfer_enable' => 200, 'expired_at' => null]);
        (new PlanService($plan))->validatePurchase($available, Plan::PERIOD_MONTHLY);
        $this->addToAssertionCount(1);

        // Holder, not available (expired) -> "has expired".
        $expired = $this->makeUser(['plan_id' => $plan->id, 'transfer_enable' => 200, 'expired_at' => time() - 60]);
        $this->assertApiException(
            __('This subscription has expired, please change to another subscription'),
            fn () => (new PlanService($plan))->validatePurchase($expired, Plan::PERIOD_MONTHLY)
        );

        // Holder of a show=0/renew=0 plan -> sold out.
        $deadPlan = $this->markedPlan(['name' => 'DeadPlan', 'renew' => 0]);
        $deadHolder = $this->makeUser(['plan_id' => $deadPlan->id, 'transfer_enable' => 200, 'expired_at' => null]);
        $this->assertSoldOut(fn () => (new PlanService($deadPlan))->validatePurchase($deadHolder, Plan::PERIOD_MONTHLY));

        // Same outcomes when the holder's id is on the probe list (bypass is always false for holders).
        $this->setProbeConfig('[451]');
        $probeHolderExpired = $this->makeUser(['id' => 451, 'plan_id' => $plan->id, 'transfer_enable' => 200, 'expired_at' => time() - 60]);
        $this->assertApiException(
            __('This subscription has expired, please change to another subscription'),
            fn () => (new PlanService($plan))->validatePurchase($probeHolderExpired, Plan::PERIOD_MONTHLY)
        );
    }

    // T7: visibility unchanged — the marked hidden plan stays invisible, even to the probe.
    public function test_t7_marked_hidden_plan_stays_invisible(): void
    {
        $this->setProbeConfig();
        $plan = $this->markedPlan();
        $probe = $this->probe();
        $service = new PlanService($plan);

        $this->assertFalse($service->getAvailablePlans()->contains('id', $plan->id));
        $this->assertFalse($service->isPlanAvailableForUser($plan, $probe));
    }

    // T8: bypass does not skip the sell check (SB-MONEY-014).
    public function test_t8_probe_bypass_does_not_skip_sell_check(): void
    {
        $this->setProbeConfig();
        $plan = $this->markedPlan(['sell' => 0]);
        $probe = $this->probe();

        $this->assertSoldOut(fn () => OrderService::createFromRequest($probe, $plan, Plan::PERIOD_MONTHLY));
    }

    // T8b: bypass does not skip the period price check.
    public function test_t8b_probe_bypass_does_not_skip_price_check(): void
    {
        $this->setProbeConfig();
        $plan = $this->markedPlan(['prices' => [Plan::PERIOD_QUARTERLY => 3]]);
        $probe = $this->probe();

        $this->assertApiException(
            __('This payment period cannot be purchased, please choose another period'),
            fn () => (new PlanService($plan))->validatePurchase($probe, Plan::PERIOD_MONTHLY)
        );
    }

    // T8c: bypass does not skip the capacity check.
    public function test_t8c_probe_bypass_does_not_skip_capacity_check(): void
    {
        $this->setProbeConfig();
        $plan = $this->markedPlan(['capacity_limit' => 1]);
        // Occupy the only seat with an active holder.
        $this->makeUser(['plan_id' => $plan->id, 'expired_at' => null]);
        $probe = $this->probe();

        $this->assertApiException(
            __('Current product is sold out'),
            fn () => (new PlanService($plan))->validatePurchase($probe, Plan::PERIOD_MONTHLY)
        );
    }

    // T9 (P1-1): marked plan with renew=0 stays closed even for the probe.
    public function test_t9_probe_cannot_buy_marked_plan_with_renew_off(): void
    {
        $this->setProbeConfig();
        $plan = $this->markedPlan(['renew' => 0]);
        $probe = $this->probe();

        $this->assertSoldOut(fn () => OrderService::createFromRequest($probe, $plan, Plan::PERIOD_MONTHLY));
        $this->assertSame(0, Order::count());
    }
}

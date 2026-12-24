<?php

namespace Tests\Feature\Order;

use App\Models\Order;
use App\Models\Plan;
use App\Models\Server;
use App\Models\User;
use App\Services\OrderService;
use App\Services\ServerService;
use App\Support\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\Support\PaysOrderWithReconciledEvidence;
use Tests\TestCase;

/**
 * Plan period entitlement (owner ruling): monthly/quarterly opens
 * keep the plan's own group; half-year and longer periods open
 * into the wider group. Renewals and cross-period changes
 * re-evaluate from the new order's period. Existing users are
 * untouched until they order. (Production group composition and
 * server counts are deliberately not reproduced in this file;
 * the fixtures below seed their own synthetic topology.)
 */
class PlanPeriodEntitlementTest extends TestCase
{
    private array $dualGroupIds = [];   // DB-06: seeded dual-group server ids
    private array $group2OnlyIds = [];  // DB-06: seeded group-2-only server ids
    use RefreshDatabase;
    use PaysOrderWithReconciledEvidence;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(Setting::class);
    }

    public function test_monthly_purchase_keeps_group_1(): void
    {
        $user = $this->makeUser();
        $order = $this->createPaidAndOpened($user, $this->makeVipPlan(), Plan::PERIOD_MONTHLY);

        $this->assertSame(3100, (int) $order->total_amount);
        $this->assertSame(Order::STATUS_COMPLETED, (int) $order->status);
        $this->assertSame(1, (int) $user->fresh()->group_id);
    }

    public function test_quarterly_purchase_keeps_group_1(): void
    {
        $user = $this->makeUser();
        $order = $this->createPaidAndOpened($user, $this->makeVipPlan(), Plan::PERIOD_QUARTERLY);

        $this->assertSame(8300, (int) $order->total_amount);
        $this->assertSame(1, (int) $user->fresh()->group_id);
    }

    public function test_half_yearly_purchase_opens_group_2(): void
    {
        $user = $this->makeUser();
        $order = $this->createPaidAndOpened($user, $this->makeVipPlan(), Plan::PERIOD_HALF_YEARLY);

        $this->assertSame(15700, (int) $order->total_amount);
        $this->assertSame(2, (int) $user->fresh()->group_id);
    }

    public function test_yearly_and_longer_purchases_open_group_2(): void
    {
        $plan = $this->makeVipPlan();
        foreach ([Plan::PERIOD_YEARLY, Plan::PERIOD_TWO_YEARLY, Plan::PERIOD_THREE_YEARLY] as $period) {
            $user = $this->makeUser();
            $this->createPaidAndOpened($user, $plan, $period);
            $this->assertSame(2, (int) $user->fresh()->group_id, "period $period");
        }
    }

    public function test_renewal_from_quarterly_to_half_yearly_upgrades_group(): void
    {
        $plan = $this->makeVipPlan();
        $user = $this->makeUser([
            'plan_id' => $plan->id,
            'group_id' => 1,
            'expired_at' => now()->addDays(10)->timestamp,
            'transfer_enable' => 200 * 1073741824,
        ]);
        $this->assertSame(1, (int) $user->group_id);

        $order = $this->createPaidAndOpened($user, $plan, Plan::PERIOD_HALF_YEARLY);

        $this->assertSame(Order::TYPE_RENEWAL, (int) $order->type);
        $this->assertSame(2, (int) $user->fresh()->group_id);
    }

    public function test_renewal_from_half_yearly_to_quarterly_downgrades_group(): void
    {
        $plan = $this->makeVipPlan();
        $user = $this->makeUser([
            'plan_id' => $plan->id,
            'group_id' => 2,
            'expired_at' => now()->addDays(10)->timestamp,
            'transfer_enable' => 200 * 1073741824,
        ]);
        $this->assertSame(2, (int) $user->group_id);

        $order = $this->createPaidAndOpened($user, $plan, Plan::PERIOD_QUARTERLY);

        $this->assertSame(Order::TYPE_RENEWAL, (int) $order->type);
        $this->assertSame(1, (int) $user->fresh()->group_id);
    }

    public function test_all_six_periods_charge_standard_prices(): void
    {
        $plan = $this->makeVipPlan();
        $expected = [
            Plan::PERIOD_MONTHLY => 3100,
            Plan::PERIOD_QUARTERLY => 8300,
            Plan::PERIOD_HALF_YEARLY => 15700,
            Plan::PERIOD_YEARLY => 30100,
            Plan::PERIOD_TWO_YEARLY => 57100,
            Plan::PERIOD_THREE_YEARLY => 83100,
        ];

        foreach ($expected as $period => $cents) {
            $order = OrderService::createFromRequest($this->makeUser(), $plan, $period)->refresh();
            $this->assertSame($cents, (int) $order->total_amount, "period $period");
            $this->assertFalse($order->human_service);
        }
    }

    public function test_all_six_periods_charge_base_price_plus_surcharge(): void
    {
        $plan = $this->makeVipPlan();
        // Base price plus the config('human_service.surcharges') amount
        // for the period (50/149/288/560/1069/1549 yuan respectively).
        $expected = [
            Plan::PERIOD_MONTHLY => 8100,
            Plan::PERIOD_QUARTERLY => 23200,
            Plan::PERIOD_HALF_YEARLY => 44500,
            Plan::PERIOD_YEARLY => 86100,
            Plan::PERIOD_TWO_YEARLY => 164000,
            Plan::PERIOD_THREE_YEARLY => 238000,
        ];

        foreach ($expected as $period => $cents) {
            $order = OrderService::createFromRequest($this->makeUser(), $plan, $period, humanService: true)->refresh();
            $this->assertSame($cents, (int) $order->total_amount, "period $period");
            $this->assertTrue($order->human_service);
        }
    }

    public function test_subscription_server_counts_follow_the_opened_group(): void
    {
        $this->seedProductionShapedServers();
        $plan = $this->makeVipPlan();

        $quarterlyUser = $this->makeUser();
        $this->createPaidAndOpened($quarterlyUser, $plan, Plan::PERIOD_QUARTERLY);
        // DB-06: pin WHICH servers each tier sees by name identity, not
        // just counts that restate the seeding loops (22 seeded dual-group
        // + 22 seeded group-2-only). DB-06 rework: getAvailableServers
        // returns plain arrays ($server->toArray() + password), so the id
        // is read as $s['id'] -- object access was a fixture-side error.
        $quarterlyIds = collect(ServerService::getAvailableServers($quarterlyUser->fresh()))->map(fn ($s) => (int) $s['id'])->sort()->values()->all();
        $this->assertSame($this->dualGroupIds, $quarterlyIds);

        $halfYearlyUser = $this->makeUser();
        $this->createPaidAndOpened($halfYearlyUser, $plan, Plan::PERIOD_HALF_YEARLY);
        $halfYearlyIds = collect(ServerService::getAvailableServers($halfYearlyUser->fresh()))->map(fn ($s) => (int) $s['id'])->sort()->values()->all();
        $expectedAll = array_merge($this->dualGroupIds, $this->group2OnlyIds);
        sort($expectedAll);
        $this->assertSame($expectedAll, $halfYearlyIds);
    }

    // ---------------- helpers ----------------

    /**
     * DB-07 (F-TP-12-31): open through the real paid() gate instead of
     * hand-writing STATUS_PROCESSING + paid_at and calling open()
     * directly — the hand-written state bypassed paid()'s evidence
     * reconciliation entirely, so the renewal/upgrade cover semantics
     * below were only ever verified against the internal open() step,
     * never against the path production actually takes
     * (paid() -> OrderHandleJob -> open()).
     */
    private function createPaidAndOpened(User $user, Plan $plan, string $period): Order
    {
        $order = OrderService::createFromRequest($user, $plan, $period)->refresh();
        $opened = $this->payOrderWithReconciledEvidence($order);
        $this->assertSame(
            Order::STATUS_COMPLETED,
            (int) $opened->status,
            'paid() must run the order through open() to completion'
        );
        return $opened;
    }

    private function seedProductionShapedServers(): void
    {
        // Production shape: 22 B+C nodes visible to groups 1 and 2;
        // 11 A nodes + 11 VIP-only nodes visible to group 2 only.
        for ($i = 0; $i < 22; $i++) {
            $this->dualGroupIds[] = (int) $this->makeServer(['1', '2'])->id;
        }
        for ($i = 0; $i < 22; $i++) {
            $this->group2OnlyIds[] = (int) $this->makeServer(['2'])->id;
        }
        sort($this->dualGroupIds);
        sort($this->group2OnlyIds);
    }

    private function makeServer(array $groupIds): Server
    {
        return Server::withoutEvents(fn () => Server::create([
            'name' => 'entitlement-test-' . Str::uuid(),
            'type' => 'vless',
            'host' => 'node.example.test',
            'port' => '443',
            'server_port' => 443,
            'group_ids' => $groupIds,
            'show' => 1,
            'enabled' => true,
            'rate' => 1,
            'sort' => 900,
            'protocol_settings' => [],
            'created_at' => time(),
            'updated_at' => time(),
        ]));
    }

    private function makeVipPlan(): Plan
    {
        // Synthetic fixture plan: it deliberately does NOT replicate the
        // production plan's identity (id, name or price list). The two
        // config surfaces that key on a plan id — the period-group
        // overrides and the human-service surcharge — are pointed at
        // this fixture's own id, so the production-shaped behaviour is
        // exercised without archiving the production plan in the repo.
        $plan = Plan::forceCreate([
            'group_id' => 1,
            'transfer_enable' => 200,
            'name' => 'Period entitlement test plan',
            'show' => 1,
            'sort' => 0,
            'renew' => 1,
            'prices' => [
                Plan::PERIOD_MONTHLY => 31,
                Plan::PERIOD_QUARTERLY => 83,
                Plan::PERIOD_HALF_YEARLY => 157,
                Plan::PERIOD_YEARLY => 301,
                Plan::PERIOD_TWO_YEARLY => 571,
                Plan::PERIOD_THREE_YEARLY => 831,
                Plan::PERIOD_RESET_TRAFFIC => 13,
            ],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
        ]);
        config()->set('plan_period_groups.overrides.' . $plan->id, [
            Plan::PERIOD_HALF_YEARLY => 2,
            Plan::PERIOD_YEARLY => 2,
            Plan::PERIOD_TWO_YEARLY => 2,
            Plan::PERIOD_THREE_YEARLY => 2,
        ]);
        config()->set('human_service.plan_id', $plan->id);

        return $plan;
    }

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_replace([
            'email' => 'period-entitlement-' . Str::uuid() . '@example.com',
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

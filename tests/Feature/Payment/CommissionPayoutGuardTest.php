<?php

namespace Tests\Feature\Payment;

use App\Console\Commands\CheckCommission;
use App\Models\CommissionLog;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * SB-MONEY-005: commission payout must not be repeatable and must not
 * bypass the order's payment state.
 *  - The payout command re-verifies, under a row lock inside the
 *    payout transaction, that the order is still completed and queued.
 *  - The admin panel may no longer queue unpaid/cancelled orders for
 *    payout, nor re-open an already paid-out order.
 */
class CommissionPayoutGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('cache.stores.redis', ['driver' => 'array']);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
    }

    private function makeUser(string $email, array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => $email,
            'password' => bcrypt('password'),
            'uuid' => '00000000-0000-0000-0000-' . str_pad((string) random_int(1, 999999999999), 12, '0'),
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

    private function makePlan(): Plan
    {
        return Plan::create([
            'group_id' => null,
            'transfer_enable' => 200,
            'name' => 'Commission Test Plan',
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
        ]);
    }

    private function makeCommissionOrder(User $buyer, User $inviter, Plan $plan, array $overrides = []): Order
    {
        return Order::forceCreate(array_merge([
            'user_id' => $buyer->id,
            'plan_id' => $plan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'COMM' . uniqid(),
            'total_amount' => 2900,
            'balance_amount' => 0,
            'status' => Order::STATUS_COMPLETED,
            'invite_user_id' => $inviter->id,
            'commission_status' => 1,
            'commission_balance' => 1000,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    public function test_payout_skips_queued_order_that_was_never_paid(): void
    {
        $plan = $this->makePlan();
        $inviter = $this->makeUser('inviter@example.com');
        $buyer = $this->makeUser('buyer@example.com');
        // Queued for payout by hand although the order itself is still
        // unpaid — the old command paid it out anyway.
        $order = $this->makeCommissionOrder($buyer, $inviter, $plan, [
            'status' => Order::STATUS_PENDING,
        ]);

        (new CheckCommission())->autoPayCommission();

        $this->assertSame(0, (int) $inviter->fresh()->commission_balance);
        $this->assertSame(0, CommissionLog::count());
        $this->assertSame(1, (int) Order::findOrFail($order->id)->commission_status);
    }

    public function test_payout_skips_queued_order_that_was_cancelled(): void
    {
        $plan = $this->makePlan();
        $inviter = $this->makeUser('inviter@example.com');
        $buyer = $this->makeUser('buyer@example.com');
        // F-TP-13-20: cancelled is a distinct guard branch from
        // pending — a queued-but-cancelled order must not pay out.
        $order = $this->makeCommissionOrder($buyer, $inviter, $plan, [
            'status' => Order::STATUS_CANCELLED,
            'commission_status' => 1,
        ]);

        (new CheckCommission())->autoPayCommission();

        $this->assertSame(0, (int) $inviter->fresh()->commission_balance);
        $this->assertSame(0, CommissionLog::count());
        $this->assertSame(1, (int) Order::findOrFail($order->id)->commission_status);
    }

    public function test_payout_pays_a_completed_order_exactly_once(): void
    {
        $plan = $this->makePlan();
        $inviter = $this->makeUser('inviter@example.com');
        $buyer = $this->makeUser('buyer@example.com');
        $order = $this->makeCommissionOrder($buyer, $inviter, $plan);

        $command = new CheckCommission();
        $command->autoPayCommission();
        $command->autoPayCommission(); // a second run must not pay again

        $this->assertSame(1000, (int) $inviter->fresh()->commission_balance);
        $this->assertSame(1, CommissionLog::count());
        $this->assertSame(2, (int) Order::findOrFail($order->id)->commission_status);
    }

    // ---------- F-TP-13-19: lock-time re-verification under a race ----------

    public function test_payout_rechecks_state_under_lock_when_order_is_cancelled_after_scan(): void
    {
        // 🔴 The candidate list is scanned ONCE up front. This test
        // changes the second queued order's state AFTER that scan —
        // while the first order's payout is being written — i.e.
        // exactly in the window between scan and the second order's
        // lock-time re-read. A payout that trusted the scanned
        // snapshot would pay the cancelled order; the lock-time
        // re-verification must skip it.
        $plan = $this->makePlan();
        $inviter = $this->makeUser('inviter@example.com');
        $buyer = $this->makeUser('buyer@example.com');
        $first = $this->makeCommissionOrder($buyer, $inviter, $plan);
        $victim = $this->makeCommissionOrder($buyer, $inviter, $plan);

        $flipped = false;
        Order::saving(function ($saving) use ($victim, &$flipped) {
            if (!$flipped && (int) $saving->commission_status === 2) {
                $flipped = true;
                // External actor, bypassing Eloquent: the queued
                // order is cancelled after the scan snapshot was taken.
                DB::table('v2_order')->where('id', $victim->id)
                    ->update(['status' => Order::STATUS_CANCELLED]);
            }
        });

        (new CheckCommission())->autoPayCommission();

        $this->assertTrue($flipped, 'interleave must actually have fired during the payout run');
        // The first order paid exactly once…
        $this->assertSame(2, (int) Order::findOrFail($first->id)->commission_status);
        // …and the order cancelled mid-run was NOT paid, even though
        // the scan had seen it as completed + queued.
        $this->assertSame(1000, (int) $inviter->fresh()->commission_balance);
        $this->assertSame(1, CommissionLog::count());
        $freshVictim = Order::findOrFail($victim->id);
        $this->assertSame(Order::STATUS_CANCELLED, (int) $freshVictim->status);
        $this->assertSame(1, (int) $freshVictim->commission_status);
    }

    // ---------- F-TP-13-18: admin guard through the real HTTP route ----------

    private function adminOrderUpdateUrl(): string
    {
        return '/api/v2/' . admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())
        ) . '/order/update';
    }

    /** Real route + real Sanctum Bearer token + Admin middleware + FormRequest. */
    private function adminUpdateOrder(?User $actor, array $payload)
    {
        $headers = $actor
            ? ['Authorization' => 'Bearer ' . $actor->createToken('payout-guard-test')->plainTextToken]
            : [];
        return $this->withHeaders($headers)->postJson($this->adminOrderUpdateUrl(), $payload);
    }

    public function test_admin_cannot_queue_unpaid_order_for_payout(): void
    {
        $plan = $this->makePlan();
        $inviter = $this->makeUser('inviter@example.com');
        $buyer = $this->makeUser('buyer@example.com');
        $admin = $this->makeUser('admin@example.com', ['is_admin' => 1]);
        $order = $this->makeCommissionOrder($buyer, $inviter, $plan, [
            'status' => Order::STATUS_CANCELLED,
            'commission_status' => 0,
        ]);

        $response = $this->adminUpdateOrder($admin, [
            'trade_no' => $order->trade_no,
            'commission_status' => 1,
        ]);

        $response->assertStatus(400);
        $this->assertSame(0, (int) Order::findOrFail($order->id)->commission_status);
    }

    public function test_admin_cannot_reopen_a_paid_out_order(): void
    {
        $plan = $this->makePlan();
        $inviter = $this->makeUser('inviter@example.com');
        $buyer = $this->makeUser('buyer@example.com');
        $admin = $this->makeUser('admin@example.com', ['is_admin' => 1]);
        $order = $this->makeCommissionOrder($buyer, $inviter, $plan, [
            'commission_status' => 2,
        ]);

        $response = $this->adminUpdateOrder($admin, [
            'trade_no' => $order->trade_no,
            'commission_status' => 1,
        ]);

        $response->assertStatus(400);
        $this->assertSame(2, (int) Order::findOrFail($order->id)->commission_status);
    }

    public function test_admin_can_queue_a_completed_order(): void
    {
        $plan = $this->makePlan();
        $inviter = $this->makeUser('inviter@example.com');
        $buyer = $this->makeUser('buyer@example.com');
        $admin = $this->makeUser('admin@example.com', ['is_admin' => 1]);
        $order = $this->makeCommissionOrder($buyer, $inviter, $plan, [
            'commission_status' => 0,
        ]);

        $response = $this->adminUpdateOrder($admin, [
            'trade_no' => $order->trade_no,
            'commission_status' => 1,
        ]);

        $response->assertStatus(200);
        $this->assertSame(1, (int) Order::findOrFail($order->id)->commission_status);
    }

    public function test_non_admin_and_anonymous_callers_cannot_reach_the_payout_queue_action(): void
    {
        // 🔴 F-TP-13-18 (route-layer half): the guard above must not
        // be reachable without admin auth at the real HTTP entry —
        // a non-admin token and no token at all are both refused by
        // the Admin middleware, and the FormRequest rules reject a
        // commission_status outside the allowlist before the
        // controller runs.
        $plan = $this->makePlan();
        $inviter = $this->makeUser('inviter@example.com');
        $buyer = $this->makeUser('buyer@example.com');
        $admin = $this->makeUser('admin@example.com', ['is_admin' => 1]);
        $order = $this->makeCommissionOrder($buyer, $inviter, $plan, [
            'commission_status' => 0,
        ]);
        $payload = ['trade_no' => $order->trade_no, 'commission_status' => 1];

        $this->adminUpdateOrder($buyer, $payload)->assertStatus(403);
        $this->adminUpdateOrder(null, $payload)->assertStatus(403);
        $this->assertSame(0, (int) Order::findOrFail($order->id)->commission_status);
    }

    public function test_admin_route_validates_commission_status_allowlist(): void
    {
        // 🔴 F-TP-13-18 (FormRequest half): on the real route the
        // OrderUpdate rules run before the controller — 2 is not in
        // the commission_status allowlist (in:0,1,3), so the request
        // is rejected as unprocessable and nothing is written.
        $plan = $this->makePlan();
        $inviter = $this->makeUser('inviter@example.com');
        $buyer = $this->makeUser('buyer@example.com');
        $admin = $this->makeUser('admin@example.com', ['is_admin' => 1]);
        $order = $this->makeCommissionOrder($buyer, $inviter, $plan, [
            'commission_status' => 0,
        ]);

        $this->adminUpdateOrder($admin, [
            'trade_no' => $order->trade_no,
            'commission_status' => 2,
        ])->assertStatus(422);
        $this->assertSame(0, (int) Order::findOrFail($order->id)->commission_status);
    }
}

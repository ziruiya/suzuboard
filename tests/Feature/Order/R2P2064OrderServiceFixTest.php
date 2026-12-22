<?php

namespace Tests\Feature\Order;

use App\Models\BalanceLog;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * R2-P2-064 (F-P-26-01 / F-P-26-02) regression coverage.
 *
 * F-P-26-01: balanceDeductionExists() accepted ANY same-amount legacy
 * handleUserBalance ledger row inside a time window as this order's
 * deduction proof. The legacy row carries no order reference, so it is
 * now accepted only when attribution is unique in both directions
 * (one matching row, one possible claimant order); ambiguity fails
 * closed for both the cancel() refund and the free applyPayment() path.
 *
 * F-P-26-02: getSurplusValue()'s periodic branch subtracted a Carbon
 * object (Eloquent date cast of created_at) from an int timestamp,
 * throwing TypeError on PHP 8 and stranding legacy surplus orders.
 */
class R2P2064OrderServiceFixTest extends TestCase
{
    use RefreshDatabase;

    private function makePlan(): Plan
    {
        return Plan::forceCreate([
            'group_id' => 1,
            'transfer_enable' => 200,
            'name' => 'R2P2064 plan ' . Str::random(5),
            'show' => 1,
            'sort' => 0,
            'renew' => 1,
            'prices' => [
                Plan::PERIOD_MONTHLY => 29,
                Plan::PERIOD_YEARLY => 288,
            ],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
        ]);
    }

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_replace([
            'email' => 'r2p2064-' . Str::uuid() . '@example.com',
            'password' => 'password',
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0,
            'transfer_enable' => 0,
            'banned' => 0,
            'expired_at' => 0,
        ], $overrides));
    }

    private function craftPendingOrder(User $user, Plan $plan, array $amounts): Order
    {
        $order = new Order();
        $order->forceFill([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'TEST' . Str::upper(Str::random(20)),
            'type' => Order::TYPE_NEW_PURCHASE,
            'status' => Order::STATUS_PENDING,
        ] + $amounts);
        $order->save();
        return $order->refresh();
    }

    private function seedLegacyRow(User $user, int $amount, int $at, string $key): void
    {
        BalanceLog::forceCreate([
            'user_id' => $user->id,
            'delta' => -$amount,
            'balance_after' => 0,
            'source_type' => BalanceLog::SOURCE_UNREGISTERED_CALLER,
            'source_ref' => 'App\\Services\\OrderService::handleUserBalance:1540',
            'idempotency_key' => $key,
            'created_at' => $at,
        ]);
    }

    public function test_single_unambiguous_legacy_deduction_is_recognised(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['balance' => 0]);
        $order = $this->craftPendingOrder($user, $plan, [
            'total_amount' => 0,
            'balance_amount' => 2900,
        ]);
        $this->seedLegacyRow($user, 2900, (int) $order->getRawOriginal('created_at'), 'auto:r2p2064-single');

        $this->assertTrue((new OrderService($order))->balanceDeductionExists($order));
    }

    public function test_second_same_amount_legacy_row_in_window_breaks_attribution(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['balance' => 0]);
        $order = $this->craftPendingOrder($user, $plan, [
            'total_amount' => 1000,
            'balance_amount' => 100,
        ]);
        $at = (int) $order->getRawOriginal('created_at');
        // Two indistinguishable legacy deductions in the window: neither
        // can be attributed to this order, so the proof must fail closed
        // and cancel() must not mint a refund from the ambiguity.
        $this->seedLegacyRow($user, 100, $at, 'auto:r2p2064-amb-a');
        $this->seedLegacyRow($user, 100, $at + 5, 'auto:r2p2064-amb-b');

        $service = new OrderService($order);
        $this->assertFalse($service->balanceDeductionExists($order));
        $this->assertTrue($service->cancel());
        $this->assertSame(0, (int) $user->fresh()->balance);
    }

    public function test_two_same_amount_orders_cannot_claim_one_legacy_row(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser(['balance' => 0]);
        $first = $this->craftPendingOrder($user, $plan, [
            'total_amount' => 1000,
            'balance_amount' => 100,
        ]);
        $second = $this->craftPendingOrder($user, $plan, [
            'total_amount' => 1000,
            'balance_amount' => 100,
        ]);
        $this->seedLegacyRow($user, 100, (int) $first->getRawOriginal('created_at'), 'auto:r2p2064-shared');

        // One legacy row, two possible claimant orders: before the fix
        // BOTH orders passed the check, so the single deduction could be
        // refunded / fulfilled twice.
        $this->assertFalse((new OrderService($first))->balanceDeductionExists($first));
        $this->assertFalse((new OrderService($second))->balanceDeductionExists($second));
    }

    public function test_surplus_periodic_branch_computes_without_type_error(): void
    {
        $plan = $this->makePlan();
        $user = $this->makeUser([
            'plan_id' => $plan->id,
            'expired_at' => time() + 20 * 86400,
            'transfer_enable' => 200 * 1073741824,
            'u' => 0,
            'd' => 0,
        ]);
        $srcTs = time() - 10 * 86400;
        $source = Order::forceCreate([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'SRC064-' . Str::random(10),
            'total_amount' => 6000,
            'balance_amount' => 0,
            'surplus_amount' => 0,
            'surplus_credit' => 0,
            'status' => Order::STATUS_COMPLETED,
            'paid_at' => $srcTs,
            'created_at' => $srcTs,
            'updated_at' => $srcTs,
        ]);
        $target = $this->craftPendingOrder($user, $plan, [
            'total_amount' => 6000,
            'balance_amount' => 0,
        ]);

        $service = new class($target) extends OrderService {
            public function exposeSurplus(User $user, Order $order): void
            {
                $this->getSurplusValue($user, $order);
            }
        };
        // Before the fix this threw TypeError (int - Carbon).
        $service->exposeSurplus($user, $target);

        // ~20 of ~30 segment days remain -> roughly 2/3 of 6000.
        $this->assertGreaterThan(3000, (int) $target->surplus_amount);
        $this->assertLessThan(5000, (int) $target->surplus_amount);
        $this->assertSame([$source->id], array_map('intval', $target->surplus_order_ids));
    }
}

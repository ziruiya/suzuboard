<?php

namespace Tests\Feature\Order;

use App\Exceptions\ApiException;
use App\Models\Coupon;
use App\Models\GiftCardCode;
use App\Models\GiftCardTemplate;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\CouponService;
use App\Services\PlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * R2-P1-03 money-path guards:
 *  - F-P-12-36 GiftCardCode::markAsUsed must refuse exhausted /
 *    expired / disabled codes and claim uses atomically.
 *  - F-P-17-29 CouponService::use must not redeem past the global
 *    limit_use or the per-user limit.
 *  - F-P-27-01 PlanService::validatePurchase must reject periods
 *    priced 0 or negative (getAvailablePeriods only sells > 0).
 */
class R2P103MoneyPathGuardTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'r2p103-' . Str::random(10) . '@example.test',
            'password' => 'password',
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
            'name' => 'R2P103 Plan ' . Str::random(6),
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

    private function makeGiftCode(array $codeOverrides = []): GiftCardCode
    {
        $now = time();
        $template = GiftCardTemplate::create([
            'name' => 'R2P103 Template ' . Str::random(6),
            'description' => 'test template',
            'type' => GiftCardTemplate::TYPE_GENERAL,
            'status' => 1,
            'conditions' => null,
            'rewards' => ['balance' => 100],
            'limits' => null,
            'special_config' => null,
            'admin_id' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return GiftCardCode::create(array_merge([
            'template_id' => $template->id,
            'code' => 'R2P103' . strtoupper(Str::random(8)),
            'status' => GiftCardCode::STATUS_UNUSED,
            'usage_count' => 0,
            'max_usage' => 1,
            'expires_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $codeOverrides));
    }

    private function makeCoupon(array $overrides = []): Coupon
    {
        $now = time();
        return Coupon::create(array_merge([
            'code' => 'R2P103-' . strtoupper(Str::random(8)),
            'name' => 'R2P103 Coupon',
            'type' => 1,
            'value' => 100,
            'show' => 1,
            'limit_use' => 100,
            'limit_use_with_user' => null,
            'limit_plan_ids' => null,
            'limit_period' => null,
            'started_at' => $now - 600,
            'ended_at' => $now + 3600,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
    }

    private function makeOrder(User $user, Plan $plan, array $overrides = []): Order
    {
        $now = time();
        return Order::forceCreate(array_merge([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'coupon_id' => null,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'R2P103_' . Str::random(16),
            'total_amount' => 9000,
            'status' => Order::STATUS_PENDING,
            'commission_status' => 0,
            'commission_balance' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
    }

    // ---------- F-P-12-36: GiftCardCode::markAsUsed ----------

    public function test_mark_as_used_refuses_exhausted_code(): void
    {
        $user = $this->makeUser();
        $code = $this->makeGiftCode(['usage_count' => 1, 'max_usage' => 1]);

        $this->assertFalse($code->markAsUsed($user));
        $this->assertSame(1, (int) GiftCardCode::find($code->id)->usage_count);
    }

    public function test_mark_as_used_refuses_expired_code(): void
    {
        $user = $this->makeUser();
        $code = $this->makeGiftCode(['expires_at' => time() - 60]);

        $this->assertFalse($code->markAsUsed($user));
        $fresh = GiftCardCode::find($code->id);
        $this->assertSame(0, (int) $fresh->usage_count);
        $this->assertSame(GiftCardCode::STATUS_UNUSED, (int) $fresh->status);
    }

    public function test_mark_as_used_refuses_disabled_code(): void
    {
        $user = $this->makeUser();
        $code = $this->makeGiftCode(['status' => GiftCardCode::STATUS_DISABLED]);

        $this->assertFalse($code->markAsUsed($user));
        $this->assertSame(0, (int) GiftCardCode::find($code->id)->usage_count);
    }

    public function test_mark_as_used_claims_once_for_single_use_code(): void
    {
        $user = $this->makeUser();
        $code = $this->makeGiftCode(['max_usage' => 1]);

        $this->assertTrue($code->markAsUsed($user));

        $fresh = GiftCardCode::find($code->id);
        $this->assertSame(1, (int) $fresh->usage_count);
        $this->assertSame(GiftCardCode::STATUS_USED, (int) $fresh->status);
        $this->assertSame($user->id, (int) $fresh->user_id);

        // The "concurrent second request" view: a stale second
        // instance reloaded from the DB must be refused.
        $this->assertFalse($fresh->markAsUsed($user));
        $this->assertSame(1, (int) GiftCardCode::find($code->id)->usage_count);
    }

    public function test_mark_as_used_honours_multi_use_cap(): void
    {
        $user = $this->makeUser();
        $code = $this->makeGiftCode(['max_usage' => 2]);

        $this->assertTrue($code->markAsUsed($user));
        $this->assertTrue(GiftCardCode::find($code->id)->markAsUsed($user));
        $this->assertFalse(GiftCardCode::find($code->id)->markAsUsed($user));
        $this->assertSame(2, (int) GiftCardCode::find($code->id)->usage_count);
    }

    // ---------- F-P-27-01: PlanService::validatePurchase ----------

    public function test_validate_purchase_rejects_zero_price_period(): void
    {
        $user = $this->makeUser();
        $plan = $this->makePlan(['prices' => [Plan::PERIOD_MONTHLY => 0]]);

        try {
            (new PlanService($plan))->validatePurchase($user, Plan::PERIOD_MONTHLY);
            $this->fail('Zero-priced period must not pass purchase validation.');
        } catch (ApiException $e) {
            $this->assertTrue(str_contains($e->getMessage(), 'cannot be purchased') || str_contains($e->getMessage(), '无法进行购买'), 'Unexpected message: ' . $e->getMessage());
        }
    }

    public function test_validate_purchase_rejects_negative_price_period(): void
    {
        $user = $this->makeUser();
        $plan = $this->makePlan(['prices' => [Plan::PERIOD_MONTHLY => -500]]);

        try {
            (new PlanService($plan))->validatePurchase($user, Plan::PERIOD_MONTHLY);
            $this->fail('Negative-priced period must not pass purchase validation.');
        } catch (ApiException $e) {
            $this->assertTrue(str_contains($e->getMessage(), 'cannot be purchased') || str_contains($e->getMessage(), '无法进行购买'), 'Unexpected message: ' . $e->getMessage());
        }
    }

    public function test_validate_purchase_accepts_positive_price_period(): void
    {
        $user = $this->makeUser();
        $plan = $this->makePlan(['prices' => [Plan::PERIOD_MONTHLY => 100]]);

        (new PlanService($plan))->validatePurchase($user, Plan::PERIOD_MONTHLY);
        $this->addToAssertionCount(1);
    }

    // ---------- F-P-17-29: CouponService::use ----------

    public function test_coupon_use_stops_at_global_limit(): void
    {
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $coupon = $this->makeCoupon(['limit_use' => 1]);

        $first = new CouponService($coupon->code);
        $this->assertTrue($first->use($this->makeOrder($user, $plan)));
        $this->assertSame(0, (int) Coupon::find($coupon->id)->limit_use);

        $second = new CouponService($coupon->code);
        try {
            $result = $second->use($this->makeOrder($user, $plan));
            $this->assertFalse($result, 'Second use past limit_use=1 must not succeed.');
        } catch (ApiException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        $this->assertSame(0, (int) Coupon::find($coupon->id)->limit_use);
    }

    public function test_coupon_use_enforces_per_user_limit(): void
    {
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $coupon = $this->makeCoupon(['limit_use' => 10, 'limit_use_with_user' => 1]);

        $order = $this->makeOrder($user, $plan);
        $first = new CouponService($coupon->code);
        $this->assertTrue($first->use($order));

        // Mirror the caller flow: the used order now carries the coupon.
        $order->coupon_id = $coupon->id;
        $order->save();

        $second = new CouponService($coupon->code);
        try {
            $result = $second->use($this->makeOrder($user, $plan));
            $this->assertFalse($result, 'Second use by same user past limit_use_with_user=1 must not succeed.');
        } catch (ApiException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        // The rejected attempt must not have consumed global quota.
        $this->assertSame(9, (int) Coupon::find($coupon->id)->limit_use);
    }
}

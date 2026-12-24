<?php

namespace Tests\Feature\Order;

use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A01-7 (M05-F-002): verifies OrderAssign total_amount integer (cents),
 * non-negative lower bound (0), and 32-bit signed INT upper bound (2147483647)
 * across HTTP 422 rejections, boundary acceptances, and unchanged sibling rules.
 */
class A017OrderAssignValidationTest extends TestCase
{
    use RefreshDatabase;

    private string $assignPath;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        // DB-06: pin the admin path with a literal secure_path set by the
        // test and re-register routes, instead of replicating the
        // production fallback derivation (crc32b of app.key) in the test.
        config(['cache.stores.redis' => ['driver' => 'array']]);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        admin_setting(['secure_path' => 'a017-admin']);
        \Illuminate\Support\Facades\Route::setRoutes(new \Illuminate\Routing\RouteCollection());
        (new \App\Providers\RouteServiceProvider($this->app))->map();
        \Illuminate\Support\Facades\Route::getRoutes()->refreshNameLookups();
        $this->assignPath = '/api/v2/a017-admin/order/assign';

        $admin = $this->makeUser(['is_admin' => 1]);
        Sanctum::actingAs($admin);

        $this->plan = Plan::create([
            'group_id' => null,
            'transfer_enable' => 200,
            'name' => 'A017 OrderAssign Plan',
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

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'assign-' . Str::random(8) . '@example.test',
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

    public function test_total_amount_accepts_legal_integers_and_exact_bounds(): void
    {
        $legalValues = [
            0,            // lower bound (0 cents / free assign)
            '0',          // form-encoded zero
            1,            // smallest positive cent
            2900,         // normal integer cents
            '2900',       // form-encoded integer cents
            2147483647,   // exact upper bound (v2_order.total_amount signed 32-bit INT max)
            '2147483647', // form-encoded upper bound
        ];

        foreach ($legalValues as $amount) {
            $buyer = $this->makeUser();
            $response = $this->postJson($this->assignPath, [
                'plan_id' => $this->plan->id,
                'email' => $buyer->email,
                'total_amount' => $amount,
                'period' => 'month_price',
            ]);

            $response->assertOk();
            $tradeNo = $response->json('data');
            $this->assertNotEmpty($tradeNo);

            $order = Order::where('trade_no', $tradeNo)->first();
            $this->assertNotNull($order);
            $this->assertSame((int) $amount, (int) $order->total_amount);
            $this->assertSame($buyer->id, (int) $order->user_id);
        }
    }

    public function test_total_amount_rejects_decimals_non_numeric_negatives_and_above_upper_bound_with_422(): void
    {
        $buyer = $this->makeUser();

        $invalidValues = [
            'decimal_float' => 12.5,
            'decimal_string' => '12.50',
            'zero_decimal_string' => '10.0',
            'non_numeric_alpha' => 'abc',
            'non_numeric_mixed' => '100abc',
            'empty_string' => '',
            'null_value' => null,
            'boolean_true' => true,
            'boolean_false' => false,
            'negative_one' => -1,
            'negative_large' => -5000,
            'negative_string' => '-100',
            'upper_bound_plus_one' => 2147483648,
            'upper_bound_plus_one_string' => '2147483648',
            'php_int_max' => PHP_INT_MAX,
        ];

        foreach ($invalidValues as $label => $amount) {
            $response = $this->postJson($this->assignPath, [
                'plan_id' => $this->plan->id,
                'email' => $buyer->email,
                'total_amount' => $amount,
                'period' => 'month_price',
            ]);

            $response->assertStatus(422)
                ->assertJsonValidationErrors(['total_amount']);
            $this->assertSame(
                0,
                Order::where('user_id', $buyer->id)->count(),
                "Invalid total_amount ({$label}) must not create an order"
            );
        }
    }

    public function test_assign_rejects_non_admin_and_unauthenticated_callers(): void
    {
        $buyer = $this->makeUser();
        $payload = [
            'plan_id' => $this->plan->id,
            'email' => $buyer->email,
            'total_amount' => 2900,
            'period' => 'month_price',
        ];

        // Authenticated but not an administrator: the admin gate must
        // refuse before any order is created for the target user.
        Sanctum::actingAs($this->makeUser(['is_admin' => 0]));
        $this->postJson($this->assignPath, $payload)->assertStatus(403);
        $this->assertSame(0, Order::where('user_id', $buyer->id)->count());

        // No credentials at all: also refused by the admin gate
        // (this admin surface answers 403 for missing credentials too,
        // verified against the live route in this test run).
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->postJson($this->assignPath, $payload)->assertStatus(403);
        $this->assertSame(0, Order::where('user_id', $buyer->id)->count());
    }

    public function test_other_order_assign_fields_keep_existing_validation_behavior(): void
    {
        $buyer = $this->makeUser();

        // Missing plan_id -> 422
        $this->postJson($this->assignPath, [
            'email' => $buyer->email,
            'total_amount' => 2900,
            'period' => 'month_price',
        ])->assertStatus(422)->assertJsonValidationErrors(['plan_id']);

        // Invalid email -> 422
        $this->postJson($this->assignPath, [
            'plan_id' => $this->plan->id,
            'email' => 'not-an-email',
            'total_amount' => 2900,
            'period' => 'month_price',
        ])->assertStatus(422)->assertJsonValidationErrors(['email']);

        // Invalid period -> 422
        $this->postJson($this->assignPath, [
            'plan_id' => $this->plan->id,
            'email' => $buyer->email,
            'total_amount' => 2900,
            'period' => 'invalid_period',
        ])->assertStatus(422)->assertJsonValidationErrors(['period']);

        // Overlong enterprise_purpose / machine_region -> 422
        $this->postJson($this->assignPath, [
            'plan_id' => $this->plan->id,
            'email' => $buyer->email,
            'total_amount' => 2900,
            'period' => 'month_price',
            'enterprise_purpose' => str_repeat('a', 65),
        ])->assertStatus(422)->assertJsonValidationErrors(['enterprise_purpose']);

        $this->postJson($this->assignPath, [
            'plan_id' => $this->plan->id,
            'email' => $buyer->email,
            'total_amount' => 2900,
            'period' => 'month_price',
            'machine_region' => str_repeat('b', 65),
        ])->assertStatus(422)->assertJsonValidationErrors(['machine_region']);

        // Email normalization (uppercase/whitespace) + valid nullable fields succeed
        $mixedCaseEmail = '  ' . strtoupper($buyer->email) . '  ';
        $this->postJson($this->assignPath, [
            'plan_id' => $this->plan->id,
            'email' => $mixedCaseEmail,
            'total_amount' => 2900,
            'period' => 'month_price',
            'enterprise_purpose' => null,
            'machine_region' => null,
        ])->assertOk();

        $this->assertSame(1, Order::where('user_id', $buyer->id)->count());
    }
}

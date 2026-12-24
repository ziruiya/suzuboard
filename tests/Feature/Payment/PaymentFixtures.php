<?php

namespace Tests\Feature\Payment;

use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Plugin;
use App\Models\User;

trait PaymentFixtures
{
    private ?string $epayGatewayKey = null;

    /**
     * DA-14: the EPay gateway key is generated per test instance instead
     * of being a fixed credential-shaped literal shared by every fixture
     * and signing helper in the suite.
     */
    protected function epayGatewayKey(): string
    {
        return $this->epayGatewayKey ??= 'test-epay-key-' . bin2hex(random_bytes(6));
    }

    protected function setUp(): void
    {
        parent::setUp();
        // Same Setting/Redis workaround as the other suites: the test
        // environment has no Redis, back the hardcoded store by array.
        config()->set('cache.stores.redis', ['driver' => 'array']);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
    }

    // ---------------- fixtures ----------------

    protected function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'pay-test@example.com',
            'password' => 'password',
            'uuid' => '00000000-0000-0000-0000-000000000301',
            'token' => '0123456789abcdef0123456789abcdef',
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

    protected function makePlan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'group_id' => null,
            'transfer_enable' => 200,
            'name' => 'Pay Test Plan',
            'speed_limit' => null,
            'show' => 1,
            'sort' => 0,
            'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 29, Plan::PERIOD_QUARTERLY => 79],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
            'device_limit' => null,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    protected function makeOrder(User $user, Plan $plan, array $overrides = []): Order
    {
        return Order::forceCreate(array_merge([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'PAYTEST' . uniqid(),
            'total_amount' => 2900,
            'balance_amount' => 0,
            'status' => Order::STATUS_PENDING,
            'commission_status' => 0,
            'commission_balance' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    protected function makeEpayGateway(): Payment
    {
        Plugin::forceCreate([
            'name' => 'EPay',
            'code' => 'epay',
            'version' => '1.0.0',
            'is_enabled' => true,
            'type' => Plugin::TYPE_PAYMENT,
        ]);
        // The test application boots (and marks the PluginManager
        // initialized) before fixtures exist; production starts each
        // request fresh. Reset the flag so the request middleware
        // initializes plugins with the fixture row present.
        $manager = app(\App\Services\Plugin\PluginManager::class);
        $initialized = new \ReflectionProperty($manager, 'pluginsInitialized');
        $initialized->setAccessible(true);
        $initialized->setValue($manager, false);

        return Payment::forceCreate([
            'uuid' => 'paytestuuid00000000000000000001',
            'payment' => 'EPay',
            'name' => '易支付测试',
            'enable' => 1,
            'config' => json_encode([
                'url' => 'https://pay.example.com',
                'pid' => '1001',
                'key' => $this->epayGatewayKey(),
                'type' => 'alipay',
            ]),
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }
}

<?php

namespace Tests\Feature\Payment;

use App\Models\Order;
use App\Services\PaymentService;
use App\Services\Plugin\PluginManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * RETURN-20261221: after a gateway payment the buyer's browser must
 * come back to a server-side return landing on the same origin the
 * user paid from -- not to the SPA hash route. The gateway appends
 * its signed result parameters to return_url; on the old '#/...'
 * URL they fell inside the fragment (never seen by any server, the
 * landing left no log trace). The landing grants nothing: it only
 * redirects into the SPA order page.
 */
class PaymentReturnUrlTest extends TestCase
{
    use RefreshDatabase, PaymentFixtures;

    public function test_pay_return_url_is_a_server_endpoint_on_the_checkout_origin(): void
    {
        $gateway = $this->makeEpayGateway();
        app(PluginManager::class)->initializeEnabledPlugins();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan);

        // Simulate the SPA calling checkout from a distribution name:
        // source_base_url() takes the origin from the Referer header.
        $request = Request::create(
            'https://dist.example.com/api/v1/user/order/checkout',
            'POST',
            [],
            [],
            [],
            ['HTTP_REFERER' => 'https://dist.example.com/', 'HTTP_HOST' => 'dist.example.com', 'HTTPS' => 'on']
        );
        $this->app->instance('request', $request);

        $service = new PaymentService('EPay', $gateway->id);
        $result = $service->pay([
            'trade_no' => $order->trade_no,
            'total_amount' => $order->total_amount,
            'user_id' => $user->id,
            'stripe_token' => null,
        ]);

        parse_str((string) parse_url($result['data'], PHP_URL_QUERY), $params);
        $this->assertArrayHasKey('return_url', $params);
        $this->assertSame(
            "https://dist.example.com/api/v1/guest/payment/return/EPay/{$gateway->uuid}/{$order->trade_no}",
            $params['return_url']
        );
        $this->assertStringNotContainsString('#', $params['return_url']);
        // The notify leg is untouched by this change.
        $this->assertStringEndsWith(
            "/api/v1/guest/payment/notify/EPay/{$gateway->uuid}",
            $params['notify_url']
        );
    }

    public function test_return_landing_redirects_to_spa_order_page_on_same_host(): void
    {
        $response = $this->call(
            'GET',
            'https://dist.example.com/api/v1/guest/payment/return/EPay/someuuid/ORDER123ABC'
            . '?pid=1002&trade_no=GW999&out_trade_no=ORDER123ABC&trade_status=TRADE_SUCCESS&sign=deadbeef&sign_type=MD5'
        );

        $response->assertRedirect('https://dist.example.com/#/order/ORDER123ABC');
    }

    public function test_return_landing_with_garbage_trade_no_redirects_to_dashboard(): void
    {
        $response = $this->call(
            'GET',
            'https://dist.example.com/api/v1/guest/payment/return/EPay/someuuid/bad%20trade'
        );

        $response->assertRedirect('https://dist.example.com/#/dashboard');
    }

    public function test_return_landing_grants_nothing(): void
    {
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan);

        // A fully "successful-looking" set of gateway return parameters
        // must not move the order or the balance one cent: entitlement
        // is decided by the notify path with independent verification.
        $this->call(
            'GET',
            "https://dist.example.com/api/v1/guest/payment/return/EPay/someuuid/{$order->trade_no}"
            . '?pid=1001&trade_no=FORGED&trade_status=TRADE_SUCCESS&money=29.00&sign=forged&sign_type=MD5'
        );

        $fresh = Order::findOrFail($order->id);
        $this->assertSame(Order::STATUS_PENDING, $fresh->status);
        $this->assertSame(0, (int) $fresh->user->balance);
    }
}

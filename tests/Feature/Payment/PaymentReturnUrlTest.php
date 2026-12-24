<?php

namespace Tests\Feature\Payment;

use App\Models\Order;
use App\Models\OrderPaymentAttempt;
use App\Models\Payment;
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
 * landing left no log trace). The landing grants nothing.
 *
 * RETURN-PAGE-20261221 (user direction): the landing renders a
 * standalone result page instead of bouncing into the SPA. Its
 * state comes only from the order row read server-side: paid ->
 * "付款成功"; not yet confirmed -> "正在确认付款结果" (with an
 * auto-refresh while the order is pending). A "返回主页" button
 * links to the home page of the name the buyer paid from.
 *
 * RETURN-HOSTFIX-20261221: that home base is the checkout origin
 * recorded on the payment attempt, not the arrival host -- requests
 * fronted by the Bunny zones arrive with a pinned Host naming a
 * fronting distribution name. The recorded origin is used only
 * when the path
 * uuid resolves to the attempt's own payment instance and the value
 * passes a strict origin shape check; anything else falls back to
 * the arrival host.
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

    public function test_return_landing_renders_a_result_page_with_a_home_button_on_the_same_host(): void
    {
        // No such order exists, and the gateway parameters claim
        // success: the page must stay in the confirming state and
        // must never print 付款成功 off the back of query params.
        $response = $this->call(
            'GET',
            'https://dist.example.com/api/v1/guest/payment/return/EPay/someuuid/ORDER123ABC'
            . '?pid=1002&trade_no=GW999&out_trade_no=ORDER123ABC&trade_status=TRADE_SUCCESS&sign=deadbeef&sign_type=MD5'
        );

        $response->assertOk();
        $response->assertSee('正在确认付款结果');
        $response->assertDontSee('付款成功');
        $response->assertSee('返回主页');
        $response->assertSee('href="https://dist.example.com/"', false);
    }

    public function test_return_landing_with_garbage_trade_no_renders_the_confirming_page(): void
    {
        $response = $this->call(
            'GET',
            'https://dist.example.com/api/v1/guest/payment/return/EPay/someuuid/bad%20trade'
        );

        $response->assertOk();
        $response->assertSee('正在确认付款结果');
        $response->assertDontSee('付款成功');
        $response->assertSee('href="https://dist.example.com/"', false);
    }

    public function test_return_landing_grants_nothing(): void
    {
        // F-TP-14-24: the endpoint's own availability is pinned with an
        // explicit status assertion in the grants-nothing tests below,
        // separate from the page-copy and entitlement assertions.
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan);

        // A fully "successful-looking" set of gateway return parameters
        // must not move the order or the balance one cent: entitlement
        // is decided by the notify path with independent verification.
        $response = $this->call(
            'GET',
            "https://dist.example.com/api/v1/guest/payment/return/EPay/someuuid/{$order->trade_no}"
            . '?pid=1001&trade_no=FORGED&trade_status=TRADE_SUCCESS&money=29.00&sign=forged&sign_type=MD5'
        );

        $response->assertOk();
        $response->assertSee('正在确认付款结果');
        $response->assertDontSee('付款成功');
        $fresh = Order::findOrFail($order->id);
        $this->assertSame(Order::STATUS_PENDING, $fresh->status);
        $this->assertSame(0, (int) $fresh->user->balance);
    }

    public function test_return_landing_for_a_paid_order_shows_success_and_the_home_button(): void
    {
        $gateway = $this->makeEpayGateway();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan, [
            'status' => Order::STATUS_COMPLETED,
            'paid_at' => time(),
        ]);
        $this->makeAttempt($order, $gateway, 'https://dist.example.com');

        // Arrival host is the pinned Bunny name; the recorded
        // checkout origin must drive the home button.
        $response = $this->call(
            'GET',
            "https://s1.example.com/api/v1/guest/payment/return/EPay/{$gateway->uuid}/{$order->trade_no}"
        );

        $response->assertOk();
        $response->assertSee('付款成功');
        $response->assertSee('返回主页');
        $response->assertSee('href="https://dist.example.com/"', false);
        // A settled order's page does not auto-refresh.
        $response->assertDontSee('http-equiv="refresh"', false);
    }

    public function test_return_landing_for_a_pending_order_auto_refreshes_and_never_claims_success(): void
    {
        $gateway = $this->makeEpayGateway();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan);
        $this->makeAttempt($order, $gateway, 'https://dist.example.com');

        // Forged success parameters against a genuinely unpaid
        // order: confirming state, auto-refresh armed, no success.
        $response = $this->call(
            'GET',
            "https://s1.example.com/api/v1/guest/payment/return/EPay/{$gateway->uuid}/{$order->trade_no}"
            . '?pid=1001&trade_no=FORGED&trade_status=TRADE_SUCCESS&money=29.00&sign=forged&sign_type=MD5'
        );

        $response->assertOk();
        $response->assertSee('正在确认付款结果');
        $response->assertDontSee('付款成功');
        $response->assertSee('http-equiv="refresh"', false);
        $response->assertSee('href="https://dist.example.com/"', false);
        $fresh = Order::findOrFail($order->id);
        $this->assertSame(Order::STATUS_PENDING, $fresh->status);
        $this->assertSame(0, (int) $fresh->user->balance);
    }

    // ---------------- RETURN-HOSTFIX-20261221 ----------------

    private function makeAttempt(Order $order, Payment $payment, ?string $origin): OrderPaymentAttempt
    {
        return OrderPaymentAttempt::create([
            'order_id' => $order->id,
            'payment_id' => $payment->id,
            'handling_amount' => 0,
            'payable_cents' => (int) $order->total_amount,
            'return_origin' => $origin,
        ]);
    }

    public function test_pay_records_the_checkout_origin_on_the_attempt(): void
    {
        $gateway = $this->makeEpayGateway();
        app(PluginManager::class)->initializeEnabledPlugins();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan);
        // checkout() persists the attempt just before calling pay().
        $attempt = $this->makeAttempt($order, $gateway, null);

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

        $this->assertSame('https://dist.example.com', $attempt->fresh()->return_origin);
        parse_str((string) parse_url($result['data'], PHP_URL_QUERY), $params);
        $this->assertSame(
            "https://dist.example.com/api/v1/guest/payment/return/EPay/{$gateway->uuid}/{$order->trade_no}",
            $params['return_url']
        );
    }

    public function test_return_landing_uses_the_recorded_origin_when_the_arrival_host_differs(): void
    {
        $gateway = $this->makeEpayGateway();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan);
        $this->makeAttempt($order, $gateway, 'https://dist.example.com');

        // The browser comes back through a Bunny zone: arrival host
        // is the pinned s1 name, not the name the user paid from.
        $response = $this->call(
            'GET',
            "https://s1.example.com/api/v1/guest/payment/return/EPay/{$gateway->uuid}/{$order->trade_no}"
        );

        $response->assertOk();
        $response->assertSee('href="https://dist.example.com/"', false);
    }

    public function test_return_landing_on_a_direct_name_stays_on_that_name(): void
    {
        $gateway = $this->makeEpayGateway();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan);
        $this->makeAttempt($order, $gateway, 'https://direct.example.com');

        $response = $this->call(
            'GET',
            "https://direct.example.com/api/v1/guest/payment/return/EPay/{$gateway->uuid}/{$order->trade_no}"
        );

        $response->assertOk();
        $response->assertSee('href="https://direct.example.com/"', false);
    }

    public function test_return_landing_with_a_forged_uuid_falls_back_to_the_arrival_host(): void
    {
        $gateway = $this->makeEpayGateway();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan);
        $this->makeAttempt($order, $gateway, 'https://dist.example.com');

        $response = $this->call(
            'GET',
            "https://s1.example.com/api/v1/guest/payment/return/EPay/forgeduuid00000000000000000000/{$order->trade_no}"
        );

        $response->assertOk();
        $response->assertSee('href="https://s1.example.com/"', false);
        $response->assertDontSee('href="https://dist.example.com/"', false);
    }

    public function test_return_landing_with_another_payments_uuid_falls_back_to_the_arrival_host(): void
    {
        $gateway = $this->makeEpayGateway();
        $other = Payment::forceCreate([
            'uuid' => 'paytestuuid00000000000000000002',
            'payment' => 'EPay',
            'name' => '易支付测试B',
            'enable' => 1,
            'config' => json_encode([
                'url' => 'https://pay.example.com',
                'pid' => '1002',
                // F-TP-14-23: generated per run; no fixed credential-shaped
                // string for this gateway is kept in the repository.
                'key' => 'test-gateway-b-key-' . bin2hex(random_bytes(6)),
                'type' => 'wxpay',
            ]),
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan);
        // The attempt was issued by $gateway; $other's uuid must not
        // unlock its recorded origin.
        $this->makeAttempt($order, $gateway, 'https://dist.example.com');

        $response = $this->call(
            'GET',
            "https://s1.example.com/api/v1/guest/payment/return/EPay/{$other->uuid}/{$order->trade_no}"
        );

        $response->assertOk();
        $response->assertSee('href="https://s1.example.com/"', false);
        $response->assertDontSee('href="https://dist.example.com/"', false);
    }

    public function test_return_landing_ignores_a_malformed_recorded_origin(): void
    {
        $gateway = $this->makeEpayGateway();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan);
        $this->makeAttempt($order, $gateway, 'https://dist.example.com/some/path?x=1');

        $response = $this->call(
            'GET',
            "https://s1.example.com/api/v1/guest/payment/return/EPay/{$gateway->uuid}/{$order->trade_no}"
        );

        $response->assertOk();
        $response->assertSee('href="https://s1.example.com/"', false);
        $response->assertDontSee('href="https://dist.example.com/"', false);
    }

    public function test_return_landing_with_recorded_origin_still_grants_nothing(): void
    {
        $gateway = $this->makeEpayGateway();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan);
        $this->makeAttempt($order, $gateway, 'https://dist.example.com');

        $response = $this->call(
            'GET',
            "https://s1.example.com/api/v1/guest/payment/return/EPay/{$gateway->uuid}/{$order->trade_no}"
            . '?pid=1001&trade_no=FORGED&trade_status=TRADE_SUCCESS&money=29.00&sign=forged&sign_type=MD5'
        );

        $response->assertOk();
        $response->assertSee('正在确认付款结果');
        $response->assertDontSee('付款成功');
        $fresh = Order::findOrFail($order->id);
        $this->assertSame(Order::STATUS_PENDING, $fresh->status);
        $this->assertSame(0, (int) $fresh->user->balance);
    }

    public function test_return_landing_ignores_malformed_recorded_origin_shapes(): void
    {
        // F-TP-14-22: the strict origin shape check must reject every
        // malformed family, not only a value carrying a path/query:
        // protocol-relative, userinfo, a non-http(s) scheme, an
        // out-of-range port and a backslash path all fall back to the
        // arrival host.
        $gateway = $this->makeEpayGateway();
        $shapes = [
            'protocol-relative' => '//evil.example',
            'userinfo' => 'https://user@evil.example',
            'non-http scheme' => 'ftp://evil.example',
            'out-of-range port' => 'https://dist.example.com:99999',
            'backslash path' => 'https://dist.example.com\\evil',
        ];
        foreach ($shapes as $label => $origin) {
            $order = $this->makeOrder($this->makeUser(), $this->makePlan());
            $this->makeAttempt($order, $gateway, $origin);
            $response = $this->call(
                'GET',
                "https://s1.example.com/api/v1/guest/payment/return/EPay/{$gateway->uuid}/{$order->trade_no}"
            );
            $response->assertOk();
            $response->assertSee('href="https://s1.example.com/"', false);
            $response->assertDontSee('evil.example', false);
            $response->assertDontSee('href="https://dist.example.com/"', false);
            $this->assertSame(Order::STATUS_PENDING, Order::findOrFail($order->id)->status, "shape: {$label}");
        }
    }

    public function test_return_landing_uses_a_recorded_origin_with_a_valid_port(): void
    {
        // F-TP-14-22 (contract side): a port inside the valid range is
        // part of the current origin contract and must be honoured,
        // not rejected -- only out-of-range ports fall back.
        $gateway = $this->makeEpayGateway();
        $order = $this->makeOrder($this->makeUser(), $this->makePlan());
        $this->makeAttempt($order, $gateway, 'https://dist.example.com:8443');

        $response = $this->call(
            'GET',
            "https://s1.example.com/api/v1/guest/payment/return/EPay/{$gateway->uuid}/{$order->trade_no}"
        );

        $response->assertOk();
        $response->assertSee('href="https://dist.example.com:8443/"', false);
    }
}

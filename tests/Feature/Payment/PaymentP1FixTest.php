<?php

/**
 * Namespace-scoped curl doubles for the Coinbase plugin: its pay()
 * path calls the unqualified curl_* functions inside its own
 * namespace, so defining them here captures the outgoing request
 * (body + headers) and returns a canned API response without any
 * network access.
 */
namespace Plugin\Coinbase {
    // The test CLI has no ext-curl, so the CURLOPT_* constants the
    // plugin references (unqualified, inside its namespace) do not
    // exist. Define them here with their real ext-curl values; the
    // doubled curl_* functions below only use them as array keys.
    const CURLOPT_URL = 10002;
    const CURLOPT_HEADER = 42;
    const CURLOPT_RETURNTRANSFER = 19913;
    const CURLOPT_TIMEOUT = 13;
    const CURLOPT_POSTFIELDS = 10015;
    const CURLOPT_HTTPHEADER = 10023;

    function curl_init($url = null)
    {
        $GLOBALS['__p1_coinbase_curl'] = ['url' => $url, 'options' => []];
        return 'p1-curl-handle';
    }

    function curl_setopt($handle, $option, $value)
    {
        $GLOBALS['__p1_coinbase_curl']['options'][$option] = $value;
        return true;
    }

    function curl_exec($handle)
    {
        return $GLOBALS['__p1_coinbase_response'] ?? false;
    }

    function curl_close($handle)
    {
        return true;
    }
}

namespace Tests\Feature\Payment {

    use App\Exceptions\ApiException;
    use App\Models\Order;
    use App\Models\OrderPaymentAttempt;
    use App\Models\Payment;
    use App\Models\Plan;
    use App\Models\Plugin;
    use App\Models\User;
    use App\Services\OrderService;
    use Illuminate\Foundation\Testing\RefreshDatabase;
    use Tests\TestCase;

    use const Plugin\Coinbase\CURLOPT_HTTPHEADER;
    use const Plugin\Coinbase\CURLOPT_URL;
    use const Plugin\Coinbase\CURLOPT_POSTFIELDS;

    require_once __DIR__ . '/../../../plugins-core/Coinbase/Plugin.php';
    require_once __DIR__ . '/../../../plugins-core/AlipayF2f/Plugin.php';
    require_once __DIR__ . '/../../../plugins-core/AlipayF2f/library/AlipayF2F.php';

    /**
     * P1 fix batch C (payments), 2026-12-10:
     *  - D-P1-15: amount reconciliation moves into the service layer
     *    and the guest notify controller treats paid_amount_cents /
     *    paid_currency as required evidence (fail-closed). Covered
     *    end-to-end through the production EPay (cilipay) channel in
     *    its normal / underpaid / missing-field states.
     *  - D-P1-13: Coinbase pay() speaks JSON and validates the
     *    returned data.pricing.local.
     *  - D-P1-14: AlipayF2f notify() rejects a verified callback whose
     *    app_id (or configured seller_id) is not this site's.
     */
    class PaymentP1FixTest extends TestCase
    {
        use RefreshDatabase, QueriesTestPayments, PaymentFixtures;

        protected function tearDown(): void
        {
            unset($GLOBALS['__p1_coinbase_curl'], $GLOBALS['__p1_coinbase_response']);
            parent::tearDown();
        }

        protected function setUp(): void
        {
            parent::setUp();
            config()->set('cache.stores.redis', ['driver' => 'array']);
            \Illuminate\Support\Facades\Cache::forgetDriver('redis');
            app()->forgetInstance(\App\Support\Setting::class);
        }

        // F-TP-14-11: fixtures come from the shared PaymentFixtures
        // trait (single source); this file previously carried a full
        // mirrored copy that drifted independently.

        private function epaySigned(array $params): array
        {
            $signParams = $params;
            unset($signParams['sign_type']);
            ksort($signParams);
            $params['sign'] = md5(stripslashes(urldecode(http_build_query($signParams))) . $this->epayGatewayKey());
            return $params;
        }

        private function epayCallback(Order $order, ?string $money, string $transaction = 'EPAY-P1-TX'): array
        {
            $params = [
                'pid' => '1001',
                'type' => 'alipay',
                'out_trade_no' => $order->trade_no,
                'trade_no' => $transaction,
                'name' => $order->trade_no,
                'trade_status' => 'TRADE_SUCCESS',
                'sign_type' => 'MD5',
            ];
            if ($money !== null) {
                $params['money'] = $money;
            }
            $this->fakeQuery($order, $params);
            return $this->epaySigned($params);
        }

        // ---------------- D-P1-15: EPay three states, end to end ----------------

        public function test_epay_normal_callback_completes_order(): void
        {
            $gateway = $this->makeEpayGateway();
            $order = $this->makeOrder($this->makeUser(), $this->makePlan());

            $response = $this->call('POST', "/api/v1/guest/payment/notify/EPay/{$gateway->uuid}", $this->epayCallback($order, '29.00'));

            $response->assertStatus(200);
            $this->assertSame('success', $response->getContent());
            $completed = Order::findOrFail($order->id);
            $this->assertSame(Order::STATUS_COMPLETED, $completed->status);
            $this->assertSame('EPAY-P1-TX', $completed->callback_no);
        }

        public function test_epay_underpaid_callback_fails_closed(): void
        {
            $gateway = $this->makeEpayGateway();
            $order = $this->makeOrder($this->makeUser(), $this->makePlan());

            // Validly signed for the amount actually paid (less than
            // the order total): only reconciliation can stop this.
            $response = $this->call('POST', "/api/v1/guest/payment/notify/EPay/{$gateway->uuid}", $this->epayCallback($order, '1.00'));

            $response->assertStatus(400);
            $this->assertSame(Order::STATUS_PENDING, Order::findOrFail($order->id)->status);
        }

        public function test_epay_callback_missing_amount_field_fails_closed(): void
        {
            $gateway = $this->makeEpayGateway();
            $order = $this->makeOrder($this->makeUser(), $this->makePlan());

            // Validly signed but carries no money field at all: the
            // plugin cannot report paid_amount_cents, so the callback
            // is rejected before any order handling.
            $response = $this->call('POST', "/api/v1/guest/payment/notify/EPay/{$gateway->uuid}", $this->epayCallback($order, null));

            $response->assertStatus(422);
            $fresh = Order::findOrFail($order->id);
            $this->assertSame(Order::STATUS_PENDING, $fresh->status);
            $this->assertNull($fresh->callback_no);
        }

        // ---------------- D-P1-15: controller requires the evidence ----------------


        // R3 (F3): callHandle bootstraps the plugin row itself; a
        // Payment-only gateway row is the correct fixture here (the
        // trait's makeEpayGateway also creates the plugin row, which
        // collides with callHandle's own plugin forceCreate).
        private function makeGatewayRow(): \App\Models\Payment
        {
            return \App\Models\Payment::forceCreate([
                'uuid' => 'p1rowuuid00000000000000000001',
                'payment' => 'EPay',
                'name' => 'receipt gateway',
                'enable' => 1,
                'config' => json_encode([
                    'url' => 'https://pay.example.com', 'pid' => '1001',
                    'key' => 'epay-secret', 'type' => 'alipay',
                ]),
                'created_at' => time(), 'updated_at' => time(),
            ]);
        }

        public function test_handle_fails_closed_when_amount_evidence_missing(): void
        {
            $this->makeGatewayRow();
            $order = $this->makeOrder($this->makeUser(), $this->makePlan());

            $result = $this->callHandle($order, 'CB-NO-AMOUNT', ['paid_currency' => 'CNY']);

            $this->assertFalse($result);
            $this->assertSame(Order::STATUS_PENDING, Order::findOrFail($order->id)->status);
        }

        public function test_query_uses_contract_when_callback_currency_missing(): void
        {
            $this->makeGatewayRow();
            $order = $this->makeOrder($this->makeUser(), $this->makePlan());

            $result = $this->callHandle($order, 'CB-NO-CURRENCY', ['paid_amount_cents' => 2900]);

            $this->assertTrue($result);
            $this->assertSame(Order::STATUS_COMPLETED, Order::findOrFail($order->id)->status);
        }

        // ---------------- D-P1-15: service layer enforces reconciliation ----------------

        public function test_apply_payment_rejects_evidence_bound_to_another_order(): void
        {
            $order = $this->makeOrder($this->makeUser(), $this->makePlan());

            $result = (new OrderService($order))->applyPayment('CB-BIND', [
                'trade_no' => 'SOME-OTHER-ORDER',
                'paid_amount_cents' => 2900,
                'paid_currency' => 'CNY',
            ]);

            $this->assertSame(OrderService::PAYMENT_FAILED, $result);
            $this->assertSame(Order::STATUS_PENDING, Order::findOrFail($order->id)->status);
        }

        public function test_apply_payment_rejects_underpaid_evidence(): void
        {
            $order = $this->makeOrder($this->makeUser(), $this->makePlan());

            $result = (new OrderService($order))->applyPayment('CB-UNDER', [
                'trade_no' => $order->trade_no,
                'paid_amount_cents' => 100,
                'paid_currency' => 'CNY',
            ]);

            $this->assertSame(OrderService::PAYMENT_FAILED, $result);
            $this->assertSame(Order::STATUS_PENDING, Order::findOrFail($order->id)->status);
        }

        public function test_apply_payment_rejects_incomplete_evidence(): void
        {
            $order = $this->makeOrder($this->makeUser(), $this->makePlan());

            $result = (new OrderService($order))->applyPayment('CB-INCOMPLETE', [
                'trade_no' => $order->trade_no,
                'paid_currency' => 'CNY',
            ]);

            $this->assertSame(OrderService::PAYMENT_FAILED, $result);
            $this->assertSame(Order::STATUS_PENDING, Order::findOrFail($order->id)->status);
        }

        public function test_apply_payment_accepts_reconciled_evidence(): void
        {
            $order = $this->makeOrder($this->makeUser(), $this->makePlan());

            $result = (new OrderService($order))->applyPayment('CB-OK', [
                'trade_no' => $order->trade_no,
                'paid_amount_cents' => 2900,
                'paid_currency' => 'CNY',
            ]);

            $this->assertSame(OrderService::PAYMENT_APPLIED, $result);
            $this->assertSame('CB-OK', Order::findOrFail($order->id)->callback_no);
        }

        public function test_apply_payment_accepts_recorded_attempt_quote(): void
        {
            $user = $this->makeUser();
            $plan = $this->makePlan();
            // Current quote is 3100 (2900 + 200 handling); an earlier
            // checkout attempt quoted 3000 and is what was paid.
            $order = $this->makeOrder($user, $plan, ['handling_amount' => 200]);
            $payment = Payment::forceCreate([
                'uuid' => 'p1attemptuuid00000000000000001', 'payment' => 'EPay', 'name' => 'A', 'enable' => 1,
                'config' => '{}', 'created_at' => time(), 'updated_at' => time(),
            ]);
            OrderPaymentAttempt::create([
                'order_id' => $order->id, 'payment_id' => $payment->id,
                'handling_amount' => 100, 'payable_cents' => 3000,
            ]);

            $result = (new OrderService($order))->applyPayment('CB-ATTEMPT', [
                'trade_no' => $order->trade_no,
                'paid_amount_cents' => 3000,
                'paid_currency' => 'CNY',
            ]);

            $this->assertSame(OrderService::PAYMENT_APPLIED, $result);
        }

        public function test_apply_payment_without_evidence_keeps_internal_behaviour(): void
        {
            // FIX-P4 (F-P-26-1): the admin manual path keeps working
            // exactly as before -- through applyPayment()'s explicit
            // $manual argument (note + admin), as the admin controller
            // calls it. A bare 'manual_operation_' callback prefix
            // without the manual payload is no longer sufficient.
            $order = $this->makeOrder($this->makeUser(), $this->makePlan());

            $result = (new OrderService($order))->applyPayment(
                'manual_operation_' . $order->trade_no,
                null,
                ['note' => 'manual reconciliation', 'admin_id' => 1]
            );

            $this->assertSame(OrderService::PAYMENT_APPLIED, $result);
        }

        // ---------------- D-P1-13: Coinbase JSON ----------------

        private function coinbasePlugin(): \Plugin\Coinbase\Plugin
        {
            $plugin = new \Plugin\Coinbase\Plugin('Coinbase');
            $plugin->setConfig([
                'coinbase_url' => 'https://api.commerce.coinbase.com/charges',
                'coinbase_api_key' => 'cb-key',
                'coinbase_webhook_key' => 'cb-wh',
            ]);
            return $plugin;
        }

        public function test_coinbase_pay_posts_json_and_validates_local_pricing(): void
        {
            $GLOBALS['__p1_coinbase_response'] = json_encode([
                'data' => [
                    'hosted_url' => 'https://commerce.coinbase.com/charges/ABC',
                    'pricing' => ['local' => ['amount' => '29.00', 'currency' => 'CNY']],
                ],
            ]);

            $result = $this->coinbasePlugin()->pay([
                'trade_no' => 'CB-ORDER-1',
                'total_amount' => 2900,
            ]);

            $this->assertSame(1, $result['type']);
            $this->assertSame('https://commerce.coinbase.com/charges/ABC', $result['data']);

            $captured = $GLOBALS['__p1_coinbase_curl'];
            $body = $captured['options'][CURLOPT_POSTFIELDS] ?? null;
            $this->assertIsString($body);
            $decoded = json_decode($body, true);
            // The nested fixed-price payload must survive as JSON,
            // not be flattened by http_build_query.
            $this->assertSame('fixed_price', $decoded['pricing_type']);
            $this->assertSame('29.00', $decoded['local_price']['amount']);
            $this->assertSame('CNY', $decoded['local_price']['currency']);
            $this->assertSame('CB-ORDER-1', $decoded['metadata']['outTradeNo']);
            $headers = $captured['options'][CURLOPT_HTTPHEADER] ?? [];
            $this->assertContains('Content-Type: application/json', $headers);
        }

        public function test_coinbase_pay_rejects_response_without_local_pricing(): void
        {
            $GLOBALS['__p1_coinbase_response'] = json_encode([
                'data' => ['hosted_url' => 'https://commerce.coinbase.com/charges/ABC'],
            ]);

            // F-TP-14-14: pin the rejection itself, not only its type.
            // All pay() rejection branches raise the same generic
            // message (a production limitation registered in the build
            // note), so case isolation comes from the fixture -- only
            // the named defect is present in the canned response -- and
            // from proof that the request reached the Coinbase API call
            // before being rejected.
            try {
                $this->coinbasePlugin()->pay([
                    'trade_no' => 'CB-ORDER-2',
                    'total_amount' => 2900,
                ]);
                $this->fail('Coinbase pay() must reject a response without local pricing');
            } catch (ApiException $e) {
                $this->assertSame('error!', $e->getMessage());
                $this->assertSame(
                    'https://api.commerce.coinbase.com/charges',
                    $GLOBALS['__p1_coinbase_curl']['options'][CURLOPT_URL] ?? null
                );
            }
        }

        public function test_coinbase_pay_rejects_response_with_wrong_amount(): void
        {
            // FIX-P11 (F-G-01-86): a charge created for any amount other
            // than the order total must not be handed to the customer.
            $GLOBALS['__p1_coinbase_response'] = json_encode([
                'data' => [
                    'hosted_url' => 'https://commerce.coinbase.com/charges/ABC',
                    'pricing' => ['local' => ['amount' => '1.00', 'currency' => 'CNY']],
                ],
            ]);

            // F-TP-14-14: pin the rejection itself, not only its type.
            // All pay() rejection branches raise the same generic
            // message (a production limitation registered in the build
            // note), so case isolation comes from the fixture -- only
            // the named defect is present in the canned response -- and
            // from proof that the request reached the Coinbase API call
            // before being rejected.
            try {
                $this->coinbasePlugin()->pay([
                    'trade_no' => 'CB-ORDER-3',
                    'total_amount' => 2900,
                ]);
                $this->fail('Coinbase pay() must reject a response whose amount differs from the order total');
            } catch (ApiException $e) {
                $this->assertSame('error!', $e->getMessage());
                $this->assertSame(
                    'https://api.commerce.coinbase.com/charges',
                    $GLOBALS['__p1_coinbase_curl']['options'][CURLOPT_URL] ?? null
                );
            }
        }

        public function test_coinbase_pay_rejects_response_with_wrong_currency(): void
        {
            $GLOBALS['__p1_coinbase_response'] = json_encode([
                'data' => [
                    'hosted_url' => 'https://commerce.coinbase.com/charges/ABC',
                    'pricing' => ['local' => ['amount' => '29.00', 'currency' => 'USD']],
                ],
            ]);

            // F-TP-14-14: pin the rejection itself, not only its type.
            // All pay() rejection branches raise the same generic
            // message (a production limitation registered in the build
            // note), so case isolation comes from the fixture -- only
            // the named defect is present in the canned response -- and
            // from proof that the request reached the Coinbase API call
            // before being rejected.
            try {
                $this->coinbasePlugin()->pay([
                    'trade_no' => 'CB-ORDER-4',
                    'total_amount' => 2900,
                ]);
                $this->fail('Coinbase pay() must reject a response whose currency differs from the order currency');
            } catch (ApiException $e) {
                $this->assertSame('error!', $e->getMessage());
                $this->assertSame(
                    'https://api.commerce.coinbase.com/charges',
                    $GLOBALS['__p1_coinbase_curl']['options'][CURLOPT_URL] ?? null
                );
            }
        }

        // ---------------- D-P1-14: AlipayF2f app_id / seller_id ----------------

        /** @return array{0:string,1:string} [private key PEM, public key base64 body] */
        private function alipayKeyPair(): array
        {
            $key = openssl_pkey_new([
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ]);
            openssl_pkey_export($key, $privatePem);
            $details = openssl_pkey_get_details($key);
            $publicBody = preg_replace('/-----(BEGIN|END) PUBLIC KEY-----|\s+/', '', $details['key']);
            return [$privatePem, $publicBody];
        }

        private function alipaySignedParams(string $privatePem, array $overrides = []): array
        {
            $params = array_merge([
                'app_id' => '2021000000000001',
                'seller_id' => '2088000000000001',
                'out_trade_no' => 'ALI-ORDER-1',
                'trade_no' => 'ALI-TX-1',
                'trade_status' => 'TRADE_SUCCESS',
                'total_amount' => '29.00',
            ], $overrides);
            $signParams = $params;
            ksort($signParams);
            $pairs = [];
            foreach ($signParams as $k => $v) {
                $pairs[] = $k . '=' . $v;
            }
            openssl_sign(implode('&', $pairs), $signature, $privatePem, OPENSSL_ALGO_SHA256);
            $params['sign'] = base64_encode($signature);
            $params['sign_type'] = 'RSA2';
            return $params;
        }

        private function alipayPlugin(string $publicBody, array $extraConfig = []): \Plugin\AlipayF2f\Plugin
        {
            $plugin = new \Plugin\AlipayF2f\Plugin('AlipayF2F');
            $plugin->setConfig(array_merge([
                'app_id' => '2021000000000001',
                'private_key' => 'unused-in-notify',
                'public_key' => $publicBody,
            ], $extraConfig));
            return $plugin;
        }

        public function test_alipay_notify_accepts_own_app_id(): void
        {
            [$privatePem, $publicBody] = $this->alipayKeyPair();

            $verify = $this->alipayPlugin($publicBody)->notify($this->alipaySignedParams($privatePem));

            $this->assertIsArray($verify);
            $this->assertSame('ALI-ORDER-1', $verify['trade_no']);
            $this->assertSame(2900, $verify['paid_amount_cents']);
            $this->assertSame('CNY', $verify['paid_currency']);
        }

        public function test_alipay_notify_rejects_foreign_app_id_with_valid_signature(): void
        {
            [$privatePem, $publicBody] = $this->alipayKeyPair();

            // The signature is a genuine Alipay-platform signature —
            // but the payment was made to a DIFFERENT merchant app
            // (the attacker's own), so it must fail closed here.
            $verify = $this->alipayPlugin($publicBody)->notify(
                $this->alipaySignedParams($privatePem, ['app_id' => '2021999999999999'])
            );

            $this->assertFalse($verify);
        }

        public function test_alipay_notify_rejects_wrong_seller_id_when_configured(): void
        {
            [$privatePem, $publicBody] = $this->alipayKeyPair();

            $verify = $this->alipayPlugin($publicBody, ['seller_id' => '2088000000000001'])->notify(
                $this->alipaySignedParams($privatePem, ['seller_id' => '2088999999999999'])
            );

            $this->assertFalse($verify);
        }

    public function test_epay_signature_known_answer_vector(): void
    {
        // DB-06 KAT: fixed param set + signature computed independently of
        // the plugin (gateway MD5 scheme, frozen literal). If the plugin's
        // normalization drifts from the gateway spec, this fails even
        // though the dynamic epayCallback fixture would still agree with it.
        $plugin = new \Plugin\Epay\Plugin('EPay');
        $plugin->setConfig(['pid' => '1001', 'key' => 'epay-secret', 'url' => 'https://pay.example.com', 'type' => 'alipay']);
        $verify = $plugin->notify([
            'pid' => '1001', 'type' => 'alipay', 'out_trade_no' => 'ORDER20261125001',
            'trade_no' => 'EPAY-TX-1', 'name' => 'ORDER20261125001', 'money' => '29.00',
            'trade_status' => 'TRADE_SUCCESS', 'sign_type' => 'MD5',
            'sign' => '8923201637c0fa444686ebdce49a7baf',
        ]);
        $this->assertIsArray($verify);
        $this->assertSame('ORDER20261125001', $verify['trade_no']);
        $this->assertSame(2900, $verify['paid_amount_cents']);
    }
    }
}

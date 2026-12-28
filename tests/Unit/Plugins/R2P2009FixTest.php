<?php

namespace Tests\Unit\Plugins {

    use App\Exceptions\ApiException;
    use Illuminate\Http\Request;
    use Illuminate\Support\Facades\Http;
    use Tests\TestCase;

    require_once __DIR__ . '/../../../plugins-core/AlipayF2f/Plugin.php';
    require_once __DIR__ . '/../../../plugins-core/AlipayF2f/library/AlipayF2F.php';
    require_once __DIR__ . '/../../../plugins-core/Epay/Plugin.php';
    require_once __DIR__ . '/../../../plugins-core/Mgate/Plugin.php';
    require_once __DIR__ . '/../../../plugins-core/Coinbase/Plugin.php';
    require_once __DIR__ . '/../../../plugins-core/Btcpay/Plugin.php';
    require_once __DIR__ . '/../../../plugins-core/CoinPayments/Plugin.php';

    /**
     * FIX-R2-P2-009 (audit round 2, batch G-01 singles):
     * F-G-01-01/02/04/07/10 (AlipayF2f), F-G-01-14 (Btcpay),
     * F-G-01-20/21 (CoinPayments), F-G-01-26/27/28 (Coinbase),
     * F-G-01-32/33/34 (Epay), F-G-01-38/39 (Mgate).
     * F-G-01-44 (Telegram) is covered in
     * tests/Feature/User/TelegramBindingConsistencyTest.php;
     * F-G-01-15 and F-G-01-45 are escalated, see the build report.
     *
     * The namespace-scoped getallheaders/file_get_contents doubles for
     * Btcpay/Coinbase/CoinPayments live in PaymentClosureTest.php; run
     * this file together with it (as the full suite does).
     */
    class R2P2009FixTest extends TestCase
    {
        // ---------- AlipayF2f ----------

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

        public function test_alipay_notify_accepts_trade_finished(): void
        {
            [$privatePem, $publicBody] = $this->alipayKeyPair();
            $verify = $this->alipayPlugin($publicBody)->notify(
                $this->alipaySignedParams($privatePem, ['trade_status' => 'TRADE_FINISHED'])
            );
            $this->assertIsArray($verify);
            $this->assertSame(2900, $verify['paid_amount_cents']);
        }

        public function test_alipay_verify_with_invalid_public_key_returns_false_not_typeerror(): void
        {
            $gateway = new \Plugin\AlipayF2f\library\AlipayF2F();
            $gateway->setAlipayPublicKey('');
            $this->assertFalse($gateway->verify(['sign' => base64_encode('x'), 'a' => '1']));
        }

        public function test_alipay_notify_with_invalid_public_key_returns_false(): void
        {
            [$privatePem] = $this->alipayKeyPair();
            $verify = $this->alipayPlugin('not-a-key')->notify($this->alipaySignedParams($privatePem));
            $this->assertFalse($verify);
        }

        public function test_alipay_build_sign_with_invalid_private_key_throws_exception_not_typeerror(): void
        {
            $gateway = new \Plugin\AlipayF2f\library\AlipayF2F();
            $gateway->setPrivateKey('');
            $method = new \ReflectionMethod($gateway, 'buildSign');
            $method->setAccessible(true);
            try {
                $method->invoke($gateway, 'a=1');
                $this->fail('invalid private key must fail');
            } catch (\Exception $e) {
                $this->assertNotInstanceOf(\TypeError::class, $e);
            }
        }

        public function test_alipay_form_exposes_seller_id(): void
        {
            $plugin = new \Plugin\AlipayF2f\Plugin('AlipayF2F');
            $this->assertArrayHasKey('seller_id', $plugin->form());
        }

        public function test_alipay_pay_formats_amount_from_integer_cents(): void
        {
            [$privatePem] = $this->alipayKeyPair();
            $plugin = new \Plugin\AlipayF2f\Plugin('AlipayF2F');
            $plugin->setConfig([
                'app_id' => '2021000000000001',
                'private_key' => $privatePem,
                'public_key' => '',
            ]);
            Http::fake([
                'openapi.alipay.com/*' => Http::response(json_encode([
                    'alipay_trade_precreate_response' => [
                        'code' => '10000', 'msg' => 'Success',
                        'qr_code' => 'https://qr.example/x', 'out_trade_no' => 'ALI-ORDER-9',
                    ],
                ])),
            ]);
            $result = $plugin->pay([
                'trade_no' => 'ALI-ORDER-9',
                'total_amount' => 2905,
                'notify_url' => 'https://example.test/notify',
            ]);
            $this->assertSame('https://qr.example/x', $result['data']);
            Http::assertSent(function ($request) {
                $biz = json_decode($request['biz_content'], true);
                return $biz['total_amount'] === '29.05';
            });
        }

        // ---------- Btcpay (F-G-01-14) ----------

        public function test_btcpay_notify_url_encodes_invoice_id(): void
        {
            $payload = json_encode(['invoiceId' => '../admin?x=1#frag', 'type' => 'InvoiceSettled']);
            $GLOBALS['__btcpay_headers'] = [
                'Btcpay-Sig' => 'sha256=' . hash_hmac('sha256', $payload, 'btcpay-webhook-secret'),
            ];
            $GLOBALS['__btcpay_invoice_body'] = json_encode([
                'status' => 'Settled', 'amount' => '29.00', 'currency' => 'CNY',
                'metadata' => ['orderId' => 'ORDER-1'],
            ]);
            $this->app->instance('request', Request::create('/notify', 'POST', [], [], [], [], $payload));
            $plugin = new \Plugin\Btcpay\Plugin('BTCPay');
            $plugin->setConfig([
                'btcpay_url' => 'https://btcpay.example.com/',
                'btcpay_storeId' => 'store-1',
                'btcpay_api_key' => 'btcpay-key',
                'btcpay_webhook_key' => 'btcpay-webhook-secret',
            ]);
            try {
                $plugin->notify([]);
            } finally {
                $GLOBALS['__btcpay_headers'] = [];
                $GLOBALS['__btcpay_invoice_body'] = false;
            }
            $url = $GLOBALS['__btcpay_last_url'] ?? '';
            $this->assertStringContainsString(rawurlencode('../admin?x=1#frag'), $url);
            $this->assertStringNotContainsString('/invoices/../', $url);
        }

        // ---------- CoinPayments (F-G-01-20/21) ----------

        private function coinPaymentsNotifyRaw(string $rawBody, string $hmacKey = 'cp-ipn-secret'): array|string
        {
            $GLOBALS['__coinpayments_headers'] = [
                'Hmac' => hash_hmac('sha512', $rawBody, $hmacKey),
            ];
            $this->app->instance('request', Request::create('/notify', 'POST', [], [], [], [], $rawBody));
            $plugin = new \Plugin\CoinPayments\Plugin('CoinPayments');
            $plugin->setConfig([
                'coinpayments_merchant_id' => 'merchant-1',
                'coinpayments_ipn_secret' => 'cp-ipn-secret',
                'coinpayments_currency' => 'CNY',
            ]);
            try {
                parse_str($rawBody, $params);
                return $plugin->notify($params);
            } finally {
                $GLOBALS['__coinpayments_headers'] = [];
            }
        }

        public function test_coinpayments_hmac_covers_raw_body_in_original_order(): void
        {
            // Field order is deliberately NOT alphabetical: the old
            // re-serializing verifier would compute a different HMAC.
            $raw = 'txn_id=CP-TX-9&status=100&merchant=merchant-1&item_number=ORDER-9&currency1=CNY&amount1=29.00';
            $verify = $this->coinPaymentsNotifyRaw($raw);
            $this->assertIsArray($verify);
            $this->assertSame(2900, $verify['paid_amount_cents']);
        }

        public function test_coinpayments_merchant_id_strict_comparison(): void
        {
            $plugin = new \Plugin\CoinPayments\Plugin('CoinPayments');
            $plugin->setConfig([
                'coinpayments_merchant_id' => '0',
                'coinpayments_ipn_secret' => 'cp-ipn-secret',
                'coinpayments_currency' => 'CNY',
            ]);
            try {
                $plugin->notify(['merchant' => '0e999']);
                $this->fail("'0e999' must not loosely equal merchant id '0'");
            } catch (ApiException $e) {
                $this->assertStringContainsString('Merchant ID', $e->getMessage());
            }
        }

        // ---------- Coinbase (F-G-01-26/27) ----------

        private function coinbaseNotifyRaw(string $payload): array
        {
            $GLOBALS['__coinbase_headers'] = [
                'X-Cc-Webhook-Signature' => hash_hmac('sha256', $payload, 'cb-webhook-secret'),
            ];
            $this->app->instance('request', Request::create('/notify', 'POST', [], [], [], [], $payload));
            $plugin = new \Plugin\Coinbase\Plugin('Coinbase');
            $plugin->setConfig([
                'coinbase_url' => 'https://api.commerce.coinbase.com/charges',
                'coinbase_api_key' => 'cb-key',
                'coinbase_webhook_key' => 'cb-webhook-secret',
            ]);
            try {
                return $plugin->notify([]);
            } finally {
                $GLOBALS['__coinbase_headers'] = [];
            }
        }

        private function coinbasePayload(string $eventId, string $eventType): string
        {
            return json_encode([
                'event' => [
                    'id' => $eventId,
                    'type' => $eventType,
                    'data' => [
                        'id' => 'charge-1',
                        'code' => 'charge-code-1',
                        'metadata' => ['outTradeNo' => 'ORDER-CB-1'],
                        'pricing' => ['local' => ['amount' => '29.00', 'currency' => 'CNY']],
                        'payments' => [
                            ['status' => 'CONFIRMED', 'value' => ['local' => ['amount' => '29.00', 'currency' => 'CNY']]],
                        ],
                    ],
                ],
            ]);
        }

        public function test_coinbase_callback_no_is_stable_charge_id_across_events(): void
        {
            $a = $this->coinbaseNotifyRaw($this->coinbasePayload('evt-A', 'charge:confirmed'));
            $b = $this->coinbaseNotifyRaw($this->coinbasePayload('evt-B', 'charge:resolved'));
            $this->assertSame('charge-1', $a['callback_no']);
            $this->assertSame('charge-1', $b['callback_no']);
        }

        public function test_coinbase_hmac_uses_untrimmed_raw_payload(): void
        {
            $payload = $this->coinbasePayload('evt-A', 'charge:confirmed') . "\n";
            $verify = $this->coinbaseNotifyRaw($payload);
            $this->assertSame(2900, $verify['paid_amount_cents']);
        }

        // ---------- Epay (F-G-01-32/33/34) ----------

        private function epayPlugin(): \Plugin\Epay\Plugin
        {
            $plugin = new \Plugin\Epay\Plugin('EPay');
            $plugin->setConfig(['pid' => '1001', 'key' => 'epay-secret', 'url' => 'https://pay.example.com', 'type' => 'alipay']);
            return $plugin;
        }

        public function test_epay_sign_string_uses_raw_values_with_special_chars(): void
        {
            $params = [
                'pid' => '1001',
                'type' => 'alipay',
                'out_trade_no' => 'ORDER-EP-1',
                'trade_no' => 'EP-TX-1',
                'name' => 'A+B 100% & x=y \\path',
                'money' => '29.00',
                'trade_status' => 'TRADE_SUCCESS',
                'sign_type' => 'MD5',
            ];
            $signParams = $params;
            unset($signParams['sign_type']);
            ksort($signParams);
            $pairs = [];
            foreach ($signParams as $k => $v) {
                $pairs[] = $k . '=' . $v;
            }
            $params['sign'] = md5(implode('&', $pairs) . 'epay-secret');
            $verify = $this->epayPlugin()->notify($params);
            $this->assertIsArray($verify);
            $this->assertSame(2900, $verify['paid_amount_cents']);
        }

        public function test_epay_pay_sign_matches_canonical_raw_string(): void
        {
            $result = $this->epayPlugin()->pay([
                'trade_no' => 'ORDER+1&x',
                'total_amount' => 2900,
                'notify_url' => 'https://example.test/notify?a=1&b=2',
                'return_url' => 'https://example.test/return?r=1',
            ]);
            parse_str(parse_url($result['data'], PHP_URL_QUERY), $query);
            $sign = $query['sign'];
            unset($query['sign'], $query['sign_type']);
            ksort($query);
            $pairs = [];
            foreach ($query as $k => $v) {
                $pairs[] = $k . '=' . $v;
            }
            $this->assertSame(md5(implode('&', $pairs) . 'epay-secret'), $sign);
        }

        public function test_epay_query_order_sends_all_parameters_in_query_string(): void
        {
            // QUERY-TRANSPORT-20261228: the deployed epay build reads
            // act/pid/key from the query string only; a form POST is
            // answered {"code":-5,"No Act!"} (production-proven against
            // the live cilipay gateway). Pin the GET form so the query
            // transport cannot silently regress to a body-carried
            // query again.
            Http::fake([
                'pay.example.com/*' => Http::response(['code' => 1, 'status' => '1'], 200),
            ]);
            $body = $this->epayPlugin()->queryOrder('ORDER-EP-1');
            $this->assertSame(1, $body['code']);
            Http::assertSent(function ($request) {
                $url = $request->url();
                return $request->method() === 'GET'
                    && str_starts_with($url, 'https://pay.example.com/api.php?')
                    && str_contains($url, 'act=order')
                    && str_contains($url, 'pid=1001')
                    && str_contains($url, 'key=epay-secret')
                    && str_contains($url, 'out_trade_no=ORDER-EP-1');
            });
        }

        // ---------- Mgate (F-G-01-38/39) ----------

        private function mgatePlugin(): \Plugin\Mgate\Plugin
        {
            $plugin = new \Plugin\Mgate\Plugin('MGate');
            $plugin->setConfig([
                'mgate_url' => 'https://mgate.example.com',
                'mgate_app_id' => 'app-1',
                'mgate_app_secret' => 'mgate-secret',
            ]);
            return $plugin;
        }

        private function mgateSignedParams(array $overrides = []): array
        {
            $params = array_merge([
                'app_id' => 'app-1',
                'out_trade_no' => 'ORDER-MG-1',
                'trade_no' => 'MG-TX-1',
                'total_amount' => '2900',
                'status' => 'SUCCESS',
            ], $overrides);
            $signParams = $params;
            ksort($signParams);
            $params['sign'] = md5(http_build_query($signParams) . 'mgate-secret');
            return $params;
        }

        public function test_mgate_notify_rejects_foreign_app_id(): void
        {
            $this->assertFalse($this->mgatePlugin()->notify(
                $this->mgateSignedParams(['app_id' => 'app-2'])
            ));
        }

        public function test_mgate_notify_reports_callback_currency(): void
        {
            $verify = $this->mgatePlugin()->notify(
                $this->mgateSignedParams(['currency' => 'USD'])
            );
            $this->assertIsArray($verify);
            $this->assertSame('USD', $verify['paid_currency']);
        }
    }
}

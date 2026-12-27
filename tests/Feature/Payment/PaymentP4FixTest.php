<?php

namespace Tests\Feature\Payment {

    use App\Exceptions\ApiException;
    use App\Http\Controllers\V2\Admin\PaymentController;
    use App\Models\Order;
    use App\Models\Payment;
    use App\Models\Plan;
    use App\Models\User;
    use App\Services\OrderService;
    use Illuminate\Foundation\Testing\RefreshDatabase;
    use Tests\TestCase;

    require_once __DIR__ . '/../../../plugins-core/AlipayF2f/library/AlipayF2F.php';
    require_once __DIR__ . '/../../../plugins-core/CoinPayments/Plugin.php';

    // The CoinPayments plugin reads the IPN HMAC from getallheaders(),
    // which does not exist under the CLI SAPI. PaymentClosureTest
    // defines a namespaced double for the unit suite unconditionally,
    // so this file must not declare one at load time; the helper below
    // defines it lazily at runtime only if no other test file did.

    /**
     * FIX-P4 payment trust chain, 2026-12-20:
     *  - F-P-26-1: OrderService::applyPayment is fail-closed in every
     *    release state (OBSERVATION included): a pending, non-balance,
     *    non-manual order is never fulfilled without reconciled
     *    payment evidence. Evidence callbacks, the balance/free path
     *    and the admin manual path keep working.
     *  - F-G-01-29/11: AlipayF2f rebuilds a usable PEM from multi-line
     *    private keys (previously it rebuilt an empty body).
     *  - F-G-01-62/39: CoinPayments completes for a non-CNY configured
     *    currency when the IPN currency matches the configuration.
     *  - F-P-06-101: PaymentController::fetch strips every
     *    secret-bearing config field, not only 'key'.
     *
     * All credential-looking values below are fictional test strings.
     */
    class PaymentP4FixTest extends TestCase
    {
        use RefreshDatabase;

        protected function setUp(): void
        {
            parent::setUp();
            config()->set('cache.stores.redis', ['driver' => 'array']);
            \Illuminate\Support\Facades\Cache::forgetDriver('redis');
            app()->forgetInstance(\App\Support\Setting::class);
        }

        protected function tearDown(): void
        {
            unset($GLOBALS['__p4_coinpayments_headers']);
            parent::tearDown();
        }

        // ---------------- fixtures ----------------

        private function makeUser(array $overrides = []): User
        {
            return User::forceCreate(array_merge([
                'email' => 'p4pay@example.com',
                'password' => bcrypt('password'),
                'uuid' => (string) \Illuminate\Support\Str::uuid(),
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
                'transfer_enable' => 200,
                'name' => 'P4 Pay Plan',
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

        private function makeOrder(User $user, Plan $plan, array $overrides = []): Order
        {
            return Order::forceCreate(array_merge([
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'type' => Order::TYPE_NEW_PURCHASE,
                'period' => Plan::PERIOD_MONTHLY,
                'trade_no' => 'P4PAY' . uniqid(),
                'total_amount' => 2900,
                'balance_amount' => 0,
                'status' => Order::STATUS_PENDING,
                'commission_status' => 0,
                'commission_balance' => 0,
                'created_at' => time(),
                'updated_at' => time(),
            ], $overrides));
        }

        // ---------------- F-P-26-1: fail-closed applyPayment ----------------

        public function test_forged_callback_without_evidence_cannot_fulfil_in_observation(): void
        {
            // No payment release-state row exists, so the state service
            // reports its OBSERVATION default -- the exact state in
            // which the evidence-less call previously fulfilled.
            $order = $this->makeOrder($this->makeUser(), $this->makePlan());

            $result = (new OrderService($order))->applyPayment('FORGED-CB-1');

            $this->assertSame(OrderService::PAYMENT_FAILED, $result);
            $fresh = Order::findOrFail($order->id);
            $this->assertSame(Order::STATUS_PENDING, $fresh->status);
            $this->assertNull($fresh->callback_no);
            $this->assertNull($fresh->paid_at);
        }

        public function test_paid_without_evidence_is_false_for_priced_order(): void
        {
            $order = $this->makeOrder($this->makeUser(), $this->makePlan());

            $this->assertFalse((new OrderService($order))->paid('FORGED-CB-2'));
            $this->assertSame(Order::STATUS_PENDING, Order::findOrFail($order->id)->status);
        }

        public function test_manual_prefix_without_manual_payload_cannot_fulfil(): void
        {
            $order = $this->makeOrder($this->makeUser(), $this->makePlan());

            $result = (new OrderService($order))->applyPayment('manual_operation_' . $order->trade_no);

            $this->assertSame(OrderService::PAYMENT_FAILED, $result);
            $this->assertSame(Order::STATUS_PENDING, Order::findOrFail($order->id)->status);
        }

        public function test_reconciled_evidence_callback_fulfils(): void
        {
            $order = $this->makeOrder($this->makeUser(), $this->makePlan());

            $result = (new OrderService($order))->applyPayment('CB-P4-OK', [
                'trade_no' => $order->trade_no,
                'paid_amount_cents' => 2900,
                'paid_currency' => 'CNY',
            ]);

            $this->assertSame(OrderService::PAYMENT_APPLIED, $result);
            $fresh = Order::findOrFail($order->id);
            $this->assertSame('CB-P4-OK', $fresh->callback_no);
            $this->assertSame(Order::STATUS_COMPLETED, $fresh->status, 'reconciled evidence must fulfil the order to COMPLETED, not any non-PENDING state');
            $this->assertNotNull($fresh->paid_at);
        }

        public function test_balance_covered_order_still_pays_without_evidence(): void
        {
            // The checkout free process: the balance leg was settled
            // at checkout (BALANCE-CAP-20261221: balance_deducted_at is
            // the settlement receipt), total_amount is 0 and checkout
            // calls paid() with the order's own trade_no.
            $order = $this->makeOrder($this->makeUser(), $this->makePlan(), [
                'total_amount' => 0,
                'balance_amount' => 2900,
                'balance_deducted_at' => time(),
            ]);

            $this->assertTrue((new OrderService($order))->paid($order->trade_no));
            $this->assertSame($order->trade_no, Order::findOrFail($order->id)->callback_no);
        }

        public function test_admin_manual_order_still_fulfils(): void
        {
            $order = $this->makeOrder($this->makeUser(), $this->makePlan());

            $result = (new OrderService($order))->applyPayment(
                'manual_operation_' . $order->trade_no,
                null,
                ['note' => 'bank transfer confirmed', 'admin_id' => 1]
            );

            $this->assertSame(OrderService::PAYMENT_APPLIED, $result);
            $this->assertSame(
                'manual_operation_' . $order->trade_no,
                Order::findOrFail($order->id)->callback_no
            );
        }

        // ---------------- F-G-01-29/11: Alipay multi-line private key ----------------

        /** @return array{0:string,1:string} [private PEM, public PEM] */
        private function rsaKeyPair(): array
        {
            $key = openssl_pkey_new([
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ]);
            openssl_pkey_export($key, $privatePem);
            $publicPem = openssl_pkey_get_details($key)['key'];
            return [$privatePem, $publicPem];
        }

        private function alipaySign(string $privateKeyMaterial, string $data): string
        {
            $gateway = new \Plugin\AlipayF2f\library\AlipayF2F();
            $gateway->setPrivateKey($privateKeyMaterial);
            $buildSign = new \ReflectionMethod($gateway, 'buildSign');
            $buildSign->setAccessible(true);
            return $buildSign->invoke($gateway, $data);
        }

        public function test_alipay_multiline_private_key_body_builds_valid_pem(): void
        {
            [$privatePem, $publicPem] = $this->rsaKeyPair();
            // Multi-line base64 body without PEM headers -- the shape
            // that previously rebuilt into an empty PEM body.
            $bodyLines = preg_replace('/-----BEGIN [^-]+-----|-----END [^-]+-----/', '', $privatePem);
            $bodyLines = trim($bodyLines);
            $this->assertStringContainsString("\n", $bodyLines);

            $signature = $this->alipaySign($bodyLines, 'p4-sign-data');

            $this->assertSame(
                1,
                openssl_verify('p4-sign-data', base64_decode($signature), $publicPem, OPENSSL_ALGO_SHA256)
            );
        }

        public function test_alipay_full_pem_and_single_line_keys_still_sign(): void
        {
            [$privatePem, $publicPem] = $this->rsaKeyPair();

            $fromPem = $this->alipaySign($privatePem, 'p4-sign-data');
            $this->assertSame(
                1,
                openssl_verify('p4-sign-data', base64_decode($fromPem), $publicPem, OPENSSL_ALGO_SHA256)
            );

            $singleLine = preg_replace('/\s+/', '', preg_replace('/-----BEGIN [^-]+-----|-----END [^-]+-----/', '', $privatePem));
            $fromSingleLine = $this->alipaySign($singleLine, 'p4-sign-data');
            $this->assertSame(
                1,
                openssl_verify('p4-sign-data', base64_decode($fromSingleLine), $publicPem, OPENSSL_ALGO_SHA256)
            );
        }

        // ---------------- F-G-01-62/39: CoinPayments non-CNY ----------------

        private function coinPaymentsNotify(string $configuredCurrency, array $params): array|string
        {
            if (!function_exists('Plugin\\CoinPayments\\getallheaders')) {
                eval('namespace Plugin\\CoinPayments; function getallheaders() { return $GLOBALS["__p4_coinpayments_headers"] ?? []; }');
            }
            // FIX-R2-P2-009 (F-G-01-20): the plugin now verifies the
            // HMAC over the raw request body; sign the body exactly as
            // sent and bind it as the request content.
            $request = http_build_query($params);
            $this->app->instance('request', \Illuminate\Http\Request::create('/notify', 'POST', [], [], [], [], $request));
            // Whichever getallheaders() double is active (this file's
            // lazy one or PaymentClosureTest's) reads one of these two
            // global names. F-TP-14-18: both names must denote ONE
            // storage slot, so the second name is bound by reference
            // instead of receiving an independently mutable copy --
            // the two doubles can no longer observe divergent headers.
            $GLOBALS['__p4_coinpayments_headers'] = [
                'Hmac' => hash_hmac('sha512', $request, 'fake-cp-ipn-secret'),
            ];
            $GLOBALS['__coinpayments_headers'] = &$GLOBALS['__p4_coinpayments_headers'];
            $plugin = new \Plugin\CoinPayments\Plugin('CoinPayments');
            $plugin->setConfig([
                'coinpayments_merchant_id' => 'fake-merchant-1',
                'coinpayments_ipn_secret' => 'fake-cp-ipn-secret',
                'coinpayments_currency' => $configuredCurrency,
            ]);
            try {
                return $plugin->notify($params);
            } finally {
                $GLOBALS['__p4_coinpayments_headers'] = [];
                $GLOBALS['__coinpayments_headers'] = [];
            }
        }

        public function test_coinpayments_non_cny_configured_currency_completes(): void
        {
            $verify = $this->coinPaymentsNotify('USD', [
                'merchant' => 'fake-merchant-1',
                'item_number' => 'P4-ORDER-USD',
                'txn_id' => 'CP-TX-USD-1',
                'status' => '100',
                'currency1' => 'USD',
                'amount1' => '29.00',
            ]);

            $this->assertIsArray($verify);
            $this->assertSame(2900, $verify['paid_amount_cents']);
            $this->assertSame('USD', $verify['paid_currency']);
            $this->assertSame('P4-ORDER-USD', $verify['trade_no']);
        }

        public function test_coinpayments_currency_mismatch_still_fails_closed(): void
        {
            // F-TP-14-19: pin the rejection REASON, not only the type --
            // an exception raised for a bad HMAC or a wrong merchant id
            // must not satisfy this test. notify() either returns the
            // verification array or throws, so the try/fail path also
            // proves no verification result was produced.
            try {
                $this->coinPaymentsNotify('USD', [
                    'merchant' => 'fake-merchant-1',
                    'item_number' => 'P4-ORDER-USD',
                    'txn_id' => 'CP-TX-USDT-1',
                    'status' => '100',
                    'currency1' => 'USDT',
                    'amount1' => '4.10',
                ]);
                $this->fail('CoinPayments notify() must fail closed on a currency mismatch');
            } catch (ApiException $e) {
                $this->assertSame(
                    'CoinPayments IPN amount cannot be reconciled to the configured currency',
                    $e->getMessage()
                );
            }
        }

        // ---------------- F-P-06-101: fetch redacts all secret fields ----------------

        public function test_payment_fetch_never_returns_secret_fields_in_plaintext(): void
        {
            // F-TP-14-20: the credential-shaped values are generated
            // per run, so no fixed credential-format string for any
            // gateway is kept in the repository; the redaction oracle
            // below still checks each generated value verbatim.
            $secrets = [
                'key' => 'fake-epay-key-' . bin2hex(random_bytes(6)),
                'private_key' => 'fake-alipay-private-' . bin2hex(random_bytes(6)),
                'coinpayments_ipn_secret' => 'fake-ipn-secret-' . bin2hex(random_bytes(6)),
                'coinbase_api_key' => 'fake-coinbase-api-' . bin2hex(random_bytes(6)),
                'coinbase_webhook_key' => 'fake-coinbase-wh-' . bin2hex(random_bytes(6)),
                'mgate_app_secret' => 'fake-mgate-secret-' . bin2hex(random_bytes(6)),
                'access_token' => 'fake-access-token-' . bin2hex(random_bytes(6)),
                'password' => 'fake-gateway-password-' . bin2hex(random_bytes(6)),
            ];
            $nestedSecret = 'fake-nested-secret-' . bin2hex(random_bytes(6));
            Payment::forceCreate([
                'uuid' => 'p4fetchuuid0000000000000000001',
                'payment' => 'EPay',
                'name' => 'P4 fetch redaction',
                'enable' => 1,
                'config' => json_encode(array_merge($secrets, [
                    'url' => 'https://pay.example.com',
                    'pid' => '1001',
                    'type' => 'alipay',
                    'credentials' => ['api_secret' => $nestedSecret],
                ])),
                'created_at' => time(),
                'updated_at' => time(),
            ]);

            $content = (new PaymentController())->fetch()->getContent();

            foreach ($secrets as $value) {
                $this->assertStringNotContainsString($value, $content);
            }
            $this->assertStringNotContainsString($nestedSecret, $content);
            // Non-secret configuration stays visible for the admin UI,
            // and the derived fingerprint for 'key' is still exposed.
            $this->assertStringContainsString('pay.example.com', $content);
            $this->assertStringContainsString('1001', $content);
            $this->assertStringContainsString(substr(hash('sha256', $secrets['key']), 0, 8), $content);
        }
    }
}

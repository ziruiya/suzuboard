<?php

/**
 * Namespace-scoped test doubles for the two webhook plugins that read
 * superglobal-ish helpers (getallheaders) or remote URLs
 * (file_get_contents) with unqualified calls inside their own namespace.
 * PHP resolves those calls to the plugin namespace first, so defining
 * them here intercepts the network/header edge without touching the
 * plugins under test.
 */
namespace Plugin\Coinbase {
    function getallheaders(): array
    {
        return $GLOBALS['__coinbase_headers'] ?? [];
    }
}

namespace Plugin\Btcpay {
    function getallheaders(): array
    {
        return $GLOBALS['__btcpay_headers'] ?? [];
    }

    function file_get_contents($filename, $use_include_path = false, $context = null, $offset = 0, $maxlen = null)
    {
        // F-TP-25-33: record the requested URL so tests can prove the
        // plugin fetched THIS invoice from THIS store, not just any URL.
        $GLOBALS['__btcpay_last_url'] = $filename;
        if (!str_contains((string) $filename, 'payment-methods')) {
            $GLOBALS['__btcpay_invoice_url'] = $filename;
        }
        // F-G-01-15 (wave7-t2a2-009): notify() now also fetches the
        // invoice payment-methods endpoint; dispatch by URL. The default
        // payment-methods body pays the 29.00 CNY fixture invoice in full
        // (0.001 BTC at a BTCPay-reported rate of 29000 CNY/BTC).
        if (str_contains((string) $filename, 'payment-methods')) {
            return $GLOBALS['__btcpay_payment_methods_body']
                ?? json_encode([['paymentMethod' => 'BTC', 'currency' => 'BTC', 'rate' => '29000', 'totalPaid' => '0.001', 'paymentMethodPaid' => '0.001']]);
        }
        return $GLOBALS['__btcpay_invoice_body'] ?? false;
    }
}

namespace Plugin\CoinPayments {
    function getallheaders(): array
    {
        return $GLOBALS['__coinpayments_headers'] ?? [];
    }
}

namespace Tests\Unit\Plugins {

    use App\Exceptions\ApiException;
    use Illuminate\Http\Request;
    use Tests\TestCase;

    require_once __DIR__ . '/../../../plugins-core/Epay/Plugin.php';
    require_once __DIR__ . '/../../../plugins-core/Mgate/Plugin.php';
    require_once __DIR__ . '/../../../plugins-core/Coinbase/Plugin.php';
    require_once __DIR__ . '/../../../plugins-core/Btcpay/Plugin.php';
    require_once __DIR__ . '/../../../plugins-core/CoinPayments/Plugin.php';

    /**
     * SB-AUD payment-closure batch: AUD-029 (MGate status), AUD-002/030
     * (amount/currency reconciliation data), AUD-004 (Coinbase/BTCPay
     * final-state checks), AUD-031 (MGate TLS verification).
     */
    class PaymentClosureTest extends TestCase
    {
        // ---------- EPay (AUD-002/030, the live payment chain) ----------

        private array $fixtureSecrets = [];

        /** DA-14/TP-25-31: per-instance generated plugin secrets; config and signing helpers for a plugin share one generated value. */
        private function fixtureSecret(string $name): string
        {
            return $this->fixtureSecrets[$name] ??= 'test-' . $name . '-' . bin2hex(random_bytes(6));
        }

        private function epayPlugin(): \Plugin\Epay\Plugin
        {
            $plugin = new \Plugin\Epay\Plugin('EPay');
            $plugin->setConfig(['pid' => '1001', 'key' => $this->fixtureSecret('epay'), 'url' => 'https://pay.example.com', 'type' => 'alipay']);
            return $plugin;
        }

        private function epaySignedParams(array $overrides = []): array
        {
            $params = array_merge([
                'pid' => '1001',
                'type' => 'alipay',
                'out_trade_no' => 'ORDER20261125001',
                'trade_no' => 'EPAY-TX-1',
                'name' => 'ORDER20261125001',
                'money' => '29.00',
                'trade_status' => 'TRADE_SUCCESS',
                'sign_type' => 'MD5',
            ], $overrides);
            $signParams = $params;
            unset($signParams['sign_type']);
            ksort($signParams);
            $params['sign'] = md5(stripslashes(urldecode(http_build_query($signParams))) . $this->fixtureSecret('epay'));
            return $params;
        }

        public function test_epay_notify_reports_paid_amount_for_reconciliation(): void
        {
            $verify = $this->epayPlugin()->notify($this->epaySignedParams());
            $this->assertIsArray($verify);
            $this->assertSame('ORDER20261125001', $verify['trade_no']);
            $this->assertSame(2900, $verify['paid_amount_cents']);
            $this->assertSame('CNY', $verify['paid_currency']);
        }

        public function test_epay_notify_without_amount_fails_closed(): void
        {
            $params = $this->epaySignedParams();
            unset($params['money']);
            // Re-sign without money so only the amount check can reject it.
            $signParams = $params;
            unset($signParams['sign'], $signParams['sign_type']);
            ksort($signParams);
            $params['sign'] = md5(stripslashes(urldecode(http_build_query($signParams))) . $this->fixtureSecret('epay'));
            $this->assertFalse($this->epayPlugin()->notify($params));
        }

        public function test_epay_notify_with_malformed_amount_fails_closed(): void
        {
            $this->assertFalse($this->epayPlugin()->notify($this->epaySignedParams(['money' => '29.005'])));
        }

        public function test_epay_notify_rejects_bad_signature(): void
        {
            $params = $this->epaySignedParams();
            $params['sign'] = str_repeat('0', 32);
            $this->assertFalse($this->epayPlugin()->notify($params));
        }

        // ---------- MGate (AUD-029 status, AUD-002 amount, AUD-031 TLS) ----------

        private function mgatePlugin(): \Plugin\Mgate\Plugin
        {
            $plugin = new \Plugin\Mgate\Plugin('MGate');
            $plugin->setConfig([
                'mgate_url' => 'https://mgate.example.com',
                'mgate_app_id' => 'app-1',
                'mgate_app_secret' => $this->fixtureSecret('mgate'),
            ]);
            return $plugin;
        }

        private function mgateSignedParams(array $overrides = []): array
        {
            $params = array_merge([
                'app_id' => 'app-1',
                'out_trade_no' => 'ORDER20261125002',
                'trade_no' => 'MG-TX-1',
                'total_amount' => '2900',
                'status' => 'SUCCESS',
            ], $overrides);
            $signParams = $params;
            ksort($signParams);
            $params['sign'] = md5(http_build_query($signParams) . $this->fixtureSecret('mgate'));
            return $params;
        }

        public function test_mgate_notify_accepts_final_status_and_reports_amount(): void
        {
            $verify = $this->mgatePlugin()->notify($this->mgateSignedParams());
            $this->assertIsArray($verify);
            $this->assertSame(2900, $verify['paid_amount_cents']);
            $this->assertSame('CNY', $verify['paid_currency']);
        }

        public function test_mgate_notify_without_status_fails_closed(): void
        {
            $params = $this->mgateSignedParams();
            unset($params['status']);
            $signParams = $params;
            unset($signParams['sign']);
            ksort($signParams);
            $params['sign'] = md5(http_build_query($signParams) . $this->fixtureSecret('mgate'));
            $this->assertFalse($this->mgatePlugin()->notify($params));
        }

        public function test_mgate_notify_with_failed_status_fails_closed(): void
        {
            $this->assertFalse($this->mgatePlugin()->notify($this->mgateSignedParams(['status' => 'FAILED'])));
            $this->assertFalse($this->mgatePlugin()->notify($this->mgateSignedParams(['status' => 'PENDING'])));
        }

        public function test_mgate_notify_without_amount_fails_closed(): void
        {
            $params = $this->mgateSignedParams();
            unset($params['total_amount']);
            $signParams = $params;
            unset($signParams['sign']);
            ksort($signParams);
            $params['sign'] = md5(http_build_query($signParams) . $this->fixtureSecret('mgate'));
            $this->assertFalse($this->mgatePlugin()->notify($params));
        }

        public function test_mgate_pay_no_longer_disables_tls_verification(): void
        {
            $source = file_get_contents(__DIR__ . '/../../../plugins-core/Mgate/Plugin.php');
            $this->assertStringNotContainsString('CURLOPT_SSL_VERIFYPEER, 0', $source);
            $this->assertStringContainsString('CURLOPT_SSL_VERIFYPEER, true', $source);
            $this->assertStringContainsString('CURLOPT_SSL_VERIFYHOST, 2', $source);
        }

        public function test_mgate_pay_rejects_self_signed_gateway_certificate(): void
        {
            // F-TP-25-32 (behavioural): serve the gateway response over TLS
            // with a self-signed certificate on 127.0.0.1. With peer
            // verification really on, pay() must fail closed; a build that
            // disables verification would accept the response and return
            // the pay URL. Source grep above stays as a cheap tripwire.
            $dir = sys_get_temp_dir() . '/mgate-tls-' . bin2hex(random_bytes(4));
            mkdir($dir, 0700, true);
            $cert = $dir . '/cert.pem';
            $key = $dir . '/key.pem';
            exec('openssl req -x509 -newkey rsa:2048 -nodes -keyout ' . escapeshellarg($key)
                . ' -out ' . escapeshellarg($cert) . ' -days 1 -subj /CN=127.0.0.1 -addext subjectAltName=IP:127.0.0.1 2>/dev/null', $o, $rc);
            if ($rc !== 0) {
                $this->markTestSkipped('openssl unavailable for TLS fixture');
            }
            $server = $dir . '/server.php';
            file_put_contents($server, <<<'PHP'
<?php
$ctx = stream_context_create(['ssl' => ['local_cert' => $argv[1], 'local_pk' => $argv[2], 'allow_self_signed' => true, 'verify_peer' => false]]);
$srv = stream_socket_server('ssl://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
if (!$srv) { fwrite(STDERR, $errstr); exit(1); }
file_put_contents($argv[3], (int) explode(':', stream_socket_get_name($srv, false))[1] ?? '');
$conn = @stream_socket_accept($srv, 15);
if ($conn) {
    $req = '';
    while (!str_contains($req, "\r\n\r\n")) { $chunk = fread($conn, 8192); if ($chunk === false || $chunk === '') break; $req .= $chunk; }
    if (preg_match('/Content-Length: (\d+)/i', $req, $m)) { $body = substr($req, strpos($req, "\r\n\r\n") + 4); while (strlen($body) < (int) $m[1]) { $body .= fread($conn, 8192); } }
    $payload = json_encode(['data' => ['trade_no' => 'MG-TLS-1', 'pay_url' => 'https://pay.example.test/mg']]);
    fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($payload) . "\r\nConnection: close\r\n\r\n" . $payload);
    fclose($conn);
}
PHP);
            $portFile = $dir . '/port';
            $proc = proc_open(['php', $server, $cert, $key, $portFile], [['pipe', 'r'], ['file', $dir . '/srv.log', 'a'], ['file', $dir . '/srv.log', 'a']], $pipes);
            $this->assertIsResource($proc);
            $port = 0;
            for ($i = 0; $i < 100 && $port === 0; $i++) {
                if (file_exists($portFile)) { $port = (int) file_get_contents($portFile); }
                if ($port === 0) { usleep(50000); }
            }
            $this->assertGreaterThan(0, $port, 'TLS fixture server did not start: ' . (string) @file_get_contents($dir . '/srv.log'));
            try {
                $plugin = new \Plugin\Mgate\Plugin('MGate');
                $plugin->setConfig([
                    'mgate_url' => 'https://127.0.0.1:' . $port,
                    'mgate_app_id' => 'app-1',
                    'mgate_app_secret' => $this->fixtureSecret('mgate'),
                ]);
                try {
                    $result = $plugin->pay(['trade_no' => 'ORDER-TLS-1', 'total_amount' => 2900, 'notify_url' => 'https://example.test/notify', 'return_url' => 'https://example.test/return']);
                    $this->fail('pay() accepted a self-signed gateway certificate: ' . json_encode($result));
                } catch (ApiException $e) {
                    $this->assertNotSame('', $e->getMessage());
                }
            } finally {
                proc_terminate($proc);
                proc_close($proc);
                array_map('unlink', glob($dir . '/*') ?: []);
                rmdir($dir);
            }
        }

        // ---------- Coinbase (AUD-004 final state, AUD-002 amount) ----------

        private function coinbaseNotify(string $payload): array
        {
            $GLOBALS['__coinbase_headers'] = [
                'X-Cc-Webhook-Signature' => hash_hmac('sha256', $payload, $this->fixtureSecret('cb-webhook')),
            ];
            $this->app->instance('request', Request::create('/notify', 'POST', [], [], [], [], $payload));
            $plugin = new \Plugin\Coinbase\Plugin('Coinbase');
            $plugin->setConfig([
                'coinbase_url' => 'https://api.commerce.coinbase.com/charges',
                'coinbase_api_key' => $this->fixtureSecret('cb-key'),
                'coinbase_webhook_key' => $this->fixtureSecret('cb-webhook'),
            ]);
            try {
                return $plugin->notify([]);
            } finally {
                $GLOBALS['__coinbase_headers'] = [];
            }
        }

        private function coinbasePayload(string $eventType, string $amount = '29.00', string $currency = 'CNY'): string
        {
            return json_encode([
                'event' => [
                    'id' => 'evt-1',
                    'type' => $eventType,
                    'data' => [
                        'id' => 'charge-1',
                        'code' => 'charge-code-1',
                        'metadata' => ['outTradeNo' => 'ORDER20261125003'],
                        'pricing' => ['local' => ['amount' => $amount, 'currency' => $currency]],
                    ],
                ],
            ]);
        }

        public function test_coinbase_non_final_event_does_not_complete(): void
        {
            foreach (['charge:created', 'charge:pending', 'charge:failed', 'charge:delayed'] as $type) {
                try {
                    $this->coinbaseNotify($this->coinbasePayload($type));
                    $this->fail("event {$type} must not be treated as paid");
                } catch (ApiException $e) {
                    $this->assertStringContainsString('not in a final paid state', $e->getMessage());
                }
            }
        }

        public function test_coinbase_confirmed_event_reports_amount(): void
        {
            // FIX-R2-P2-009 (F-G-01-28): this test previously asserted
            // that a charge:confirmed event WITHOUT payment entries
            // reports pricing.local (the amount asked) as paid. That
            // fallback is the audited defect; without confirmed payment
            // evidence the event now fails closed, exactly like
            // charge:resolved. Amount reporting with evidence is covered
            // by test_coinbase_confirmed_sums_confirmed_payments_only.
            try {
                $this->coinbaseNotify($this->coinbasePayload('charge:confirmed'));
                $this->fail('a confirmed event without payments must not complete');
            } catch (ApiException $e) {
                $this->assertStringContainsString('not reconcilable', $e->getMessage());
            }
        }

        private function coinbasePayloadWithPayments(string $eventType, array $payments, string $amount = '29.00'): string
        {
            return json_encode([
                'event' => [
                    'id' => 'evt-1',
                    'type' => $eventType,
                    'data' => [
                        'id' => 'charge-1',
                        'code' => 'charge-code-1',
                        'metadata' => ['outTradeNo' => 'ORDER20261125003'],
                        'pricing' => ['local' => ['amount' => $amount, 'currency' => 'CNY']],
                        'payments' => $payments,
                    ],
                ],
            ]);
        }

        public function test_coinbase_resolved_reports_actually_received_payment_sum(): void
        {
            // FIX-P11 (F-G-01-91/93): a resolved charge that only received
            // 10.00 of the 29.00 charge must report 1000 cents received,
            // not the 2900 pricing.local amount asked.
            $verify = $this->coinbaseNotify($this->coinbasePayloadWithPayments('charge:resolved', [
                ['status' => 'CONFIRMED', 'value' => ['local' => ['amount' => '10.00', 'currency' => 'CNY']]],
            ]));
            $this->assertSame(1000, $verify['paid_amount_cents']);
        }

        public function test_coinbase_resolved_without_payment_evidence_fails_closed(): void
        {
            try {
                $this->coinbaseNotify($this->coinbasePayload('charge:resolved'));
                $this->fail('a resolved event without payments must not complete');
            } catch (ApiException $e) {
                $this->assertStringContainsString('not reconcilable', $e->getMessage());
            }
        }

        public function test_coinbase_confirmed_sums_confirmed_payments_only(): void
        {
            $verify = $this->coinbaseNotify($this->coinbasePayloadWithPayments('charge:confirmed', [
                ['status' => 'CONFIRMED', 'value' => ['local' => ['amount' => '20.00', 'currency' => 'CNY']]],
                ['status' => 'PENDING', 'value' => ['local' => ['amount' => '9.00', 'currency' => 'CNY']]],
            ]));
            $this->assertSame(2000, $verify['paid_amount_cents']);
        }

        public function test_coinbase_foreign_currency_amount_is_not_reconcilable(): void
        {
            try {
                $this->coinbaseNotify($this->coinbasePayload('charge:resolved', '29.00', 'USD'));
                $this->fail('a USD charge must not reconcile against a CNY order');
            } catch (ApiException $e) {
                $this->assertStringContainsString('not reconcilable', $e->getMessage());
            }
        }

        // ---------- BTCPay (AUD-004 settled state, AUD-002 amount) ----------

        private function btcpayNotify(array $invoice): array
        {
            $payload = json_encode(['invoiceId' => 'inv-1', 'type' => 'InvoiceSettled']);
            $GLOBALS['__btcpay_headers'] = [
                'Btcpay-Sig' => 'sha256=' . hash_hmac('sha256', $payload, $this->fixtureSecret('btcpay-webhook')),
            ];
            $GLOBALS['__btcpay_invoice_body'] = json_encode($invoice);
            $this->app->instance('request', Request::create('/notify', 'POST', [], [], [], [], $payload));
            $plugin = new \Plugin\Btcpay\Plugin('BTCPay');
            $plugin->setConfig([
                'btcpay_url' => 'https://btcpay.example.com/',
                'btcpay_storeId' => 'store-1',
                'btcpay_api_key' => $this->fixtureSecret('btcpay-key'),
                'btcpay_webhook_key' => $this->fixtureSecret('btcpay-webhook'),
            ]);
            try {
                return $plugin->notify([]);
            } finally {
                $GLOBALS['__btcpay_headers'] = [];
                $GLOBALS['__btcpay_invoice_body'] = false;
                $GLOBALS['__btcpay_payment_methods_body'] = null;
            }
        }

        public function test_btcpay_unsettled_invoice_does_not_complete(): void
        {
            foreach (['New', 'Processing', 'Expired', 'Invalid'] as $status) {
                try {
                    $this->btcpayNotify([
                        'status' => $status,
                        'amount' => '29.00',
                        'currency' => 'CNY',
                        'metadata' => ['orderId' => 'ORDER20261125004'],
                    ]);
                    $this->fail("invoice status {$status} must not complete an order");
                } catch (ApiException $e) {
                    $this->assertStringContainsString('not settled', $e->getMessage());
                }
            }
        }

        public function test_btcpay_settled_invoice_reports_amount(): void
        {
            $verify = $this->btcpayNotify([
                'status' => 'Settled',
                'amount' => '29.00',
                'currency' => 'CNY',
                'metadata' => ['orderId' => 'ORDER20261125004'],
            ]);
            $this->assertSame('ORDER20261125004', $verify['trade_no']);
            $this->assertSame(2900, $verify['paid_amount_cents']);
            // F-TP-25-33: the outbound fetch must target the notified
            // invoice id under the configured store. (F-G-01-15 added a
            // second fetch to the payment-methods endpoint, so the pin
            // reads the recorded INVOICE fetch URL, not the last one.)
            $this->assertSame(
                'https://btcpay.example.com/api/v1/stores/store-1/invoices/inv-1',
                $GLOBALS['__btcpay_invoice_url'] ?? null
            );
        }

        // F-G-01-15 (wave7-t2a2-009): the reported amount is the RECEIVED
        // crypto converted at the BTCPay-reported invoice rate - not the
        // invoiced amount - and both values are reported together.
        public function test_btcpay_reports_received_crypto_converted_at_invoice_rate(): void
        {
            $GLOBALS['__btcpay_payment_methods_body'] = json_encode([[
                'paymentMethod' => 'BTC', 'currency' => 'BTC',
                'rate' => '30000', 'totalPaid' => '0.001', 'paymentMethodPaid' => '0.001',
            ]]);
            $verify = $this->btcpayNotify([
                'status' => 'Settled',
                'amount' => '29.00',
                'currency' => 'CNY',
                'metadata' => ['orderId' => 'ORDER20261125004'],
            ]);
            // 0.001 BTC x 30000 CNY/BTC = 30.00 CNY received (overpaid
            // versus the 29.00 invoice): the converted RECEIVED amount is
            // reported, not the invoice amount.
            $this->assertSame(3000, $verify['paid_amount_cents']);
            $this->assertSame(2900, $verify['invoice_amount_cents']);
            $this->assertSame('0.001', $verify['crypto_payments'][0]['amount']);
            $this->assertSame('BTC', $verify['crypto_payments'][0]['currency']);
            $this->assertSame('30000', $verify['crypto_payments'][0]['rate']);
            $this->assertFalse($verify['payment_partial']);
        }

        public function test_btcpay_partial_payment_is_flagged_and_reports_converted_amount(): void
        {
            $GLOBALS['__btcpay_payment_methods_body'] = json_encode([[
                'paymentMethod' => 'BTC', 'currency' => 'BTC',
                'rate' => '29000', 'totalPaid' => '0.0005', 'paymentMethodPaid' => '0.0005',
            ]]);
            $verify = $this->btcpayNotify([
                'status' => 'Settled',
                'amount' => '29.00',
                'currency' => 'CNY',
                'metadata' => ['orderId' => 'ORDER20261125004'],
            ]);
            // 0.0005 BTC x 29000 = 14.50 CNY < 29.00 invoiced: partial.
            // The reported amount cannot reconcile against the order, so
            // OrderService will not auto-settle it (manual confirmation).
            $this->assertSame(1450, $verify['paid_amount_cents']);
            $this->assertTrue($verify['payment_partial']);
        }

        public function test_btcpay_missing_payment_methods_fails_closed(): void
        {
            $GLOBALS['__btcpay_payment_methods_body'] = json_encode([]);
            try {
                $this->btcpayNotify([
                    'status' => 'Settled',
                    'amount' => '29.00',
                    'currency' => 'CNY',
                    'metadata' => ['orderId' => 'ORDER20261125004'],
                ]);
                $this->fail('missing payment-methods evidence must not complete an order');
            } catch (ApiException $e) {
                $this->assertStringContainsString('payment methods', $e->getMessage());
            }
        }

        // ---------- CoinPayments (AUD-002 amount when denominated in CNY) ----------

        private function coinPaymentsNotify(array $params): array|string
        {
            // DA-14 secret source x FIX-R2-P2-009 (F-G-01-20): the HMAC
            // is computed over the raw POST body exactly as sent
            // (original field order), with the per-instance generated
            // IPN secret; the body is bound as the request content,
            // mirroring production verification.
            $request = http_build_query($params);
            $GLOBALS['__coinpayments_headers'] = [
                'Hmac' => hash_hmac('sha512', $request, $this->fixtureSecret('cp-ipn')),
            ];
            $this->app->instance('request', Request::create('/notify', 'POST', [], [], [], [], $request));
            $plugin = new \Plugin\CoinPayments\Plugin('CoinPayments');
            $plugin->setConfig([
                'coinpayments_merchant_id' => 'merchant-1',
                'coinpayments_ipn_secret' => $this->fixtureSecret('cp-ipn'),
                'coinpayments_currency' => 'CNY',
            ]);
            try {
                return $plugin->notify($params);
            } finally {
                $GLOBALS['__coinpayments_headers'] = [];
            }
        }

        public function test_coinpayments_completed_ipn_reports_cny_amount(): void
        {
            $verify = $this->coinPaymentsNotify([
                'merchant' => 'merchant-1',
                'item_number' => 'ORDER20261125005',
                'txn_id' => 'CP-TX-1',
                'status' => '100',
                'currency1' => 'CNY',
                'amount1' => '29.00',
            ]);
            $this->assertIsArray($verify);
            $this->assertSame(2900, $verify['paid_amount_cents']);
            $this->assertSame('CNY', $verify['paid_currency']);
        }

        public function test_coinpayments_crypto_amount_is_not_misreported(): void
        {
            // SB-MONEY-003 supersedes the AUD-era expectation: a success
            // IPN whose amount cannot be reconciled to the CNY order
            // total must fail closed, not complete the order with the
            // paid fields silently omitted.
            // F-TP-25-34: pin the rejection REASON, not just the class —
            // any other ApiException (HMAC, merchant, timeout) must fail.
            try {
                $this->coinPaymentsNotify([
                    'merchant' => 'merchant-1',
                    'item_number' => 'ORDER20261125005',
                    'txn_id' => 'CP-TX-1',
                    'status' => '100',
                    'currency1' => 'USDT',
                    'amount1' => '4.10',
                ]);
                $this->fail('crypto-denominated IPN must fail closed');
            } catch (ApiException $e) {
                $this->assertStringContainsString('cannot be reconciled', $e->getMessage());
            }
        }

        public function test_coinpayments_success_without_amount_fails_closed(): void
        {
            try {
                $this->coinPaymentsNotify([
                    'merchant' => 'merchant-1',
                    'item_number' => 'ORDER20261125005',
                    'txn_id' => 'CP-TX-1',
                    'status' => '100',
                    'currency1' => 'CNY',
                    // amount1 missing entirely: nothing verifiable to report.
                ]);
                $this->fail('IPN without an amount must fail closed');
            } catch (ApiException $e) {
                $this->assertStringContainsString('cannot be reconciled', $e->getMessage());
            }
        }
    }
}

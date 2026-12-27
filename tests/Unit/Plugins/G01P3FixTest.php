<?php

namespace Tests\Unit\Plugins;

use App\Exceptions\ApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Plugin\AlipayF2f\library\AlipayF2F;
use Tests\TestCase;

require_once __DIR__ . '/../../../plugins-core/AlipayF2f/library/AlipayF2F.php';
require_once __DIR__ . '/../../../plugins-core/AlipayF2f/Plugin.php';
require_once __DIR__ . '/../../../plugins-core/CoinPayments/Plugin.php';
require_once __DIR__ . '/../../../plugins-core/Epay/Plugin.php';
require_once __DIR__ . '/../../../plugins-core/Mgate/Plugin.php';
require_once __DIR__ . '/../../../plugins-core/Telegram/Plugin.php';

/**
 * R2-P3-011 (G-01 P3 cluster) plugin hardening:
 *  F-G-01-03/05 AlipayF2f notify input guards / generic pay() error
 *  F-G-01-06/07/09/12 AlipayF2F verify+send robustness
 *  F-G-01-08 AlipayF2F send() leaves the GET query string (POST form)
 *  F-G-01-22/23/24 CoinPayments IPN guards + success_url
 *  F-G-01-36 Epay money two-decimal formatting
 *  F-G-01-41 Mgate pay() requires pay_url
 *  F-G-01-46/48 Telegram Throwable fallback + token format gate
 *
 * Header helpers (getallheaders) do not exist under the CLI SAPI;
 * following PaymentP4FixTest's precedent they are defined lazily at
 * runtime only when no other test file already provided a double,
 * and both read the same globals PaymentClosureTest uses.
 */
class G01P3FixTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!function_exists('Plugin\\CoinPayments\\getallheaders')) {
            eval('namespace Plugin\\CoinPayments; function getallheaders(): array { return $GLOBALS["__coinpayments_headers"] ?? []; }');
        }
        if (!function_exists('Plugin\\Btcpay\\getallheaders')) {
            eval('namespace Plugin\\Btcpay; function getallheaders(): array { return $GLOBALS["__btcpay_headers"] ?? []; }');
        }
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__coinpayments_headers'], $GLOBALS['__btcpay_headers']);
        parent::tearDown();
    }

    // ---------------- helpers ----------------

    /** @return array{0:string,1:string} [private PEM, public key base64 body] */
    private function rsaKeypair(): array
    {
        $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($res, $priv);
        $pub = openssl_pkey_get_details($res)['key'];
        $body = preg_replace('/-----(BEGIN|END) PUBLIC KEY-----|\s+/', '', $pub);
        return [$priv, $body];
    }

    private function alipayPlugin(string $appId, string $merchantPrivBody, string $platformPubBody): \Plugin\AlipayF2f\Plugin
    {
        $plugin = new \Plugin\AlipayF2f\Plugin('AlipayF2F');
        $plugin->setConfig([
            'app_id' => $appId,
            'private_key' => $merchantPrivBody,
            'public_key' => $platformPubBody,
            'product_name' => 'Test Product',
        ]);
        return $plugin;
    }

    // ---------------- AlipayF2F library ----------------

    public function test_alipay_verify_without_sign_fails_closed(): void
    {
        $gateway = new AlipayF2F();
        $gateway->setAlipayPublicKey('whatever');
        $this->assertFalse($gateway->verify(['out_trade_no' => 'T-1']));
    }

    public function test_alipay_verify_with_invalid_public_key_returns_false_not_type_error(): void
    {
        $gateway = new AlipayF2F();
        $gateway->setAlipayPublicKey('');
        $data = ['out_trade_no' => 'T-1', 'sign' => base64_encode('sig')];
        $this->assertFalse($gateway->verify($data));
    }

    public function test_alipay_verify_accepts_signature_computed_without_empty_fields(): void
    {
        [$platformPriv, $platformPub] = $this->rsaKeypair();
        $gateway = new AlipayF2F();
        $gateway->setAlipayPublicKey($platformPub);
        // Alipay's canonical string excludes empty-valued parameters;
        // the signer therefore signed without the empty 'memo' field.
        $signed = 'out_trade_no=T-1&total_amount=1.00';
        openssl_sign($signed, $sig, $platformPriv, OPENSSL_ALGO_SHA256);
        $data = [
            'out_trade_no' => 'T-1',
            'total_amount' => '1.00',
            'memo' => '',
            'sign_type' => 'RSA2',
            'sign' => base64_encode($sig),
        ];
        $this->assertTrue($gateway->verify($data));
    }

    public function test_alipay_send_posts_form_and_tolerates_missing_sub_msg(): void
    {
        [$merchantPem, ] = $this->rsaKeypair();
        [$platformPriv, $platformPub] = $this->rsaKeypair();
        $merchantPrivBody = preg_replace('/-----(BEGIN|END)( RSA)? PRIVATE KEY-----|\s+/', '', $merchantPem);

        $node = ['code' => '40004', 'msg' => 'Business Failed', 'out_trade_no' => 'T-9'];
        $nodeJson = json_encode($node);
        openssl_sign($nodeJson, $sig, $platformPriv, OPENSSL_ALGO_SHA256);
        $body = '{"alipay_trade_precreate_response":' . $nodeJson . ',"sign":"' . base64_encode($sig) . '"}';
        Http::fake(['*openapi.alipay.com*' => Http::response($body, 200)]);

        $gateway = new AlipayF2F();
        $gateway->setAppId('app-1');
        $gateway->setPrivateKey($merchantPrivBody);
        $gateway->setAlipayPublicKey($platformPub);
        $gateway->setMethod('alipay.trade.precreate');
        $gateway->setBizContent(['out_trade_no' => 'T-9', 'total_amount' => '1.00']);

        try {
            $gateway->send();
            $this->fail('a Business Failed gateway response must throw');
        } catch (\Exception $e) {
            // F-G-01-09: message falls back to msg when sub_msg is absent.
            $this->assertSame('Business Failed', $e->getMessage());
        }
        // F-G-01-08: signed parameters travel in the POST form body.
        Http::assertSent(function ($request) {
            return $request->method() === 'POST'
                && !str_contains($request->url(), 'sign=');
        });
    }

    // ---------------- AlipayF2f plugin ----------------

    public function test_alipay_notify_with_empty_params_returns_false(): void
    {
        [$merchantPem, ] = $this->rsaKeypair();
        [, $platformPub] = $this->rsaKeypair();
        $merchantPrivBody = preg_replace('/-----(BEGIN|END)( RSA)? PRIVATE KEY-----|\s+/', '', $merchantPem);
        $plugin = $this->alipayPlugin('app-1', $merchantPrivBody, $platformPub);
        $this->assertFalse($plugin->notify([]));
        $this->assertFalse($plugin->notify(['trade_status' => 'TRADE_SUCCESS']));
    }

    public function test_alipay_notify_accepts_valid_signed_callback(): void
    {
        [$merchantPem, ] = $this->rsaKeypair();
        [$platformPriv, $platformPub] = $this->rsaKeypair();
        $merchantPrivBody = preg_replace('/-----(BEGIN|END)( RSA)? PRIVATE KEY-----|\s+/', '', $merchantPem);
        $plugin = $this->alipayPlugin('app-1', $merchantPrivBody, $platformPub);

        $params = [
            'app_id' => 'app-1',
            'out_trade_no' => 'ORDER-1',
            'trade_no' => 'ALI-TX-1',
            'trade_status' => 'TRADE_SUCCESS',
            'total_amount' => '1.00',
        ];
        $signData = $params;
        ksort($signData);
        $canonical = implode('&', array_map(fn ($k, $v) => $k . '=' . $v, array_keys($signData), $signData));
        openssl_sign($canonical, $sig, $platformPriv, OPENSSL_ALGO_SHA256);
        $params['sign_type'] = 'RSA2';
        $params['sign'] = base64_encode($sig);

        $result = $plugin->notify($params);
        $this->assertIsArray($result);
        $this->assertSame('ORDER-1', $result['trade_no']);
        $this->assertSame(100, $result['paid_amount_cents']);
    }

    public function test_alipay_pay_failure_is_generic_and_does_not_leak_gateway_detail(): void
    {
        $plugin = $this->alipayPlugin('app-1', 'not-a-valid-key', 'whatever');
        try {
            $plugin->pay(['notify_url' => 'https://example.test/notify', 'trade_no' => 'T-1', 'total_amount' => 100]);
            $this->fail('pay() with an invalid private key must fail');
        } catch (ApiException $e) {
            $this->assertSame('支付宝支付请求失败，请稍后重试', $e->getMessage());
        }
    }

    // ---------------- CoinPayments ----------------

    private function coinpaymentsPlugin(): \Plugin\CoinPayments\Plugin
    {
        $plugin = new \Plugin\CoinPayments\Plugin('CoinPayments');
        $plugin->setConfig([
            'coinpayments_merchant_id' => 'merchant-1',
            'coinpayments_ipn_secret' => 'ipn-secret',
            'coinpayments_currency' => 'CNY',
        ]);
        return $plugin;
    }

    private function coinpaymentsSigned(array $params, array $omitFromSign = []): array
    {
        // DA-14 combination form (009 raw-body HMAC + request
        // rebinding), same construction PaymentClosureTest pins:
        // CoinPayments signs the RAW POST body byte for byte in the
        // sender's original field order — no ksort, no re-serialize —
        // and production verifies against request()->getContent(),
        // so the signed body is bound as the current request content.
        $request = http_build_query($params);
        $GLOBALS['__coinpayments_headers'] = ['Hmac' => hash_hmac('sha512', $request, 'ipn-secret')];
        $this->app->instance('request', Request::create('/notify', 'POST', [], [], [], [], $request));
        return $params;
    }

    public function test_coinpayments_pay_success_url_is_the_full_return_url(): void
    {
        $result = $this->coinpaymentsPlugin()->pay([
            'trade_no' => 'T-1',
            'total_amount' => 2900,
            'return_url' => 'https://shop.example.test/order/return?trade_no=T-1',
            'notify_url' => 'https://shop.example.test/notify',
        ]);
        parse_str((string) parse_url($result['data'], PHP_URL_QUERY), $query);
        $this->assertSame('https://shop.example.test/order/return?trade_no=T-1', $query['success_url']);
    }

    public function test_coinpayments_notify_without_status_is_rejected_not_pending(): void
    {
        $params = $this->coinpaymentsSigned(['merchant' => 'merchant-1']);
        try {
            $this->coinpaymentsPlugin()->notify($params);
            $this->fail('a status-less IPN must be rejected');
        } catch (ApiException $e) {
            $this->assertSame('IPN status missing', $e->getMessage());
        }
    }

    public function test_coinpayments_notify_success_without_txn_id_fails_closed(): void
    {
        $params = $this->coinpaymentsSigned([
            'merchant' => 'merchant-1',
            'status' => '100',
            'currency1' => 'CNY',
            'amount1' => '29.00',
            'item_number' => 'ORDER-9',
        ]);
        try {
            $this->coinpaymentsPlugin()->notify($params);
            $this->fail('a success IPN without txn_id must fail closed');
        } catch (ApiException $e) {
            $this->assertSame('IPN order reference missing', $e->getMessage());
        }
    }

    public function test_coinpayments_notify_valid_success_still_completes(): void
    {
        $params = $this->coinpaymentsSigned([
            'merchant' => 'merchant-1',
            'status' => '100',
            'currency1' => 'CNY',
            'amount1' => '29.00',
            'item_number' => 'ORDER-9',
            'txn_id' => 'CP-TX-9',
        ]);
        $result = $this->coinpaymentsPlugin()->notify($params);
        $this->assertIsArray($result);
        $this->assertSame(2900, $result['paid_amount_cents']);
        $this->assertSame('CP-TX-9', $result['callback_no']);
    }

    // ---------------- Epay ----------------

    public function test_epay_pay_formats_money_with_two_decimals(): void
    {
        $plugin = new \Plugin\Epay\Plugin('EPay');
        $plugin->setConfig(['pid' => '1001', 'key' => 'epay-secret', 'url' => 'https://pay.example.com', 'type' => 'alipay']);
        $result = $plugin->pay([
            'total_amount' => 2950,
            'trade_no' => 'ORDER-EP-1',
            'notify_url' => 'https://example.test/notify',
            'return_url' => 'https://example.test/return',
        ]);
        parse_str((string) parse_url($result['data'], PHP_URL_QUERY), $query);
        $this->assertSame('29.50', $query['money']);
        // The signature must be computed over the formatted value that
        // is actually sent, so the gateway verifies the same string.
        $signParams = $query;
        unset($signParams['sign'], $signParams['sign_type']);
        ksort($signParams);
        $expected = md5(stripslashes(urldecode(http_build_query($signParams))) . 'epay-secret');
        $this->assertSame($expected, $query['sign']);
    }

    // ---------------- Mgate (local stub gateway) ----------------

    private $mgateServer = null;
    private string $mgateDocroot = '';

    private function startMgateStub(): string
    {
        $this->mgateDocroot = sys_get_temp_dir() . '/mgate-stub-' . getmypid();
        @mkdir($this->mgateDocroot, 0777, true);
        file_put_contents($this->mgateDocroot . '/router.php', <<<'PHP'
<?php
header('Content-Type: application/json');
$tradeNo = $_POST['out_trade_no'] ?? '';
if ($tradeNo === 'NOPAYURL') {
    echo json_encode(['data' => ['trade_no' => 'MT-1']]);
} else {
    echo json_encode(['data' => ['trade_no' => 'MT-1', 'pay_url' => 'https://pay.example.test/checkout']]);
}
PHP);
        $this->mgateServer = proc_open(
            ['php', '-S', '127.0.0.1:18117', '-t', $this->mgateDocroot, $this->mgateDocroot . '/router.php'],
            [['pipe', 'r'], ['file', '/dev/null', 'a'], ['file', '/dev/null', 'a']],
            $pipes
        );
        // Wait until the stub answers.
        for ($i = 0; $i < 50; $i++) {
            $ctx = stream_context_create(['http' => ['timeout' => 1]]);
            if (@file_get_contents('http://127.0.0.1:18117/', false, $ctx) !== false) {
                break;
            }
            usleep(100000);
        }
        return 'http://127.0.0.1:18117';
    }

    private function stopMgateStub(): void
    {
        if (is_resource($this->mgateServer)) {
            proc_terminate($this->mgateServer);
            proc_close($this->mgateServer);
            $this->mgateServer = null;
        }
        if ($this->mgateDocroot !== '' && is_dir($this->mgateDocroot)) {
            @unlink($this->mgateDocroot . '/router.php');
            @rmdir($this->mgateDocroot);
        }
    }

    private function mgatePlugin(string $url): \Plugin\Mgate\Plugin
    {
        $plugin = new \Plugin\Mgate\Plugin('MGate');
        $plugin->setConfig([
            'mgate_url' => $url,
            'mgate_app_id' => 'app-1',
            'mgate_app_secret' => 'mgate-secret',
            'mgate_source_currency' => 'CNY',
        ]);
        return $plugin;
    }

    public function test_mgate_pay_without_pay_url_fails_with_clear_error(): void
    {
        $url = $this->startMgateStub();
        try {
            $result = $this->mgatePlugin($url)->pay([
                'trade_no' => 'NOPAYURL',
                'total_amount' => 2900,
                'notify_url' => 'https://example.test/notify',
                'return_url' => 'https://example.test/return',
            ]);
            $this->fail('a gateway response without pay_url must not be returned as a payment target');
        } catch (ApiException $e) {
            $this->assertSame('接口请求失败', $e->getMessage());
        } finally {
            $this->stopMgateStub();
        }
    }

    public function test_mgate_pay_with_pay_url_still_works(): void
    {
        $url = $this->startMgateStub();
        try {
            $result = $this->mgatePlugin($url)->pay([
                'trade_no' => 'ORDER-MG-1',
                'total_amount' => 2900,
                'notify_url' => 'https://example.test/notify',
                'return_url' => 'https://example.test/return',
            ]);
            $this->assertSame('https://pay.example.test/checkout', $result['data']);
        } finally {
            $this->stopMgateStub();
        }
    }

    // ---------------- Telegram ----------------

    public function test_telegram_extract_token_rejects_arbitrary_links(): void
    {
        $plugin = new \Plugin\Telegram\Plugin('Telegram');
        $method = new \ReflectionMethod($plugin, 'extractTokenFromUrl');
        $method->setAccessible(true);
        $token = str_repeat('a', 32);
        $this->assertSame($token, $method->invoke($plugin, 'https://example.test/s/' . $token));
        $this->assertSame($token, $method->invoke($plugin, 'https://example.test/subscribe?token=' . $token));
        $this->assertNull($method->invoke($plugin, 'https://evil.example.test/blog/my-weekend-post'));
        $this->assertNull($method->invoke($plugin, 'https://evil.example.test/some/random/path'));
    }

    public function test_telegram_handle_message_swallows_error_from_handler(): void
    {
        $plugin = new \Plugin\Telegram\Plugin('Telegram');
        $service = $this->createMock(\App\Services\TelegramService::class);
        $service->expects($this->once())->method('sendMessage');
        $prop = new \ReflectionProperty(\Plugin\Telegram\Plugin::class, 'telegramService');
        $prop->setAccessible(true);
        $prop->setValue($plugin, $service);
        $plugin->registerTelegramCommand('/boom', function ($msg) {
            throw new \TypeError('simulated malformed message');
        });
        $msg = (object) [
            'message_type' => 'message',
            'command' => '/boom',
            'chat_id' => 4242,
            'is_private' => true,
        ];
        $this->assertTrue($plugin->handleMessage(false, [$msg]));
    }
}

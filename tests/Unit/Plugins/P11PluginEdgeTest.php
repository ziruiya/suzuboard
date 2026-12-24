<?php

namespace Tests\Unit\Plugins;

use Illuminate\Support\Facades\Http;
use Plugin\AlipayF2f\library\AlipayF2F;
use Plugin\Epay\Plugin as EpayPlugin;
use Tests\TestCase;

require_once __DIR__ . '/../../../plugins-core/Epay/Plugin.php';
require_once __DIR__ . '/../../../plugins-core/AlipayF2f/library/AlipayF2F.php';

/**
 * FIX-P11 plugin edges:
 *  - F-G-01-105 Epay queryOrder must not send the merchant key over http.
 *  - F-G-01-23  AlipayF2F send() verifies the gateway response signature
 *               when the platform public key is configured.
 */
class P11PluginEdgeTest extends TestCase
{
    private function epayPlugin(string $url): EpayPlugin
    {
        $plugin = new EpayPlugin('EPay');
        $plugin->setConfig(['url' => $url, 'pid' => '1001', 'key' => 'test-epay-key-' . bin2hex(random_bytes(6))]);
        return $plugin;
    }

    public function test_epay_query_order_refuses_plain_http_gateway(): void
    {
        Http::fake(['*' => Http::response(['code' => 1], 200)]);
        $this->assertNull($this->epayPlugin('http://pay.example.com')->queryOrder('T-1'));
        Http::assertNothingSent();
    }

    public function test_epay_query_order_uses_https_gateway(): void
    {
        Http::fake(['*' => Http::response(['code' => 1, 'status' => 1], 200)]);
        $result = $this->epayPlugin('https://pay.example.com')->queryOrder('T-1');
        $this->assertSame(1, $result['code']);
        Http::assertSentCount(1);
    }

    /** @return array{0:string,1:string,2:string} [merchant priv PEM, platform priv PEM, platform pub base64 body] */
    private function alipayKeys(): array
    {
        $mk = function () {
            $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($res, $priv);
            $pub = openssl_pkey_get_details($res)['key'];
            $body = preg_replace('/-----(BEGIN|END) PUBLIC KEY-----|\s+/', '', $pub);
            return [$priv, $body];
        };
        [$merchantPem] = $mk();
        [$platformPriv, $platformPubBody] = $mk();
        // buildSign() expects the single-line base64 body format.
        $merchantPriv = preg_replace('/-----(BEGIN|END)( RSA)? PRIVATE KEY-----|\s+/', '', $merchantPem);
        return [$merchantPriv, $platformPriv, $platformPubBody];
    }

    private function alipayGateway(string $merchantPriv, string $platformPriv, string $platformPubBody, bool $tamper): AlipayF2F
    {
        $node = ['code' => '10000', 'msg' => 'Success', 'qr_code' => 'https://qr.alipay.com/abc', 'out_trade_no' => 'T-9'];
        $nodeJson = json_encode($node);
        openssl_sign($nodeJson, $sig, $platformPriv, OPENSSL_ALGO_SHA256);
        if ($tamper) {
            $node['qr_code'] = 'https://evil.example.com/qr';
            $nodeJson = json_encode($node);
        }
        $body = '{"alipay_trade_precreate_response":' . $nodeJson . ',"sign":"' . base64_encode($sig) . '"}';
        Http::fake(['*openapi.alipay.com*' => Http::response($body, 200)]);

        $gateway = new AlipayF2F();
        $gateway->setAppId('app-1');
        $gateway->setPrivateKey($merchantPriv);
        $gateway->setAlipayPublicKey($platformPubBody);
        $gateway->setMethod('alipay.trade.precreate');
        $gateway->setBizContent(['out_trade_no' => 'T-9', 'total_amount' => '1.00']);
        return $gateway;
    }

    public function test_alipay_send_accepts_correctly_signed_response(): void
    {
        [$mPriv, $pPriv, $pPub] = $this->alipayKeys();
        $gateway = $this->alipayGateway($mPriv, $pPriv, $pPub, false);
        $gateway->send();
        $this->assertSame('https://qr.alipay.com/abc', $gateway->getQrCodeUrl());
    }

    public function test_alipay_send_rejects_unsigned_response_when_public_key_configured(): void
    {
        [$mPriv, $pPriv, $pPub] = $this->alipayKeys();
        $node = ['code' => '10000', 'msg' => 'Success', 'qr_code' => 'https://qr.alipay.com/abc', 'out_trade_no' => 'T-9'];
        $body = '{"alipay_trade_precreate_response":' . json_encode($node) . '}';
        Http::fake(['*openapi.alipay.com*' => Http::response($body, 200)]);
        $gateway = new AlipayF2F();
        $gateway->setAppId('app-1');
        $gateway->setPrivateKey($mPriv);
        $gateway->setAlipayPublicKey($pPub);
        $gateway->setMethod('alipay.trade.precreate');
        $gateway->setBizContent(['out_trade_no' => 'T-9', 'total_amount' => '1.00']);
        try {
            $gateway->send();
            $this->fail('unsigned gateway response must be rejected');
        } catch (\Exception $e) {
            $this->assertStringContainsString('支付宝响应验签失败', $e->getMessage());
        }
        // F-TP-25-29: rejection must leave no usable QR code behind.
        $this->assertEmpty($gateway->getResponse()['qr_code'] ?? null, 'rejected response must not populate the QR code URL');
    }

    public function test_alipay_send_rejects_tampered_response(): void
    {
        [$mPriv, $pPriv, $pPub] = $this->alipayKeys();
        $gateway = $this->alipayGateway($mPriv, $pPriv, $pPub, true);
        try {
            $gateway->send();
            $this->fail('tampered gateway response must be rejected');
        } catch (\Exception $e) {
            $this->assertStringContainsString('支付宝响应验签失败', $e->getMessage());
        }
        $this->assertEmpty($gateway->getResponse()['qr_code'] ?? null, 'tampered response must not populate the QR code URL');
    }
}

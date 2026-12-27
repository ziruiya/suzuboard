<?php

namespace Tests\Feature\Payment;

use App\Models\{Order, Payment, Plugin};
use App\Services\Payment\{PaymentEvents, PaymentVerdict};
use App\Services\PaymentService;
use App\Services\Plugin\PluginManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * R3 (F12) hard item: positive end-to-end proof for a REAL CoinPayments
 * IPN construction — raw POST body signed with the gateway's IPN secret
 * (DA-14 combination form: DA-14 secret source + 009 raw-body HMAC +
 * request rebinding), driven at the production notify path.
 *
 * What "positive" means for this plugin, precisely: the signature is
 * ACCEPTED (no HMAC rejection) and the callback walks the designed
 * verification path. CoinPayments declares no independent query-back
 * verification (AbstractPlugin default), so the guest endpoint stops
 * it at the fail-closed NO_INDEPENDENT_VERIFICATION gate — by design
 * a callback alone never grants entitlement for such a gateway (the
 * same gate PaymentGovernanceTest pins for unverified plugins). The
 * assertions below distinguish that designed stop from a signature
 * rejection: a bad HMAC lands on REJECTED_SIGNATURE / 422, a good one
 * lands on NO_INDEPENDENT_VERIFICATION with the plugin's verified
 * payload returned at the service layer.
 */
class CoinPaymentsIpnPositiveProofTest extends TestCase
{
    use RefreshDatabase, PaymentFixtures;

    private const IPN_SECRET = 'cp-proof-secret';

    protected function setUp(): void
    {
        parent::setUp();
        if (!function_exists('Plugin\\CoinPayments\\getallheaders')) {
            eval('namespace Plugin\\CoinPayments; function getallheaders(): array { return $GLOBALS["__coinpayments_headers"] ?? []; }');
        }
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__coinpayments_headers']);
        parent::tearDown();
    }

    private function makeCoinPaymentsGateway(): Payment
    {
        Plugin::forceCreate([
            'name' => 'CoinPayments', 'code' => 'coinpayments', 'version' => '1.0.0',
            'is_enabled' => true, 'type' => Plugin::TYPE_PAYMENT,
        ]);
        $manager = app(PluginManager::class);
        $initialized = new \ReflectionProperty($manager, 'pluginsInitialized');
        $initialized->setAccessible(true);
        $initialized->setValue($manager, false);
        $manager->initializeEnabledPlugins();

        return Payment::forceCreate([
            'uuid' => 'cpproofuuid000000000000000001',
            'payment' => 'CoinPayments',
            'name' => 'CoinPayments proof gateway',
            'enable' => 1,
            'config' => json_encode([
                'coinpayments_merchant_id' => 'merchant-1',
                'coinpayments_ipn_secret' => self::IPN_SECRET,
                'coinpayments_currency' => 'CNY',
            ]),
            'created_at' => time(), 'updated_at' => time(),
        ]);
    }

    /** @return array{0: string, 1: string} [raw body, hmac hex] */
    private function signedIpn(array $params): array
    {
        $body = http_build_query($params);
        return [$body, hash_hmac('sha512', $body, self::IPN_SECRET)];
    }

    public function test_real_coinpayments_ipn_is_accepted_and_walks_the_verification_path(): void
    {
        $gateway = $this->makeCoinPaymentsGateway();
        $order = $this->makeOrder($this->makeUser(), $this->makePlan(), [
            'payment_id' => $gateway->id, 'total_amount' => 2900, 'handling_amount' => 0,
        ]);
        $params = [
            'merchant' => 'merchant-1',
            'item_number' => $order->trade_no,
            'txn_id' => 'CP-PROOF-1',
            'status' => '100',
            'currency1' => 'CNY',
            'amount1' => '29.00',
        ];
        [$body, $hmac] = $this->signedIpn($params);
        $GLOBALS['__coinpayments_headers'] = ['Hmac' => $hmac];

        // Service layer: the plugin verifier accepts the construction
        // and returns the verified paid payload.
        $this->app->instance('request', Request::create('/notify', 'POST', [], [], [], [], $body));
        $verify = (new PaymentService('CoinPayments', $gateway->id))->notify($params);
        $this->assertIsArray($verify);
        $this->assertSame($order->trade_no, $verify['trade_no']);
        $this->assertSame('CP-PROOF-1', $verify['callback_no']);
        $this->assertSame(2900, $verify['paid_amount_cents']);
        $this->assertSame('CNY', $verify['paid_currency']);

        // Negative control: the same params signed over a DIFFERENT
        // body must be rejected as an HMAC mismatch (proves the
        // acceptance above is the signature working, not a bypass).
        $this->app->instance('request', Request::create('/notify', 'POST', [], [], [], [], $body . '&tampered=1'));
        try {
            (new PaymentService('CoinPayments', $gateway->id))->notify($params);
            $this->fail('a body that differs from the signed bytes must be rejected');
        } catch (\App\Exceptions\ApiException $e) {
            $this->assertSame('HMAC signature does not match', $e->getMessage());
        }

        // HTTP layer: the real guest endpoint accepts the signature
        // (no 422 verify error, no REJECTED_SIGNATURE event) and stops
        // the callback at the designed independent-verification gate;
        // the order is NOT completed on callback evidence alone.
        $this->app->instance('request', request());
        // The production SAPI populates the parsed params from the
        // very bytes of the raw body; the test call passes both, from
        // the same signed byte string.
        $response = $this->call('POST', "/api/v1/guest/payment/notify/CoinPayments/{$gateway->uuid}",
            $params, [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], $body);
        $response->assertStatus(400);
        $this->assertStringContainsString('Independent verification unavailable', $response->getContent());
        $this->assertDatabaseHas(PaymentEvents::TABLE, [
            'verdict' => 'NO_INDEPENDENT_VERIFICATION', 'provider_id' => $gateway->id,
        ]);
        $this->assertSame(0, DB::table(PaymentEvents::TABLE)
            ->where('verdict', PaymentVerdict::REJECTED_SIGNATURE->value)->count());
        $this->assertSame(Order::STATUS_PENDING, (int) $order->fresh()->status);
    }
}

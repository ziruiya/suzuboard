<?php

namespace Tests\Feature\Payment;

use App\Models\{Order, OrderPaymentAttempt, Payment, User};
use App\Services\PaymentService;
use App\Services\Payment\{PaymentSource, VerifiedPaymentFact};
use App\Services\Plugin\PluginManager;
use App\Services\TelegramService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

abstract class VerificationCase extends TestCase
{
    use RefreshDatabase, PaymentFixtures { PaymentFixtures::setUp as setUpFixtures; }

    protected Order $order;
    protected Payment $payment;
    protected User $buyer;
    protected array $reply = [];
    protected ?int $httpError = null;
    protected array $alerts = [];
    protected array $levels = [];
    protected ?int $expectedAlertCount = null;

    /**
     * F-TP-14-31: the base Telegram mock records every alert in
     * $this->alerts; a test that knows its expected alert count pins it
     * with expectAlertCount() and tearDown enforces it, so a missing or
     * duplicated payment alert cannot pass silently in those tests.
     */
    protected function expectAlertCount(int $count): void
    {
        $this->expectedAlertCount = $count;
    }

    protected function tearDown(): void
    {
        if ($this->expectedAlertCount !== null) {
            $this->assertCount($this->expectedAlertCount, $this->alerts, 'Telegram alert count differs from the pinned expectation');
        }
        parent::tearDown();
    }

    protected function setUp(): void
    {
        $this->setUpFixtures();
        $this->mock(TelegramService::class)->shouldReceive('sendMessageWithAdmin')->andReturnUsing(function ($message) {
            $this->alerts[] = $message;
        });
        $this->payment = $this->makeEpayGateway();
        app(PluginManager::class)->initializeEnabledPlugins();
        $this->buyer = $this->makeUser();
        $this->order = $this->newOrder();
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            $this->levels[] = \Illuminate\Support\Facades\DB::transactionLevel();
            if ($this->httpError === 0) {
                throw new \Illuminate\Http\Client\ConnectionException('fixture timeout');
            }
            if ($this->httpError) {
                return Http::response('not JSON', $this->httpError);
            }
            $trade = $request['out_trade_no'];
            if (($this->reply['code'] ?? 1) !== 1) {
                return Http::response($this->reply);
            }
            // DB-06: the upstream amount is read from the queried order's
            // own payment attempt, not frozen at '29.00' — a derived case
            // whose attempt payable differs now gets a matching upstream
            // amount instead of a constant that silently matched only the
            // 2900-cent fixture.
            $queried = Order::where('trade_no', $trade)->first();
            $payable = $queried
                ? (OrderPaymentAttempt::where('order_id', $queried->id)->latest('id')->value('payable_cents')
                    ?? ((int) $queried->total_amount + (int) ($queried->handling_amount ?? 0)))
                : 2900;
            return Http::response($this->reply + [
                'code' => 1, 'status' => '1', 'pid' => '1001', 'type' => 'alipay',
                'out_trade_no' => $trade, 'trade_no' => 'TX-' . $trade, 'money' => sprintf('%.2f', $payable / 100),
                'api_trade_no' => 'CHANNEL-ONLY',
            ]);
        });
    }

    protected function newOrder(): Order
    {
        $order = $this->makeOrder($this->buyer, $this->makePlan(), [
            'payment_id' => $this->payment->id, 'created_at' => time() - 300,
        ]);
        OrderPaymentAttempt::create(['order_id' => $order->id, 'payment_id' => $this->payment->id, 'payable_cents' => 2900]);
        return $order;
    }

    protected function fact(PaymentSource $source = PaymentSource::POLLING): VerifiedPaymentFact
    {
        return VerifiedPaymentFact::query($this->order, new PaymentService('EPay', $this->payment->id), $source);
    }

    protected function notifyGateway(array $extra = [], bool $valid = true)
    {
        $params = $extra + [
            'pid' => '1001', 'out_trade_no' => $this->order->trade_no, 'trade_no' => 'CLAIMED',
            'trade_status' => 'TRADE_SUCCESS', 'money' => '1.00', 'type' => 'alipay',
        ];
        ksort($params);
        $params['sign'] = $valid ? md5(stripslashes(urldecode(http_build_query($params))) . $this->epayGatewayKey()) : 'invalid';
        return $this->post("/api/v1/guest/payment/notify/EPay/{$this->payment->uuid}", $params);
    }
}

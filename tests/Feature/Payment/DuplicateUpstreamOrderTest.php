<?php

namespace Tests\Feature\Payment;

use App\Http\Controllers\V1\User\OrderController as UserOrderController;
use App\Models\{Order, OrderPaymentAttempt, Payment, User};
use App\Services\{OrderService, PaymentService};
use App\Services\Payment\{PaymentEvents, PaymentSource, PaymentVerdict, VerifiedPaymentFact};
use App\Services\Plugin\PluginManager;
use App\Services\TelegramService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Http};
use Tests\TestCase;

/**
 * DUP-UPSTREAM-20261224 (order 709, 2026-12-24): a buyer who re-entered
 * checkout several times in the same second left TWO upstream orders
 * under one out_trade_no at the gateway — 2026122411420723766 (unpaid)
 * and 2026122411420738525 (paid). The gateway's out_trade_no query only
 * ever returns the FIRST upstream order, so every independent
 * verification (callback_query and polling alike) re-read the unpaid
 * one, returned REJECTED_UNPAID, and the paid order stayed pending
 * until an admin applied the payment by hand.
 *
 * These tests pin the two halves of the fix:
 *  - verification, when the out_trade_no record is unpaid, probes every
 *    sibling upstream order this panel order has ever surfaced (by its
 *    own trade_no) and verifies on any bound, paid, amount-matching
 *    sibling — while staying fail-closed for foreign trade_nos, wrong
 *    amounts and double-unpaid cases;
 *  - checkout reuses the payment instance's latest attempt when the
 *    quote is identical instead of minting a new attempt per click.
 */
class DuplicateUpstreamOrderTest extends TestCase
{
    use RefreshDatabase, PaymentFixtures { PaymentFixtures::setUp as setUpFixtures; }

    protected Order $order;
    protected Payment $payment;
    protected User $buyer;
    protected array $alerts = [];
    /** Upstream records keyed by gateway trade_no. */
    protected array $byTradeNo = [];
    /** The single record the gateway returns for an out_trade_no query. */
    protected ?array $byOutTradeNo = null;

    protected function setUp(): void
    {
        $this->setUpFixtures();
        $this->mock(TelegramService::class)->shouldReceive('sendMessageWithAdmin')->andReturnUsing(function ($message) {
            $this->alerts[] = $message;
        });
        $this->payment = $this->makeEpayGateway();
        app(PluginManager::class)->initializeEnabledPlugins();
        $this->buyer = $this->makeUser();
        $this->order = $this->makeOrder($this->buyer, $this->makePlan(), [
            'payment_id' => $this->payment->id, 'created_at' => time() - 300,
        ]);
        OrderPaymentAttempt::create(['order_id' => $this->order->id, 'payment_id' => $this->payment->id,
            'payable_cents' => 2900]);
        // The gateway holds two upstream orders for this out_trade_no:
        // UP-FIRST (created first, never paid) and UP-SECOND (paid).
        $this->byOutTradeNo = $this->upstream('UP-FIRST', '0');
        $this->byTradeNo = [
            'UP-FIRST' => $this->upstream('UP-FIRST', '0'),
            'UP-SECOND' => $this->upstream('UP-SECOND', '1'),
        ];
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            if ($request['trade_no'] ?? null) {
                return Http::response($this->byTradeNo[$request['trade_no']] ?? ['code' => -1]);
            }
            return Http::response($this->byOutTradeNo ?? ['code' => -1]);
        });
    }

    private function upstream(string $tradeNo, string $status, array $overrides = []): array
    {
        return $overrides + [
            'code' => 1, 'status' => $status, 'pid' => '1001', 'type' => 'alipay',
            'trade_no' => $tradeNo, 'out_trade_no' => $this->order->trade_no, 'money' => '29.00',
        ];
    }

    private function gateway(): PaymentService
    {
        return new PaymentService('EPay', $this->payment->id);
    }

    public function test_callback_verifies_via_paid_sibling_upstream_order(): void
    {
        $fact = VerifiedPaymentFact::query($this->order, $this->gateway(), PaymentSource::CALLBACK_QUERY, [
            'callback_no' => 'UP-SECOND', 'paid_amount_cents' => 2900,
            'paid_currency' => 'CNY', 'type' => 'alipay',
        ]);
        $this->assertSame(PaymentVerdict::VERIFIED, $fact->verdict);
        $this->assertSame('UP-SECOND', $fact->upstream_trade_no);
        $this->assertSame('UP-SECOND', $fact->detail['verified_via_upstream_trade_no']);
        Http::assertSent(fn ($r) => ($r['trade_no'] ?? null) === 'UP-SECOND' && $r['act'] === 'order');
        $this->assertSame(OrderService::PAYMENT_APPLIED, (new OrderService($this->order))->applyVerifiedPayment($fact));
        $this->assertDatabaseHas(PaymentEvents::BINDINGS, [
            'namespace' => $this->payment->id . ':1001', 'upstream_trade_no' => 'UP-SECOND',
            'order_id' => $this->order->id,
        ]);
        $this->assertSame('UP-SECOND', $this->order->fresh()->callback_no);
    }

    public function test_polling_verifies_via_previously_reported_trade_no(): void
    {
        // The paid order's callback was verified while the sibling query
        // could not yet see the payment; its event recorded the claimed
        // trade_no. A later polling round must pick it up on its own.
        PaymentEvents::append($this->order->id, PaymentSource::CALLBACK_QUERY,
            PaymentVerdict::REJECTED_UNPAID->value, ['reported_txn' => 'UP-SECOND'],
            ['provider_id' => $this->payment->id]);
        $fact = VerifiedPaymentFact::query($this->order, $this->gateway(), PaymentSource::POLLING);
        $this->assertSame(PaymentVerdict::VERIFIED, $fact->verdict);
        $this->assertSame('UP-SECOND', $fact->upstream_trade_no);
    }

    public function test_double_unpaid_siblings_stay_rejected(): void
    {
        $this->byTradeNo['UP-SECOND'] = $this->upstream('UP-SECOND', '0');
        $fact = VerifiedPaymentFact::query($this->order, $this->gateway(), PaymentSource::CALLBACK_QUERY, [
            'callback_no' => 'UP-SECOND', 'paid_amount_cents' => 2900,
            'paid_currency' => 'CNY', 'type' => 'alipay',
        ]);
        $this->assertSame(PaymentVerdict::REJECTED_UNPAID, $fact->verdict);
        $this->assertSame(OrderService::PAYMENT_FAILED, (new OrderService($this->order))->applyVerifiedPayment($fact));
        $this->assertSame(Order::STATUS_PENDING, $this->order->fresh()->status);
        $this->assertDatabaseCount(PaymentEvents::BINDINGS, 0);
    }

    public function test_callback_claiming_a_foreign_trade_no_stays_rejected(): void
    {
        // Forged callback shape (the 479 pattern): the claimed trade_no
        // exists upstream but belongs to a DIFFERENT merchant order.
        $this->byTradeNo['FORGED'] = $this->upstream('FORGED', '1', [
            'out_trade_no' => 'SOMEONE-ELSES-ORDER',
        ]);
        $fact = VerifiedPaymentFact::query($this->order, $this->gateway(), PaymentSource::CALLBACK_QUERY, [
            'callback_no' => 'FORGED', 'paid_amount_cents' => 2900,
            'paid_currency' => 'CNY', 'type' => 'alipay',
        ]);
        $this->assertSame(PaymentVerdict::REJECTED_UNPAID, $fact->verdict);
        $this->assertSame('binding_mismatch', $fact->detail['upstream_siblings_checked']['FORGED']);
        $this->assertSame(OrderService::PAYMENT_FAILED, (new OrderService($this->order))->applyVerifiedPayment($fact));
        $this->assertSame(Order::STATUS_PENDING, $this->order->fresh()->status);
        $this->assertDatabaseCount(PaymentEvents::BINDINGS, 0);
    }

    public function test_paid_sibling_with_wrong_amount_fails_closed(): void
    {
        $this->byTradeNo['UP-SECOND'] = $this->upstream('UP-SECOND', '1', ['money' => '30.00']);
        $fact = VerifiedPaymentFact::query($this->order, $this->gateway(), PaymentSource::CALLBACK_QUERY, [
            'callback_no' => 'UP-SECOND', 'paid_amount_cents' => 3000,
            'paid_currency' => 'CNY', 'type' => 'alipay',
        ]);
        $this->assertSame(PaymentVerdict::REJECTED_AMOUNT, $fact->verdict);
        $this->assertSame(OrderService::PAYMENT_FAILED, (new OrderService($this->order))->applyVerifiedPayment($fact));
        $this->assertSame(Order::STATUS_PENDING, $this->order->fresh()->status);
        $this->assertDatabaseCount(PaymentEvents::BINDINGS, 0);
    }

    public function test_checkout_reuses_attempt_until_the_quote_changes(): void
    {
        $payment = Payment::forceCreate([
            'uuid' => 'dupcheckout0000000000000000001', 'payment' => 'EPay', 'name' => '易支付测试',
            'enable' => 1, 'handling_fee_fixed' => 100,
            'config' => json_encode(['url' => 'https://pay.example.com', 'pid' => '1001',
                'key' => 'epay-secret', 'type' => 'alipay']),
            'created_at' => time(), 'updated_at' => time(),
        ]);
        $order = $this->makeOrder($this->buyer, $this->makePlan(), ['total_amount' => 2900]);
        $checkout = function () use ($order, $payment) {
            $request = Request::create('/order/checkout', 'POST', [
                'trade_no' => $order->trade_no, 'method' => $payment->id,
            ]);
            $request->setUserResolver(fn () => $this->buyer);
            (new UserOrderController())->checkout($request);
        };
        // Attempts 66/67/68 in the accident were three identical
        // checkouts in the same second; they must collapse into one.
        $checkout();
        $checkout();
        $checkout();
        $this->assertSame(1, OrderPaymentAttempt::where('order_id', $order->id)->count());
        $this->assertSame(3000, (int) OrderPaymentAttempt::where('order_id', $order->id)->first()->payable_cents);
        // A changed quote (here the handling fee) is a new quote and
        // still records its own attempt, per SB-MONEY-015.
        $payment->update(['handling_fee_fixed' => 200]);
        $checkout();
        $this->assertSame(2, OrderPaymentAttempt::where('order_id', $order->id)->count());
        $this->assertSame(3100, (int) OrderPaymentAttempt::latest('id')->first()->payable_cents);
    }
}

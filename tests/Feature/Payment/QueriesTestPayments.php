<?php

namespace Tests\Feature\Payment;

use App\Models\{Order, OrderPaymentAttempt, Payment, Plugin};
use App\Services\{OrderService, PaymentService};
use App\Services\Payment\{PaymentSource, VerifiedPaymentFact};
use App\Services\Plugin\PluginManager;
use Illuminate\Support\Facades\Http;

trait QueriesTestPayments
{
    private function fakeQuery(Order $order, array $params): void
    {
        if ($order->exists) {
            OrderPaymentAttempt::firstOrCreate(['order_id' => $order->id, 'payment_id' => Payment::firstOrFail()->id],
                ['payable_cents' => $order->total_amount + $order->handling_amount]);
        }
        if (!$this->queryFaked) {
            $this->queryFaked = true;
            Http::fake(function () {
                // Simultaneous callbacks can observe distinct upstream receipts.
                $params = $this->responses[request()->input('trade_no')] ?? $this->lastResponse;
                return Http::response(['code' => 1, 'status' => '1'] + $params);
            });
        }
        $this->responses[$params['trade_no']] = $this->lastResponse = $params;
    }

    private bool $queryFaked = false;
    private array $responses = [];
    private array $lastResponse = [];

    private function callHandle(Order $order, string $callbackNo, array $verify, ?int $paymentId = null): bool
    {
        $payment = $paymentId ? Payment::findOrFail($paymentId) : Payment::first();
        if (!$payment) {
            $payment = Payment::forceCreate(['uuid' => 'fixture', 'payment' => 'EPay', 'enable' => true, 'name' => 'Test', 'config' => []]);
        }
        $payment->config = ['pid' => '1001', 'type' => 'alipay', 'url' => 'https://example.test', 'key' => 'fiction'];
        $payment->save();
        OrderPaymentAttempt::firstOrCreate(['order_id' => $order->id, 'payment_id' => $payment->id],
            ['payable_cents' => $order->total_amount + $order->handling_amount]);
        if (!$this->queryFaked) {
            Plugin::forceCreate(['name' => 'EPay', 'code' => 'epay', 'version' => '1.0.0',
                'is_enabled' => true, 'type' => Plugin::TYPE_PAYMENT]);
            $manager = app(PluginManager::class);
            (new \ReflectionProperty($manager, 'pluginsInitialized'))->setValue($manager, false);
            $manager->initializeEnabledPlugins();
            Http::fake(fn () => Http::response($this->lastResponse));
            $this->queryFaked = true;
        }
        $this->lastResponse = [
            'code' => 1, 'status' => '1', 'pid' => '1001', 'type' => 'alipay',
            'trade_no' => $callbackNo, 'out_trade_no' => $order->trade_no,
            'money' => isset($verify['paid_amount_cents']) ? number_format($verify['paid_amount_cents'] / 100, 2, '.', '') : null,
        ];
        $fact = VerifiedPaymentFact::query($order, new PaymentService('EPay', $payment->id),
            PaymentSource::CALLBACK_QUERY, $verify);
        try {
            return (new OrderService($order))->applyVerifiedPayment($fact) !== OrderService::PAYMENT_FAILED;
        } catch (\RuntimeException $e) {
            if ($e->getMessage() !== 'Receipt save rejected') {
                throw $e;
            }
            return false;
        }
    }
}

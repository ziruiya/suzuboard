<?php

namespace App\Jobs;

use App\Models\{Order, OrderPaymentAttempt, Payment};
use App\Services\{OrderService, PaymentService};
use App\Services\Payment\{PaymentEvents, PaymentQueue, PaymentSecurityAlertService, PaymentSource, VerifiedPaymentFact};
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class PollPaymentVerificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;
    public array $backoff = [15, 60];
    public int $timeout = 20;

    public function __construct(public int $orderId, public PaymentSource $source = PaymentSource::POLLING)
    {
        $this->onQueue('order_handle');
    }

    public function handle(): void
    {
        $order = Order::find($this->orderId);
        if (!$order || ($this->source === PaymentSource::RECONCILIATION
            && !PaymentQueue::cancelled()->whereKey($order->id)->exists())) {
            return;
        }
        $attempt = OrderPaymentAttempt::where('order_id', $order->id)->latest('id')->first();
        if (!$attempt) {
            return;
        }
        // R2-P3-056 (F-P-12-13): a missing payment row is a data
        // inconsistency, not polling exhaustion. Returning quietly here
        // keeps failed() — and its high-severity "Polling exhausted"
        // security alert — reserved for genuine verification failures
        // after all retries, instead of firing it on the first attempt
        // for a dangling payment_id.
        $payment = Payment::find($attempt->payment_id);
        if (!$payment) {
            PaymentEvents::append($order->id, $this->source, 'PAYMENT_RECORD_MISSING',
                ['kind' => 'data_inconsistency'], ['provider_id' => $attempt->payment_id]);
            return;
        }
        $gateway = new PaymentService($payment->payment, $payment->id);
        if (!$gateway->supportsIndependentVerification()) {
            PaymentEvents::append($order->id, $this->source, 'NO_INDEPENDENT_VERIFICATION',
                ['kind' => 'unsupported_plugin'], ['provider_id' => $payment->id]);
            return;
        }
        $fact = VerifiedPaymentFact::query($order, $gateway, $this->source);
        (new OrderService($order))->applyVerifiedPayment($fact);
    }

    public function failed(?\Throwable $error): void
    {
        app(PaymentSecurityAlertService::class)->send('high', "Polling exhausted order_id={$this->orderId}");
    }
}

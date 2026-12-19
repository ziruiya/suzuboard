<?php

namespace Tests\Feature\Payment;

// W1 queue dispatch boundary, W2 order write inside open, W3 post-open hook,
// W4 second poll dispatch, W5 nested poll after callback query, W6 exhausted job.
use App\Jobs\{OrderHandleJob, PollPaymentVerificationJob};
use App\Models\Order;
use App\Services\OrderService;
use App\Services\Payment\{PaymentEvents, PaymentSource};
use App\Services\Plugin\HookManager;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\{Artisan, Event};

class PaymentFaultWindowsTest extends VerificationCase
{
    private function interrupted(callable $run): void
    {
        try {
            $run();
            $this->fail('Expected injected interruption');
        } catch (\RuntimeException $e) {
            $this->assertSame('interrupt', $e->getMessage());
        }
    }

    private function recovered(): void
    {
        $this->assertSame(Order::STATUS_COMPLETED, $this->order->fresh()->status);
        $expiry = $this->buyer->fresh()->expired_at;
        $this->assertGreaterThan(time(), $expiry);
        $this->assertLessThan(time() + 32 * 86400, $expiry);
        (new OrderHandleJob($this->order->trade_no))->handle();
        $this->assertSame($expiry, $this->buyer->fresh()->expired_at);
        $this->assertDatabaseCount(PaymentEvents::BINDINGS, 1);
        $this->assertDatabaseCount('suzu_order_receipts', 0);
    }

    public function test_w1_commit_before_dispatch(): void
    {
        $once = true;
        Event::listen(JobProcessing::class, function ($event) use (&$once) {
            if ($once && $event->job->resolveName() === OrderHandleJob::class) {
                $once = false;
                throw new \RuntimeException('interrupt');
            }
        });
        $this->interrupted(fn () => (new OrderService($this->order))->applyVerifiedPayment($this->fact()));
        $this->assertSame(Order::STATUS_PROCESSING, $this->order->fresh()->status);
        $this->assertDatabaseCount(PaymentEvents::BINDINGS, 1);
        Artisan::call('check:order');
        $this->recovered();
    }

    public function test_w2_rollback_in_open(): void
    {
        $once = true;
        Order::saving(function ($order) use (&$once) {
            if ($once && $order->status === Order::STATUS_COMPLETED) {
                $once = false;
                throw new \RuntimeException('interrupt');
            }
        });
        $this->interrupted(fn () => (new OrderService($this->order))->applyVerifiedPayment($this->fact()));
        $this->assertSame(Order::STATUS_PROCESSING, $this->order->fresh()->status);
        $this->assertDatabaseCount(PaymentEvents::BINDINGS, 1);
        $this->assertEquals(0, $this->buyer->fresh()->expired_at);
        OrderHandleJob::dispatchSync($this->order->trade_no);
        $this->recovered();
    }

    public function test_w3_lost_completion_response(): void
    {
        HookManager::register('order.open.after', fn () => throw new \RuntimeException('interrupt'));
        try {
            $this->interrupted(fn () => (new OrderService($this->order))->applyVerifiedPayment($this->fact()));
        } finally {
            HookManager::remove('order.open.after');
        }
        $this->recovered();
    }

    public function test_w4_restart_scan(): void
    {
        $second = $this->newOrder();
        $count = 0;
        Event::listen(JobProcessing::class, function ($event) use (&$count) {
            if ($event->job->resolveName() === PollPaymentVerificationJob::class && ++$count === 2) {
                throw new \RuntimeException('interrupt');
            }
        });
        $this->interrupted(fn () => Artisan::call('payment:poll-pending'));
        $this->assertDatabaseCount(PaymentEvents::BINDINGS, 1);
        $this->assertSame(Order::STATUS_PENDING, $second->fresh()->status);
        Artisan::call('payment:poll-pending');
        Artisan::call('payment:poll-pending');
        $this->assertSame(Order::STATUS_COMPLETED, $second->fresh()->status);
        $this->assertDatabaseCount(PaymentEvents::BINDINGS, 2);
        $this->assertDatabaseCount('suzu_order_receipts', 0);
    }

    public function test_w5_poll_between_callback_query_and_lock(): void
    {
        $fact = $this->fact(PaymentSource::CALLBACK_QUERY);
        (new PollPaymentVerificationJob($this->order->id))->handle();
        $this->assertSame(OrderService::PAYMENT_REPLAY, (new OrderService($this->order))->applyVerifiedPayment($fact));
        $this->recovered();
    }

    public function test_w6_permanent_failure_and_manual_rescan(): void
    {
        $job = new PollPaymentVerificationJob($this->order->id);
        $this->payment->update(['payment' => 'unavailable']);
        $failures = 0;
        for ($i = 0; $i < $job->tries; $i++) {
            try {
                $job->handle();
            } catch (\Exception $e) {
                $failures++;
            }
        }
        $this->assertSame(3, $failures);
        $job->failed($e);
        $this->assertStringContainsString('[high]', end($this->alerts));
        $this->assertSame(Order::STATUS_PENDING, $this->order->fresh()->status);
        $this->payment->update(['payment' => 'EPay']);
        Artisan::call('payment:poll-pending');
        $this->recovered();
    }
}

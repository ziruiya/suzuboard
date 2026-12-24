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
use Illuminate\Support\Facades\{Artisan, DB, Event, Schema};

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
        // F-TP-13-37: pin the exact renewal — the fixture order is
        // monthly, so expiry must be paid_at + exactly one month.
        $paidAt = (int) $this->order->fresh()->paid_at;
        // paid_at and the expiry base are stamped in separate writes,
        // so allow the one-second boundary between them; any wrong
        // renewal duration (1d / 7d / 31d) is days away from all three.
        $this->assertContains((int) $expiry, [
            \Carbon\Carbon::createFromTimestamp($paidAt - 1)->addMonths(1)->timestamp,
            \Carbon\Carbon::createFromTimestamp($paidAt)->addMonths(1)->timestamp,
            \Carbon\Carbon::createFromTimestamp($paidAt + 1)->addMonths(1)->timestamp,
        ]);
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
        // F-TP-13-34: the old body ran the poll to completion FIRST
        // and only then started the callback — strictly serial, so
        // the claimed window (poll landing between the callback's
        // gateway query and its lock/settle) was never reproduced.
        // Now the callback fact is queried first, the callback's
        // applyVerifiedPayment() is started, and the poll is fired
        // from inside the callback's own transaction, at the moment
        // the callback re-reads (locks) the order row — before its
        // settle() runs. The poll must win exactly once and the
        // callback must then observe the binding and replay.
        $fact = $this->fact(PaymentSource::CALLBACK_QUERY);
        $levelsBefore = count($this->levels);

        $armed = true;
        $pollRanInsideCallbackTransaction = false;
        Order::retrieved(function ($order) use (&$armed, &$pollRanInsideCallbackTransaction) {
            if (!$armed || (int) $order->id !== (int) $this->order->id) {
                return;
            }
            $armed = false;
            $pollRanInsideCallbackTransaction = \Illuminate\Support\Facades\DB::transactionLevel() > 0;
            (new PollPaymentVerificationJob($this->order->id))->handle();
        });

        $result = (new OrderService($this->order))->applyVerifiedPayment($fact);

        $this->assertSame(OrderService::PAYMENT_REPLAY, $result);
        $this->assertTrue(
            $pollRanInsideCallbackTransaction,
            'poll must run inside the callback transaction window, not before/after it'
        );
        // The poll's own gateway query was issued while the callback
        // transaction was open (the Http fake records the transaction
        // level of every query): exactly one new query, at level >= 1.
        $newLevels = array_slice($this->levels, $levelsBefore);
        $this->assertCount(1, $newLevels);
        $this->assertGreaterThanOrEqual(1, $newLevels[0]);
        $this->recovered();
    }

    public function test_w6_exhaustion_through_real_queue_worker(): void
    {
        // F-TP-13-36: drive the job through the real queue worker —
        // framework-side tries/backoff bookkeeping and the failed()
        // callback — instead of hand-calling handle()/failed().
        // The test schema has no jobs table (only failed_jobs), so
        // create the standard queue table for this test.
        Schema::create('jobs', function ($table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        config()->set('queue.default', 'database');
        $this->payment->update(['payment' => 'unavailable']);

        PollPaymentVerificationJob::dispatch($this->order->id);
        $this->assertSame(1, DB::table('jobs')->count());

        // Each worker run makes exactly one attempt; travelling past
        // the backoff (15s, then 60s) makes the job available again.
        // After the third attempt the framework exhausts the job.
        for ($i = 0; $i < 3; $i++) {
            Artisan::call('queue:work', ['--once' => true, '--queue' => 'order_handle', '--sleep' => 0, '--tries' => 3]);
            $this->travel(61)->seconds();
        }

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertStringContainsString('[high]', end($this->alerts));
        $this->assertSame(Order::STATUS_PENDING, $this->order->fresh()->status);

        // Manual rescan still recovers the order afterwards.
        config()->set('queue.default', 'sync');
        $this->payment->update(['payment' => 'EPay']);
        Artisan::call('payment:poll-pending');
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
        $this->assertSame($job->tries, $failures);
        $job->failed($e);
        $this->assertStringContainsString('[high]', end($this->alerts));
        $this->assertSame(Order::STATUS_PENDING, $this->order->fresh()->status);
        $this->payment->update(['payment' => 'EPay']);
        Artisan::call('payment:poll-pending');
        $this->recovered();
    }
}

<?php

namespace Tests\Feature\Payment;

use App\Jobs\PollPaymentVerificationJob;
use App\Models\{Order, OrderPaymentAttempt, Payment};
use App\Services\OrderService;
use App\Services\Payment\{PaymentEvents, PaymentQueue, PaymentReleaseStateService, PaymentReleaseState, PaymentSource, PaymentVerdict, VerifiedPaymentFact};
use Illuminate\Support\Facades\{Artisan, DB, Http};
use PHPUnit\Framework\Attributes\DataProvider;

class VerifiedPaymentTest extends VerificationCase
{
    public static function rejectionCases(): array
    {
        return [
            [['code' => -1], 'REJECTED_NOT_FOUND'],
            [['code' => -3], 'UNVERIFIED_PENDING'],
            [['status' => '0', 'pid' => 'wrong'], 'REJECTED_UNPAID'],
            [['trade_no' => ''], 'UNVERIFIED_PENDING'],
            [['out_trade_no' => 'other', 'pid' => 'wrong'], 'REJECTED_ORDER_BINDING'],
            [['pid' => 'other', 'money' => '0'], 'REJECTED_MERCHANT'],
            [['type' => 'wxpay'], 'REJECTED_CHANNEL'],
            [['money' => '29.001'], 'REJECTED_AMOUNT'],
            [['money' => '1.00'], 'REJECTED_AMOUNT'],
        ];
    }

    #[DataProvider('rejectionCases')]
    public function test_identity_before_quote(array $reply, string $expected): void
    {
        $this->reply = $reply;
        $this->notifyGateway()->assertStatus(400);
        $this->assertDatabaseHas(PaymentEvents::TABLE, ['verdict' => $expected]);
        $this->assertSame(Order::STATUS_PENDING, $this->order->fresh()->status);
        $this->assertDatabaseCount(PaymentEvents::BINDINGS, 0);
        if ($expected === 'REJECTED_NOT_FOUND') {
            $this->assertStringContainsString('[critical]', end($this->alerts));
            $this->assertStringContainsString('CLAIMED', end($this->alerts));
        }
    }

    public function test_signature_and_one_query_outside_lock(): void
    {
        $this->notifyGateway([], false)->assertStatus(422);
        Http::assertNothingSent();
        $this->assertDatabaseHas(PaymentEvents::TABLE, ['verdict' => 'REJECTED_SIGNATURE']);
        $level = DB::transactionLevel();
        $this->notifyGateway(['url' => 'https://evil.invalid', 'query_url' => 'https://evil.invalid'])->assertOk()->assertContent('success');
        $this->assertSame([$level], $this->levels);
        Http::assertSentCount(1);
        // FIX-R2-P2-009 (F-G-01-32): the verification query is now a
        // form POST -- the merchant key travels in the request body,
        // never in a (logged) URL query string.
        Http::assertSent(fn ($r) => $r->method() === 'POST'
            && $r->url() === 'https://pay.example.com/api.php'
            && $r['act'] === 'order' && $r['pid'] === '1001' && $r['key'] === $this->epayGatewayKey());
        $this->assertSame('TX-' . $this->order->trade_no, $this->order->fresh()->callback_no);
        $this->assertFalse(json_decode(DB::table(PaymentEvents::TABLE)->latest('id')->value('detail'), true)['legacy_would']);
    }

    public function test_closed_types_registry_and_unique_binding(): void
    {
        $this->assertSame(explode(' ', 'VERIFIED VERIFIED_FALLBACK_ATTEMPT REJECTED_SIGNATURE REJECTED_AMOUNT REJECTED_UNPAID REJECTED_NOT_FOUND REJECTED_MERCHANT REJECTED_CHANNEL REJECTED_DUPLICATE_TXN REJECTED_ORDER_BINDING UNVERIFIED_PENDING'),
            array_column(PaymentVerdict::cases(), 'value'));
        $this->assertSame(['callback_query', 'polling', 'compensation', 'reconciliation'], array_column(PaymentSource::cases(), 'value'));
        $this->assertTrue((new \ReflectionClass(VerifiedPaymentFact::class))->isReadOnly());
        $this->assertSame(array_map(fn ($id) => "E$id", range(1, 9)), array_keys(config('payment-entrypoints')));
        $this->assertSame(VerifiedPaymentFact::class, config('payment-entrypoints.E1.action'));
        $this->notifyGateway()->assertOk();
        $event = DB::table(PaymentEvents::TABLE)->first();
        $this->notifyGateway()->assertOk();
        $this->assertDatabaseCount(PaymentEvents::TABLE, 2);
        $this->assertEquals($event, DB::table(PaymentEvents::TABLE)->first());
        $binding = (array) DB::table(PaymentEvents::BINDINGS)->first();
        unset($binding['id']);
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        DB::table(PaymentEvents::BINDINGS)->insert($binding);
    }

    public function test_duplicate_transaction_on_another_order(): void
    {
        $this->reply = ['trade_no' => 'duplicate'];
        $this->notifyGateway()->assertOk();
        $this->order = $this->newOrder();
        $this->notifyGateway()->assertStatus(400);
        $this->assertDatabaseHas(PaymentEvents::TABLE, ['verdict' => 'REJECTED_DUPLICATE_TXN']);
        $this->assertStringContainsString('[critical]', end($this->alerts));
    }

    public function test_attempt_selection_and_locked_recheck(): void
    {
        $a = OrderPaymentAttempt::first();
        $latest = $a->replicate();
        $latest->save();
        $fact = $this->fact();
        $this->assertSame($latest->id, $fact->attempt_id);
        $this->assertSame(2, $fact->detail['ambiguous_attempts']);
        $this->payment->forceFill(['config' => ['pid' => 'changed']])->save();
        $this->assertSame(OrderService::PAYMENT_FAILED, (new OrderService($this->order))->applyVerifiedPayment($fact));
        $this->assertDatabaseHas(PaymentEvents::TABLE, ['verdict' => 'REJECTED_MERCHANT']);
    }

    public function test_ambiguous_instances_and_channel_claim(): void
    {
        $this->notifyGateway(['type' => 'wxpay'])->assertStatus(400);
        $this->assertDatabaseHas(PaymentEvents::TABLE, ['verdict' => 'REJECTED_CHANNEL']);
        $other = $this->payment->replicate();
        $other->uuid = 'second';
        $other->save();
        OrderPaymentAttempt::create(['order_id' => $this->order->id, 'payment_id' => $other->id, 'payable_cents' => 2900]);
        $this->assertSame(PaymentVerdict::UNVERIFIED_PENDING, $this->fact()->verdict);
        OrderPaymentAttempt::where('payment_id', $this->payment->id)->delete();
        $this->assertSame(PaymentVerdict::REJECTED_ORDER_BINDING, $this->fact()->verdict);
    }

    public function test_release_persistence_gate_and_pause(): void
    {
        $this->artisan('payment:release-state', ['state' => 'ENFORCED', '--admin' => 1])->assertFailed();
        $this->artisan('payment:release-state', ['state' => 'PREPARED', '--admin' => 1])->assertFailed();
        admin_setting(['payment_poll_last_success_at' => time() - 901]);
        $this->artisan('payment:release-state', ['state' => 'PREPARED', '--admin' => 1])->assertFailed();
        admin_setting(['payment_poll_last_success_at' => time()]);
        $this->artisan('payment:release-state', ['state' => 'PREPARED', '--admin' => 1])->assertSuccessful();
        $this->artisan('payment:release-state', ['state' => 'ENFORCED', '--admin' => 1])->assertSuccessful();
        $this->assertSame(PaymentReleaseState::ENFORCED, (new PaymentReleaseStateService())->current());
        $this->assertSame(OrderService::PAYMENT_FAILED, (new OrderService($this->order))->applyPayment('old', [
            'trade_no' => $this->order->trade_no, 'paid_amount_cents' => 2900, 'paid_currency' => 'CNY',
        ]));
        $this->artisan('payment:release-state', ['state' => 'OBSERVATION', '--admin' => 1])->assertFailed();
        $this->artisan('payment:release-state', ['state' => 'PAUSED_SAFE', '--admin' => 1])->assertSuccessful();
        $this->notifyGateway()->assertStatus(400);
        (new PollPaymentVerificationJob($this->order->id))->handle();
        $this->assertSame(Order::STATUS_PENDING, $this->order->fresh()->status);
        $this->assertSame(1, PaymentQueue::backlog());
        $this->assertStringContainsString('[high]', end($this->alerts));
        $this->artisan('payment:release-state', ['state' => 'ENFORCED', '--admin' => 1])->assertSuccessful();
        $this->notifyGateway()->assertOk();
        $this->assertSame(0, PaymentQueue::backlog());
        $this->assertStringNotContainsString('legacy_would', DB::table(PaymentEvents::TABLE)->latest('id')->value('detail'));
    }

    public function test_cancelled_reconciliation_and_unpaid_deduplication(): void
    {
        $this->order->forceFill(['status' => Order::STATUS_CANCELLED])->save();
        $this->reply = ['code' => -1];
        $this->notifyGateway()->assertStatus(400);
        Artisan::call('payment:poll-pending');
        Artisan::call('payment:poll-pending');
        Http::assertSentCount(2);
        $this->assertDatabaseCount('suzu_order_receipts', 0);
        $this->reply = [];
        $second = $this->newOrder();
        $second->forceFill(['status' => Order::STATUS_CANCELLED])->save();
        Artisan::call('payment:poll-pending');
        $this->assertDatabaseHas('suzu_order_receipts', ['order_id' => $second->id, 'paid_amount_cents' => 2900]);
        $this->assertSame(Order::STATUS_CANCELLED, $second->fresh()->status);
        $this->assertStringContainsString('[high]', end($this->alerts));
    }

    public function test_unavailable_threshold(): void
    {
        $this->reply = ['code' => -3];
        for ($i = 0; $i < 3; $i++) {
            $this->notifyGateway()->assertStatus(400);
        }
        $this->assertCount(1, $this->alerts);
        $this->assertStringContainsString('[high]', $this->alerts[0]);
    }

    public function test_query_errors_are_pending_and_recoverable(): void
    {
        foreach ([0, 503, 200] as $status) {
            $this->httpError = $status;
            $this->notifyGateway()->assertStatus(400);
        }
        $this->assertSame(3, DB::table(PaymentEvents::TABLE)->where('verdict', 'UNVERIFIED_PENDING')->count());
        $this->httpError = null;
        $this->assertSame(OrderService::PAYMENT_APPLIED,
            (new OrderService($this->order))->applyVerifiedPayment($this->fact(PaymentSource::COMPENSATION)));
        $this->assertSame(Order::STATUS_COMPLETED, $this->order->fresh()->status);
    }

    public function test_precommit_failure_rolls_back_event_and_binding(): void
    {
        $veto = true;
        Order::saving(function ($order) use (&$veto) {
            if ($order->status === Order::STATUS_PROCESSING && $veto) {
                $veto = false;
                return false;
            }
        });
        $this->notifyGateway()->assertStatus(500);
        $this->assertDatabaseCount(PaymentEvents::TABLE, 0);
        $this->assertDatabaseCount(PaymentEvents::BINDINGS, 0);
        $this->assertSame(Order::STATUS_PENDING, $this->order->fresh()->status);
        $this->notifyGateway()->assertOk();
        $this->assertDatabaseCount(PaymentEvents::BINDINGS, 1);
    }

    public function test_late_payment_between_poll_and_commit_uses_queried_amount(): void
    {
        $fact = $this->fact();
        (new OrderService($this->order))->cancel();
        $this->assertSame(OrderService::PAYMENT_CANCELLED, (new OrderService($this->order))->applyVerifiedPayment($fact));
        $this->notifyGateway()->assertOk();
        $this->assertDatabaseCount('suzu_order_receipts', 1);
        $this->assertDatabaseHas('suzu_order_receipts', ['paid_amount_cents' => 2900, 'callback_no' => $fact->upstream_trade_no]);
        $this->assertSame(Order::STATUS_CANCELLED, $this->order->fresh()->status);
        $this->assertDatabaseCount(PaymentEvents::BINDINGS, 0);
    }

    public function test_digest_and_provider_are_bound_to_upstream_response(): void
    {
        // DB-06 golden digest: the order trade_no is fixed to a literal
        // and the expected SHA-256 of the canonical upstream response
        // (sorted keys, unescaped slashes/unicode JSON) was computed with
        // an independent implementation and frozen — the test no longer
        // re-derives the digest with the production formula.
        $this->order->forceFill(['trade_no' => 'ORDER-DIGEST-1'])->save();
        $this->reply = ['code' => 1, 'status' => '1', 'trade_no' => 'TX-ABC',
            'out_trade_no' => 'ORDER-DIGEST-1', 'pid' => '1001', 'money' => '29.00',
            'type' => 'alipay', 'api_trade_no' => '渠道/123'];
        $this->notifyGateway()->assertOk();
        $this->assertDatabaseHas(PaymentEvents::TABLE, ['raw_digest' => '12bf0f937c21477f16206bded3ff00256ecf3cb3d80c842c96462d85fc50c175']);
        $this->assertDatabaseHas(PaymentEvents::BINDINGS, [
            'namespace' => $this->payment->id . ':1001', 'upstream_trade_no' => 'TX-ABC',
        ]);
    }

    public function test_scan_age_limits_and_backlog_alert(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $young = $this->newOrder();
        $young->forceFill(['created_at' => time() - 90])->save();
        $old = $this->newOrder();
        $old->forceFill(['created_at' => time() - 7300])->save();
        $this->makeOrder($this->buyer, $this->makePlan(), ['created_at' => time() - 300]);
        for ($i = 0; $i < 17; $i++) {
            $this->newOrder();
        }
        Artisan::call('payment:poll-pending');
        \Illuminate\Support\Facades\Queue::assertPushed(PollPaymentVerificationJob::class, 18);
        $this->assertSame(20, PaymentQueue::backlog());
        $this->assertStringContainsString('[high] Payment backlog=20', end($this->alerts));
    }

    public function test_global_pending_alert_and_delivery_failure_isolation(): void
    {
        for ($i = 0; $i < 9; $i++) {
            PaymentEvents::append(900 + $i, PaymentSource::POLLING, 'UNVERIFIED_PENDING', []);
        }
        $this->reply = ['code' => -3];
        $this->notifyGateway()->assertStatus(400);
        $this->assertStringContainsString('[high]', end($this->alerts));
        $this->mock(\App\Services\TelegramService::class)->shouldReceive('sendMessageWithAdmin')
            ->once()->andThrow(new \RuntimeException('test delivery failure'));
        // DB-06 rework: pin the upstream query amount to the ORIGINAL
        // attempt's 29.00. The scenario is a fallback match -- the
        // gateway was paid on the first attempt (2900) while a newer
        // 3100 attempt exists, so the matched attempt is not the latest
        // and the verdict must be VERIFIED_FALLBACK_ATTEMPT. Since
        // F-TP-14-30 the fake derives its amount from the latest attempt
        // (3100), which silently turned this into a primary VERIFIED
        // match; stating the upstream amount explicitly restores the
        // scenario this test exists to pin.
        $this->reply = ['money' => '29.00'];
        OrderPaymentAttempt::create(['order_id' => $this->order->id, 'payment_id' => $this->payment->id,
            'payable_cents' => 3100]);
        $this->notifyGateway()->assertOk();
        $this->assertSame(Order::STATUS_COMPLETED, $this->order->fresh()->status);
        $this->assertDatabaseHas(PaymentEvents::TABLE, ['verdict' => 'VERIFIED_FALLBACK_ATTEMPT']);
    }

    public function test_paused_additional_payment_remains_visible_until_receipted(): void
    {
        $this->notifyGateway()->assertOk();
        $this->artisan('payment:release-state', ['state' => 'PAUSED_SAFE', '--admin' => 1])->assertSuccessful();
        $this->reply = ['trade_no' => 'second-payment'];
        $this->notifyGateway()->assertStatus(400);
        $this->assertSame(1, PaymentQueue::backlog());
        $this->assertDatabaseCount('suzu_order_receipts', 0);
        $this->artisan('payment:release-state', ['state' => 'ENFORCED', '--admin' => 1])->assertSuccessful();
        $this->notifyGateway()->assertOk();
        $this->assertSame(0, PaymentQueue::backlog());
        $this->assertDatabaseCount('suzu_order_receipts', 1);
        $this->assertDatabaseCount(PaymentEvents::BINDINGS, 1);
    }
}

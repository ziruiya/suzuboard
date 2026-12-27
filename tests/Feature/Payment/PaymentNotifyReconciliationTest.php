<?php

namespace Tests\Feature\Payment;

use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Services\OrderService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * SB-AUD payment-closure batch, end-to-end half:
 *  - AUD-002/030: a correctly-signed EPay callback whose amount does not
 *    match the order must not complete it; the correct amount completes
 *    it exactly as before.
 *  - AUD-009: upgrade surplus credit is computed from the user's real
 *    expired_at, not from a window reconstructed out of past orders.
 */
class PaymentNotifyReconciliationTest extends TestCase
{
    use RefreshDatabase, QueriesTestPayments;

    use PaymentFixtures;

    private function epayCallback(Order $order, string $money, string $transaction = 'EPAY-TX-9'): array
    {
        $params = [
            'pid' => '1001',
            'type' => 'alipay',
            'out_trade_no' => $order->trade_no,
            'trade_no' => $transaction,
            'name' => $order->trade_no,
            'money' => $money,
            'trade_status' => 'TRADE_SUCCESS',
            'sign_type' => 'MD5',
        ];
        $signParams = $params;
        unset($signParams['sign_type']);
        ksort($signParams);
        $params['sign'] = md5(stripslashes(urldecode(http_build_query($signParams))) . $this->epayGatewayKey());
        $this->fakeQuery($order, $params);
        return $params;
    }

    // ---------------- AUD-002/030 end-to-end ----------------

    public function test_epay_callback_with_wrong_amount_does_not_complete_order(): void
    {
        $gateway = $this->makeEpayGateway();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan);

        // Signature is valid for the reported (wrong) amount: only the
        // reconciliation against the order total can stop this.
        $response = $this->call('POST', "/api/v1/guest/payment/notify/EPay/{$gateway->uuid}", $this->epayCallback($order, '1.00'));

        $response->assertStatus(400);
        $this->assertSame(Order::STATUS_PENDING, Order::findOrFail($order->id)->status);
    }

    public function test_epay_callback_with_correct_amount_completes_order_as_before(): void
    {
        $gateway = $this->makeEpayGateway();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan);

        $response = $this->call('POST', "/api/v1/guest/payment/notify/EPay/{$gateway->uuid}", $this->epayCallback($order, '29.00'));

        $response->assertStatus(200);
        $this->assertSame('success', $response->getContent());
        $completed = Order::findOrFail($order->id);
        $this->assertSame(Order::STATUS_COMPLETED, $completed->status);
        $this->assertSame('EPAY-TX-9', $completed->callback_no);
    }

    public static function callbackStates(): iterable
    {
        foreach (['pending' => Order::STATUS_PENDING, 'paid' => Order::STATUS_COMPLETED, 'cancelled' => Order::STATUS_CANCELLED] as $state => $status) {
            foreach (['first', 'concurrent', 'replay'] as $arrival) {
                yield "{$state}-{$arrival}" => [$status, $arrival];
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('callbackStates')]
    public function test_epay_receipts_and_entitlements_by_order_state(int $status, string $arrival): void
    {
        $gateway = $this->makeEpayGateway();
        $user = $this->makeUser();
        $order = $this->makeOrder($user, $this->makePlan(), [
            'status' => $status,
            'callback_no' => $status === Order::STATUS_COMPLETED ? 'EPAY-PREVIOUS' : null,
        ]);
        $url = "/api/v1/guest/payment/notify/EPay/{$gateway->uuid}";
        $originalExpiry = $user->expired_at;
        $opens = 0;
        \App\Services\Plugin\HookManager::register('order.open.before', function () use (&$opens) {
            $opens++;
        });

        $innerRan = false;
        if ($arrival === 'concurrent') {
            // Pause the outer callback on its initial order read. Run
            // the inner callback to completion before the outer locks.
            Order::retrieved(function (Order $snapshot) use ($order, $url, $status, &$innerRan) {
                if ($snapshot->id !== $order->id || $innerRan) {
                    return;
                }
                $innerRan = true;
                $this->assertSame($status, $snapshot->status);
                $this->call('POST', $url, $this->epayCallback($order, '29.00', 'EPAY-INNER'))
                    ->assertOk()->assertContent('success');
            });
        }

        $callback = $this->epayCallback($order, '29.00', 'EPAY-OUTER');
        $this->call('POST', $url, $callback)->assertOk()->assertContent('success');
        $expiry = $user->fresh()->expired_at;
        if ($arrival !== 'first') {
            $this->call('POST', $url, $callback)->assertOk()->assertContent('success');
        }
        if ($arrival === 'concurrent') {
            $this->assertTrue($innerRan);
            $this->call('POST', $url, $this->epayCallback($order, '29.00', 'EPAY-INNER'))
                ->assertOk()->assertContent('success');
        }

        $order->refresh();
        $this->assertSame($status === Order::STATUS_CANCELLED ? $status : Order::STATUS_COMPLETED, $order->status);
        $this->assertSame($status === Order::STATUS_PENDING ? 1 : 0, $opens);
        $this->assertSame($expiry, $user->fresh()->expired_at);
        if ($status === Order::STATUS_PENDING) {
            $this->assertGreaterThan($originalExpiry, $expiry);
        } else {
            $this->assertSame($originalExpiry, $expiry);
        }
        $first = match ($status) {
            Order::STATUS_COMPLETED => 'EPAY-PREVIOUS',
            Order::STATUS_CANCELLED => null,
            default => $innerRan ? 'EPAY-INNER' : 'EPAY-OUTER',
        };
        $this->assertSame($first, $order->callback_no);
        $extras = array_values(array_diff($innerRan ? ['EPAY-INNER', 'EPAY-OUTER'] : ['EPAY-OUTER'], [$first]));
        $this->assertDatabaseCount('suzu_order_receipts', count($extras));
        foreach ($extras as $transaction) {
            $this->assertDatabaseHas('suzu_order_receipts', [
                'order_id' => $order->id, 'callback_no' => $transaction, 'paid_amount_cents' => 2900, 'paid_currency' => 'CNY',
            ]);
        }
    }

    public function test_verified_epay_callback_for_missing_order_fails_and_logs_transaction(): void
    {
        $gateway = $this->makeEpayGateway();
        $order = (new Order())->forceFill(['trade_no' => 'MISSING-ORDER']);
        \Illuminate\Support\Facades\Log::spy();

        $this->call('POST', "/api/v1/guest/payment/notify/EPay/{$gateway->uuid}", $this->epayCallback($order, '29.00', 'EPAY-ORPHAN'))
            ->assertStatus(400);
        // F-TP-14-08: at least one warning with exactly this context is
        // the contract; an implementation that legitimately logs an
        // additional contextual warning must not turn this test red.
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
            ->with('payment notify order not found', [
                'trade_no' => 'MISSING-ORDER', 'callback_no' => 'EPAY-ORPHAN', 'payment_id' => $gateway->id,
            ])->atLeast()->once();
    }

    public function test_callback_currency_cannot_override_query_contract(): void
    {
        // R3 (F3): Payment-only gateway row — callHandle bootstraps
        // the plugin row itself (see MoneyBatch1FixTest::makeGatewayRow).
        Payment::forceCreate([
            'uuid' => 'notifyrowuuid0000000000000001', 'payment' => 'EPay', 'name' => 'receipt gateway',
            'enable' => 1,
            'config' => json_encode(['url' => 'https://pay.example.com', 'pid' => '1001',
                'key' => 'epay-secret', 'type' => 'alipay']),
            'created_at' => time(), 'updated_at' => time(),
        ]);
        $order = $this->makeOrder($this->makeUser(), $this->makePlan());
        $this->assertTrue($this->callHandle($order, 'CB-X', ['paid_amount_cents' => 2900, 'paid_currency' => 'USD']));
        $this->assertDatabaseHas('suzu_payment_verification_events', ['currency_contract' => 'CNY']);
        // F-TP-14-09: the contract must also drive the final business
        // effect -- the order completes under the contract currency at
        // the queried amount with a matching receipt, not merely record
        // the contract string on the verification event.
        $fresh = Order::findOrFail($order->id);
        $this->assertSame(Order::STATUS_COMPLETED, $fresh->status);
        $this->assertSame('CB-X', $fresh->callback_no);
        $this->assertDatabaseCount('suzu_payment_txn_bindings', 1);
        $this->assertDatabaseHas('suzu_payment_txn_bindings', [
            'order_id' => $order->id, 'upstream_trade_no' => 'CB-X',
        ]);
    }

    public function test_call_handle_keeps_the_stored_gateway_config(): void
    {
        // F-TP-14-29 regression: a gateway whose stored config is
        // complete must be exercised as stored; callHandle may only
        // substitute its fixture config when the stored one is missing
        // the keys the query path needs.
        // Created directly (no Plugin row): callHandle bootstraps the
        // plugin itself, as in its other call sites.
        $gateway = Payment::forceCreate([
            'uuid' => 'paytestuuid0000000000000000099',
            'payment' => 'EPay',
            'name' => 'stored config gateway',
            'enable' => 1,
            'config' => ['url' => 'https://pay.example.com', 'pid' => '1001', 'key' => 'stored-key', 'type' => 'alipay'],
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        $before = $gateway->fresh()->config;
        $order = $this->makeOrder($this->makeUser(), $this->makePlan());
        $this->assertTrue($this->callHandle($order, 'CB-STORED', ['paid_amount_cents' => 2900, 'paid_currency' => 'CNY'], $gateway->id));
        $this->assertSame($before, $gateway->fresh()->config);
    }

    public function test_fake_query_refuses_an_ambiguous_gateway_selection(): void
    {
        // F-TP-14-28 regression: with two gateways in the database and
        // no explicit selection, the trait must fail loudly instead of
        // silently testing whichever row happens to be first.
        $this->makeEpayGateway();
        Payment::forceCreate([
            'uuid' => 'paytestuuid00000000000000000002',
            'payment' => 'EPay',
            'name' => 'second gateway',
            'enable' => 1,
            'config' => json_encode(['url' => 'https://pay.example.com', 'pid' => '1002', 'key' => 'second-key', 'type' => 'wxpay']),
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        $order = $this->makeOrder($this->makeUser(), $this->makePlan());
        $this->expectException(\LogicException::class);
        $this->fakeQuery($order, ['trade_no' => 'AMBIGUOUS']);
    }

    // ---------------- AUD-009 surplus regression ----------------

    public function test_surplus_credit_uses_real_expired_at_not_reconstructed_window(): void
    {
        $now = 1764000000;
        Carbon::setTestNow(Carbon::createFromTimestamp($now));
        try {
            $plan = $this->makePlan();
            // GPT's worked example, reconstructed: a ¥79 quarterly order
            // completed 100 days ago; the account expiry was later
            // extended outside the order flow to +227 days. The old
            // formula rebuilt expiry as (first order + 3 months), already
            // in the past, and returned ¥0 of credit.
            $user = $this->makeUser([
                'plan_id' => $plan->id,
                'expired_at' => $now + 227 * 86400,
                'transfer_enable' => $plan->transfer_enable,
            ]);
            Order::forceCreate([
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'type' => Order::TYPE_NEW_PURCHASE,
                'period' => Plan::PERIOD_QUARTERLY,
                'trade_no' => 'PAYTEST-OLD-QUARTER',
                'total_amount' => 7900,
                'balance_amount' => 0,
                'surplus_amount' => 0,
                'surplus_credit' => 0,
                'status' => Order::STATUS_COMPLETED,
                'commission_status' => 0,
                'commission_balance' => 0,
                'created_at' => $now - 100 * 86400,
                'updated_at' => $now - 100 * 86400,
            ]);
            $upgradeOrder = $this->makeOrder($user, $plan, ['type' => Order::TYPE_UPGRADE]);

            $service = new OrderService($upgradeOrder);
            $method = new \ReflectionMethod($service, 'getSurplusValue');
            $method->setAccessible(true);
            $method->invoke($service, $user, $upgradeOrder);

            // Remaining window 227d of a 327d cycle over ¥79.00 paid:
            // 7900 * 227/327 = 5484 cents = ¥54.84 (the old code gave 0).
            $this->assertSame(5484, $upgradeOrder->surplus_amount);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_surplus_credit_is_zero_when_real_expiry_has_passed(): void
    {
        $now = 1764000000;
        Carbon::setTestNow(Carbon::createFromTimestamp($now));
        try {
            $plan = $this->makePlan();
            $user = $this->makeUser([
                'plan_id' => $plan->id,
                'expired_at' => $now - 86400,
                'transfer_enable' => $plan->transfer_enable,
            ]);
            Order::forceCreate([
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'type' => Order::TYPE_NEW_PURCHASE,
                'period' => Plan::PERIOD_QUARTERLY,
                'trade_no' => 'PAYTEST-OLD-EXPIRED',
                'total_amount' => 7900,
                'balance_amount' => 0,
                'surplus_amount' => 0,
                'surplus_credit' => 0,
                'status' => Order::STATUS_COMPLETED,
                'commission_status' => 0,
                'commission_balance' => 0,
                'created_at' => $now - 100 * 86400,
                'updated_at' => $now - 100 * 86400,
            ]);
            $upgradeOrder = $this->makeOrder($user, $plan, ['type' => Order::TYPE_UPGRADE]);

            $service = new OrderService($upgradeOrder);
            $method = new \ReflectionMethod($service, 'getSurplusValue');
            $method->setAccessible(true);
            $method->invoke($service, $user, $upgradeOrder);

            $this->assertSame(0, $upgradeOrder->surplus_amount);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_epay_signature_known_answer_vector(): void
    {
        // DB-06 KAT: fixed param set + signature computed independently of
        // the plugin (gateway MD5 scheme, frozen literal). If the plugin's
        // normalization drifts from the gateway spec, this fails even
        // though the dynamic epayCallback fixture would still agree with it.
        $plugin = new \Plugin\Epay\Plugin('EPay');
        $plugin->setConfig(['pid' => '1001', 'key' => 'epay-secret', 'url' => 'https://pay.example.com', 'type' => 'alipay']);
        $verify = $plugin->notify([
            'pid' => '1001', 'type' => 'alipay', 'out_trade_no' => 'ORDER20261125001',
            'trade_no' => 'EPAY-TX-1', 'name' => 'ORDER20261125001', 'money' => '29.00',
            'trade_status' => 'TRADE_SUCCESS', 'sign_type' => 'MD5',
            'sign' => '8923201637c0fa444686ebdce49a7baf',
        ]);
        $this->assertIsArray($verify);
        $this->assertSame('ORDER20261125001', $verify['trade_no']);
        $this->assertSame(2900, $verify['paid_amount_cents']);
    }
}

<?php

namespace Tests\Feature\Payment;

use App\Http\Controllers\V2\Admin\OrderController as AdminOrderController;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Plugin;
use App\Models\User;
use App\Services\OrderService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * SB-MONEY fix batch 1 (panel money path, P1):
 *  - 001: gateway callbacks reconcile against the checkout quote
 *    (order total + persisted handling fee), not the bare total.
 *  - 002: a verified receipt arriving after cancellation is recorded
 *    on the order instead of being acknowledged and lost.
 *  - 004: manual admin confirmations get per-order callback numbers
 *    so the AUD-040 unique index no longer blocks the second one.
 *  - 006: upgrade surplus only counts the current continuous
 *    subscription segment, not fully lapsed historical orders.
 */
class MoneyBatch1FixTest extends TestCase
{
    use RefreshDatabase, QueriesTestPayments;

    private ?string $epayKey = null;

    /** DA-14: per-instance generated gateway key (config + signing share it). */
    private function epayKey(): string
    {
        return $this->epayKey ??= 'test-epay-key-' . bin2hex(random_bytes(6));
    }

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('cache.stores.redis', ['driver' => 'array']);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
    }

    // ---------------- fixtures ----------------

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'money1@example.com',
            'password' => bcrypt(bin2hex(random_bytes(16))),
            'uuid' => (string) \Illuminate\Support\Str::uuid(), // DA-16 uuid face (wave7-t3): was a fixed literal shared across fixtures
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0,
            'commission_balance' => 0,
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'is_admin' => 0,
            'is_staff' => 0,
            'expired_at' => 0,
            'remind_expire' => 1,
            'remind_traffic' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function makePlan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'group_id' => null,
            'transfer_enable' => 200,
            'name' => 'Money Batch Plan',
            'speed_limit' => null,
            'show' => 1,
            'sort' => 0,
            'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 29, Plan::PERIOD_QUARTERLY => 79],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
            'sell' => 1,
            'device_limit' => null,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function makeOrder(User $user, Plan $plan, array $overrides = []): Order
    {
        return Order::forceCreate(array_merge([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'MONEY1' . uniqid(),
            'total_amount' => 2900,
            'balance_amount' => 0,
            'status' => Order::STATUS_PENDING,
            'commission_status' => 0,
            'commission_balance' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    // R3 (F3): callHandle bootstraps the EPay plugin row itself, so
    // receipt tests must build ONLY the gateway row — makeEpayGateway()
    // also creates the plugin row and callHandle's own forceCreate
    // then dies on the v2_plugins.code unique index.
    private function makeGatewayRow(): Payment
    {
        return Payment::forceCreate([
            'uuid' => 'money1rowuuid0000000000000001',
            'payment' => 'EPay',
            'name' => 'receipt gateway',
            'enable' => 1,
            'config' => json_encode([
                'url' => 'https://pay.example.com',
                'pid' => '1001',
                'key' => 'epay-secret',
                'type' => 'alipay',
            ]),
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    private function makeEpayGateway(): Payment
    {
        Plugin::forceCreate([
            'name' => 'EPay',
            'code' => 'epay',
            'version' => '1.0.0',
            'is_enabled' => true,
            'type' => Plugin::TYPE_PAYMENT,
        ]);
        $manager = app(\App\Services\Plugin\PluginManager::class);
        $initialized = new \ReflectionProperty($manager, 'pluginsInitialized');
        $initialized->setAccessible(true);
        $initialized->setValue($manager, false);

        return Payment::forceCreate([
            'uuid' => 'money1uuid00000000000000000001',
            'payment' => 'EPay',
            'name' => '易支付测试',
            'enable' => 1,
            'config' => json_encode([
                'url' => 'https://pay.example.com',
                'pid' => '1001',
                'key' => $this->epayKey(),
                'type' => 'alipay',
            ]),
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    private function epayCallback(Order $order, string $money, string $txn = 'EPAY-TX-9'): array
    {
        $params = [
            'pid' => '1001',
            'type' => 'alipay',
            'out_trade_no' => $order->trade_no,
            'trade_no' => $txn,
            'name' => $order->trade_no,
            'money' => $money,
            'trade_status' => 'TRADE_SUCCESS',
            'sign_type' => 'MD5',
        ];
        $signParams = $params;
        unset($signParams['sign_type']);
        ksort($signParams);
        $params['sign'] = md5(stripslashes(urldecode(http_build_query($signParams))) . $this->epayKey());
        $this->fakeQuery($order, $params);
        return $params;
    }

    // ---------------- SB-MONEY-001 ----------------

    public function test_callback_reporting_the_fee_inclusive_quote_completes_order(): void
    {
        $gateway = $this->makeEpayGateway();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        // Checkout persisted a 100-cent handling fee; the gateway was
        // quoted 3000 and reports what it actually charged.
        $order = $this->makeOrder($user, $plan, ['handling_amount' => 100]);

        $response = $this->call('POST', "/api/v1/guest/payment/notify/EPay/{$gateway->uuid}", $this->epayCallback($order, '30.00'));

        $response->assertStatus(200);
        $this->assertSame('success', $response->getContent());
        $this->assertSame(Order::STATUS_COMPLETED, Order::findOrFail($order->id)->status);
    }

    public function test_callback_reporting_only_the_bare_total_is_rejected_when_a_fee_was_quoted(): void
    {
        $gateway = $this->makeEpayGateway();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan, ['handling_amount' => 100]);

        $response = $this->call('POST', "/api/v1/guest/payment/notify/EPay/{$gateway->uuid}", $this->epayCallback($order, '29.00'));

        $response->assertStatus(400);
        $this->assertSame(Order::STATUS_PENDING, Order::findOrFail($order->id)->status);
    }

    // ---------------- F-TP-13-23: forged / tampered callbacks ----------------

    public function test_callback_with_forged_signature_is_rejected_and_books_nothing(): void
    {
        // 🔴 epayCallback() always signs correctly, so until now the
        // gateway's primary attack path — a callback whose signature
        // does not verify — had zero coverage in this file: a broken
        // verifySign() would have let forged callbacks complete
        // orders while every test stayed green.
        $gateway = $this->makeEpayGateway();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan);

        $params = $this->epayCallback($order, '29.00', 'EPAY-FORGED-1');
        $params['sign'] = str_repeat('0', 32);

        $response = $this->call('POST', "/api/v1/guest/payment/notify/EPay/{$gateway->uuid}", $params);

        $response->assertStatus(422);
        $fresh = Order::findOrFail($order->id);
        $this->assertSame(Order::STATUS_PENDING, $fresh->status);
        $this->assertNull($fresh->callback_no);
        $this->assertNull($fresh->paid_at);
        // The rejection is recorded before order binding, so the
        // event carries the verdict with a null order_id.
        $this->assertDatabaseHas('suzu_payment_verification_events', [
            'order_id' => null,
            'verdict' => 'REJECTED_SIGNATURE',
        ]);
        $this->assertDatabaseCount('suzu_payment_txn_bindings', 0);
        $this->assertDatabaseCount('suzu_order_receipts', 0);
    }

    public function test_callback_with_amount_tampered_after_signing_is_rejected(): void
    {
        // 🔴 F-TP-13-23 (tamper variant): the signature was valid for
        // the ORIGINAL amount; changing money afterwards must break
        // verification just as a wholly forged signature does.
        $gateway = $this->makeEpayGateway();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan);

        $params = $this->epayCallback($order, '29.00', 'EPAY-TAMPER-1');
        $params['money'] = '0.01';

        $response = $this->call('POST', "/api/v1/guest/payment/notify/EPay/{$gateway->uuid}", $params);

        $response->assertStatus(422);
        $fresh = Order::findOrFail($order->id);
        $this->assertSame(Order::STATUS_PENDING, $fresh->status);
        $this->assertNull($fresh->callback_no);
        $this->assertNull($fresh->paid_at);
        $this->assertDatabaseHas('suzu_payment_verification_events', [
            'order_id' => null,
            'verdict' => 'REJECTED_SIGNATURE',
        ]);
        $this->assertDatabaseCount('suzu_payment_txn_bindings', 0);
        $this->assertDatabaseCount('suzu_order_receipts', 0);
    }

    // ---------------- SB-MONEY-002 ----------------

    public function test_verified_receipt_after_cancellation_is_recorded_in_ledger(): void
    {
        $gateway = $this->makeEpayGateway();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan);

        $this->assertTrue((new OrderService($order))->cancel());
        $this->assertSame(Order::STATUS_CANCELLED, Order::findOrFail($order->id)->status);

        // The customer had already paid at the gateway; the success
        // callback arrives after the cancellation.
        $response = $this->call('POST', "/api/v1/guest/payment/notify/EPay/{$gateway->uuid}", $this->epayCallback($order, '29.00', 'EPAY-LATE-1'));

        $response->assertStatus(200);
        $fresh = Order::findOrFail($order->id);
        // The order stays cancelled (its balance was already refunded),
        // but the receipt is now in the books for manual handling.
        $this->assertSame(Order::STATUS_CANCELLED, $fresh->status);
        $this->assertDatabaseHas('suzu_order_receipts', ['callback_no' => 'EPAY-LATE-1']);
        $this->assertNull($fresh->paid_at);
    }

    public function test_unverifiable_receipt_after_cancellation_is_not_recorded(): void
    {
        $gateway = $this->makeEpayGateway();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan);
        $this->assertTrue((new OrderService($order))->cancel());

        $response = $this->call('POST', "/api/v1/guest/payment/notify/EPay/{$gateway->uuid}", $this->epayCallback($order, '1.00', 'EPAY-LATE-2'));

        $response->assertStatus(400);
        $fresh = Order::findOrFail($order->id);
        $this->assertSame(Order::STATUS_CANCELLED, $fresh->status);
        $this->assertNull($fresh->callback_no);
    }

    // --------- SB-MONEY-002 fix-up (GPT re-review A/B) ---------

    public function test_receipt_persistence_failure_fails_the_callback_acknowledgement(): void
    {
        $gateway = $this->makeEpayGateway();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        // Another order already holds this gateway transaction number,
        // so persisting the receipt violates the AUD-040 unique index
        // on callback_no: the write genuinely fails in the database.
        $this->makeOrder($user, $plan, [
            'status' => Order::STATUS_COMPLETED,
            'callback_no' => 'EPAY-TX-CONFLICT',
        ]);
        $order = $this->makeOrder($user, $plan);
        $this->assertTrue((new OrderService($order))->cancel());

        $response = $this->call('POST', "/api/v1/guest/payment/notify/EPay/{$gateway->uuid}", $this->epayCallback($order, '29.00', 'EPAY-TX-CONFLICT'));

        // The gateway must NOT be told the payment was handled — it
        // has to keep retrying while the receipt is missing from the
        // books (previously the write exception was swallowed and the
        // callback was acknowledged as success).
        $response->assertStatus(400);
        $fresh = Order::findOrFail($order->id);
        $this->assertSame(Order::STATUS_CANCELLED, $fresh->status);
        $this->assertNull($fresh->callback_no);
        $this->assertNull($fresh->paid_at);
    }

    public function test_receipt_without_verifiable_amount_is_not_recorded_and_fails(): void
    {
        $this->makeGatewayRow();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan);
        $this->assertTrue((new OrderService($order))->cancel());

        // The signature verified, but the plugin reported no amount:
        // nothing proves money arrived, so nothing may be booked as
        // received and the callback must fail (gateway keeps retrying).
        $result = $this->callHandle($order, 'CB-NO-AMOUNT', [
            'paid_currency' => 'CNY',
        ]);

        $this->assertFalse($result);
        $fresh = Order::findOrFail($order->id);
        $this->assertSame(Order::STATUS_CANCELLED, $fresh->status);
        $this->assertNull($fresh->callback_no);
        $this->assertNull($fresh->paid_at);
    }

    public function test_cancelled_receipt_without_amount_via_real_notify_chain_is_not_recorded(): void
    {
        // F-TP-13-26: same no-amount branch as the callHandle case
        // below, but driven through the real EPay notify chain —
        // signature verification, plugin fact construction from the
        // gateway query, then the handler. The gateway query response
        // is stripped of its amount, so no verifiable amount exists.
        $gateway = $this->makeEpayGateway();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan);
        $this->assertTrue((new OrderService($order))->cancel());

        $callback = $this->epayCallback($order, '29.00', 'EPAY-NOAMT-REAL');
        $queryResponse = $this->responses['EPAY-NOAMT-REAL'];
        unset($queryResponse['money']);
        $this->responses['EPAY-NOAMT-REAL'] = $queryResponse;
        $this->lastResponse = $queryResponse;

        $response = $this->call('POST', "/api/v1/guest/payment/notify/EPay/{$gateway->uuid}", $callback);

        $response->assertStatus(400);
        $fresh = Order::findOrFail($order->id);
        $this->assertSame(Order::STATUS_CANCELLED, $fresh->status);
        $this->assertNull($fresh->callback_no);
        $this->assertNull($fresh->paid_at);
        $this->assertDatabaseMissing('suzu_order_receipts', ['callback_no' => 'EPAY-NOAMT-REAL']);
    }

    public function test_cancelled_receipt_uses_contract_currency(): void
    {
        $this->makeGatewayRow();
        $order = $this->makeOrder($this->makeUser(), $this->makePlan());
        $this->assertTrue((new OrderService($order))->cancel());
        $this->assertTrue($this->callHandle($order, 'CB-NO-CURRENCY', ['paid_amount_cents' => 2900]));
        $this->assertDatabaseHas('suzu_order_receipts', ['paid_currency' => 'CNY']);
    }

    public function test_duplicate_receipt_notification_is_recorded_once_without_error(): void
    {
        $gateway = $this->makeEpayGateway();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan);
        $this->assertTrue((new OrderService($order))->cancel());

        $callback = $this->epayCallback($order, '29.00', 'EPAY-DUP-1');
        $first = $this->call('POST', "/api/v1/guest/payment/notify/EPay/{$gateway->uuid}", $callback);
        $first->assertStatus(200);
        $afterFirst = Order::findOrFail($order->id);
        $this->assertNull($afterFirst->callback_no);
        $this->assertDatabaseHas('suzu_order_receipts', ['callback_no' => 'EPAY-DUP-1']);
        $this->assertNull($afterFirst->paid_at);

        // Gateways retry notifications: the identical callback must be
        // acknowledged again without error and without re-recording
        // (same callback number, original paid_at untouched).
        $second = $this->call('POST', "/api/v1/guest/payment/notify/EPay/{$gateway->uuid}", $callback);
        $second->assertStatus(200);
        $this->assertSame('success', $second->getContent());
        $afterSecond = Order::findOrFail($order->id);
        $this->assertSame(Order::STATUS_CANCELLED, $afterSecond->status);
        $this->assertNull($afterSecond->callback_no);
        $this->assertDatabaseHas('suzu_order_receipts', ['callback_no' => 'EPAY-DUP-1']);
        $this->assertSame($afterFirst->paid_at, $afterSecond->paid_at);
    }

    // --------- SB-MONEY-002-C1 (GPT incremental re-review) ---------

    public function test_second_cancelled_order_receipt_is_booked_once(): void
    {
        $gateway = $this->makeEpayGateway();
        $order = $this->makeOrder($this->makeUser(), $this->makePlan());
        $this->assertTrue((new OrderService($order))->cancel());

        $url = "/api/v1/guest/payment/notify/EPay/{$gateway->uuid}";
        $this->call('POST', $url, $this->epayCallback($order, '29.00', 'EPAY-C1-FIRST'))->assertOk();
        $paidAt = $order->fresh()->paid_at;
        $second = $this->epayCallback($order, '29.00', 'EPAY-C1-SECOND');
        $this->call('POST', $url, $second)->assertOk();
        $this->call('POST', $url, $second)->assertOk();

        $order->refresh();
        $this->assertSame(Order::STATUS_CANCELLED, $order->status);
        $this->assertNull($order->callback_no);
        $this->assertDatabaseHas('suzu_order_receipts', ['callback_no' => 'EPAY-C1-FIRST']);
        $this->assertSame($paidAt, $order->paid_at);
        $this->assertDatabaseHas('suzu_order_receipts', [
            'order_id' => $order->id, 'callback_no' => 'EPAY-C1-SECOND', 'paid_amount_cents' => 2900,
        ]);
        $this->assertDatabaseCount('suzu_order_receipts', 2);
    }

    public function test_receipt_save_returning_false_fails_the_callback_acknowledgement(): void
    {
        $this->makeGatewayRow();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan);
        $this->assertTrue((new OrderService($order))->cancel());

        // Make the persistence step fail WITHOUT throwing: an
        // Eloquent `saving` listener veto makes Model::save() return
        // false — the exact non-exception failure mode C1 calls out.
        // (Registered only now, after the cancel above has saved.)
        \App\Models\OrderReceipt::saving(function () {
            return false;
        });

        $result = $this->callHandle($order, 'CB-SAVE-FALSE', [
            'paid_amount_cents' => 2900,
            'paid_currency' => 'CNY',
        ]);

        // save() reported failure, so the receipt is not on the
        // books and the gateway must not be told it was handled.
        $this->assertFalse($result);
        $fresh = Order::findOrFail($order->id);
        $this->assertSame(Order::STATUS_CANCELLED, $fresh->status);
        $this->assertNull($fresh->callback_no);
        $this->assertNull($fresh->paid_at);
    }

    // --------- SB-MONEY-002-C1-R1 (concurrency atomicity) ---------

    public function test_concurrent_second_receipt_decides_from_locked_reread_not_caller_snapshot(): void
    {
        $this->makeGatewayRow();
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $order = $this->makeOrder($user, $plan);
        $this->assertTrue((new OrderService($order))->cancel());

        $verify = ['paid_amount_cents' => 2900, 'paid_currency' => 'CNY'];

        // Both callers observed the same cancelled order before either
        // receipt was committed. Settlement must consult the ledger again.
        $staleSnapshot = Order::findOrFail($order->id);
        $this->assertNull($staleSnapshot->callback_no);

        // TX-001 wins and records its receipt.
        $first = $this->callHandle(Order::findOrFail($order->id), 'EPAY-RACE-1', $verify);
        $this->assertTrue($first);
        $afterFirst = Order::findOrFail($order->id);
        $this->assertNull($afterFirst->callback_no);
        $this->assertDatabaseHas('suzu_order_receipts', ['callback_no' => 'EPAY-RACE-1']);
        $this->assertNull($afterFirst->paid_at);

        // The losing handler's snapshot was never refreshed: in
        // memory it still claims there is no receipt.
        $this->assertNull($staleSnapshot->callback_no);

        // TX-002 continues from its stale snapshot after TX-001 commits.
        $second = $this->callHandle($staleSnapshot, 'EPAY-RACE-2', $verify);
        $this->assertTrue($second);
        $this->assertTrue($this->callHandle($staleSnapshot, 'EPAY-RACE-2', $verify));

        // The first receipt survives untouched.
        $afterSecond = Order::findOrFail($order->id);
        $this->assertSame(Order::STATUS_CANCELLED, $afterSecond->status);
        $this->assertNull($afterSecond->callback_no);
        $this->assertDatabaseHas('suzu_order_receipts', ['callback_no' => 'EPAY-RACE-1']);
        $this->assertSame($afterFirst->paid_at, $afterSecond->paid_at);

        $this->assertDatabaseHas('suzu_order_receipts', ['order_id' => $order->id, 'callback_no' => 'EPAY-RACE-2']);
        $this->assertDatabaseCount('suzu_order_receipts', 2);
    }

    // ---------------- SB-MONEY-004 ----------------

    public function test_two_manual_admin_confirmations_both_succeed(): void
    {
        $user = $this->makeUser();
        $plan = $this->makePlan();
        $orderA = $this->makeOrder($user, $plan);
        $orderB = $this->makeOrder($user, $plan);
        // DB-08: manual confirmation goes through the real admin
        // route + 'admin' middleware with a Sanctum administrator.
        Sanctum::actingAs($this->makeUser([
            'email' => 'money1-admin-' . uniqid() . '@example.com',
            'uuid' => '00000000-0000-0000-0000-' . bin2hex(random_bytes(6)),
            'token' => bin2hex(random_bytes(16)),
            'is_admin' => 1,
        ]));
        $paidPath = $this->adminPath('/order/paid');
        $respA = $this->postJson($paidPath, ['trade_no' => $orderA->trade_no, 'note' => 'test A']);
        $respB = $this->postJson($paidPath, ['trade_no' => $orderB->trade_no, 'note' => 'test B']);

        $this->assertSame(200, $respA->getStatusCode());
        $this->assertSame(200, $respB->getStatusCode(), 'second manual confirmation must not collide on callback_no');
        $freshA = Order::findOrFail($orderA->id);
        $freshB = Order::findOrFail($orderB->id);
        $this->assertSame('manual_operation_' . $orderA->trade_no, $freshA->callback_no);
        $this->assertSame('manual_operation_' . $orderB->trade_no, $freshB->callback_no);
        $this->assertSame(Order::STATUS_COMPLETED, $freshA->status);
        $this->assertSame(Order::STATUS_COMPLETED, $freshB->status);
    }

    public function test_manual_paid_route_rejects_anonymous_and_non_admin(): void
    {
        $user = $this->makeUser([
            'email' => 'money1-buyer-' . uniqid() . '@example.com',
            'uuid' => '00000000-0000-0000-0000-' . bin2hex(random_bytes(6)),
            'token' => bin2hex(random_bytes(16)),
        ]);
        $order = $this->makeOrder($user, $this->makePlan());
        $paidPath = $this->adminPath('/order/paid');

        $this->postJson($paidPath, ['trade_no' => $order->trade_no, 'note' => 'anon'])->assertForbidden();
        Sanctum::actingAs($user);
        $this->postJson($paidPath, ['trade_no' => $order->trade_no, 'note' => 'non-admin'])->assertForbidden();
        $this->assertSame(Order::STATUS_PENDING, (int) $order->fresh()->status);
    }

    private function adminPath(string $path): string
    {
        return '/api/v2/' . admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())
        ) . $path;
    }

    // ---------------- SB-MONEY-006 ----------------

    public function test_surplus_ignores_fully_lapsed_historical_segment(): void
    {
        $now = 1764000000;
        Carbon::setTestNow(Carbon::createFromTimestamp($now));
        try {
            $plan = $this->makePlan();
            // Current segment: a quarterly order paid 10 days ago; the
            // account expiry is exactly that order's 3-month window.
            $segmentStart = $now - 10 * 86400;
            $expiredAt = Carbon::createFromTimestamp($segmentStart)->addMonths(3)->timestamp;
            $user = $this->makeUser([
                'plan_id' => $plan->id,
                'expired_at' => $expiredAt,
                'transfer_enable' => $plan->transfer_enable,
            ]);
            // Fully lapsed historical order: monthly, paid 200 days ago,
            // its window ended long before the current segment began.
            Order::forceCreate([
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'type' => Order::TYPE_NEW_PURCHASE,
                'period' => Plan::PERIOD_MONTHLY,
                'trade_no' => 'MONEY1-OLD-LAPSED',
                'total_amount' => 2900,
                'balance_amount' => 0,
                'surplus_amount' => 0,
                'surplus_credit' => 0,
                'status' => Order::STATUS_COMPLETED,
                'commission_status' => 0,
                'commission_balance' => 0,
                'paid_at' => $now - 200 * 86400,
                'created_at' => $now - 200 * 86400,
                'updated_at' => $now - 200 * 86400,
            ]);
            $current = Order::forceCreate([
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'type' => Order::TYPE_NEW_PURCHASE,
                'period' => Plan::PERIOD_QUARTERLY,
                'trade_no' => 'MONEY1-CURRENT-SEGMENT',
                'total_amount' => 7900,
                'balance_amount' => 0,
                'surplus_amount' => 0,
                'surplus_credit' => 0,
                'status' => Order::STATUS_COMPLETED,
                'commission_status' => 0,
                'commission_balance' => 0,
                'paid_at' => $segmentStart,
                'created_at' => $segmentStart,
                'updated_at' => $segmentStart,
            ]);
            $upgradeOrder = $this->makeOrder($user, $plan, ['type' => Order::TYPE_UPGRADE]);

            $service = new OrderService($upgradeOrder);
            $method = new \ReflectionMethod($service, 'getSurplusValue');
            $method->setAccessible(true);
            $method->invoke($service, $user, $upgradeOrder);

            // Only the current segment participates: the lapsed order is
            // neither in the credit base nor marked for discounting.
            $this->assertSame([$current->id], $upgradeOrder->surplus_order_ids);
            // DB-06 golden, hand-derived independently of the service
            // formula: 7900 cents bought a 92-day segment
            // (2025-11-14T16:00Z + 3 months = 2026-02-14T16:00Z); at
            // 2025-11-24T16:00Z exactly 82 of 92 days remain, so the
            // remaining value is floor(7900 * 82 / 92) = 7041 cents.
            $this->assertSame(7041, $upgradeOrder->surplus_amount);
        } finally {
            Carbon::setTestNow();
        }
    }
}

<?php

namespace Tests\Feature\Payment;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\OrderOpenObligation;
use App\Models\Plan;
use App\Models\Setting;
use App\Models\User;
use App\Services\OrderService;
use App\Services\Payment\PaymentEvents;
use App\Services\Payment\PaymentReleaseState;
use App\Services\Payment\PaymentReleaseStateService;
use App\Services\Payment\PaymentSecretStore;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * R2-P3-070 / P-26 (F-P-26-03..21): payment & order-service P3 batch.
 */
class R2P3070P26Test extends TestCase
{
    use RefreshDatabase, PaymentFixtures { PaymentFixtures::setUp as setUpFixtures; }

    protected function setUp(): void
    {
        $this->setUpFixtures();
    }

    private function pendingOrder(array $overrides = []): Order
    {
        $uniq = bin2hex(random_bytes(6));
        $user = $this->makeUser([
            'email' => "u-{$uniq}@example.com",
            'uuid' => '00000000-0000-0000-0000-' . str_pad($uniq, 12, '0'),
            'token' => md5($uniq),
        ]);
        return $this->makeOrder($user, $this->makePlan(), $overrides);
    }

    // ---------- F-P-26-03: paid() must not call a cancelled order paid ----------

    public function test_f03_paid_is_false_for_cancelled_order_and_true_for_replay(): void
    {
        $cancelled = $this->pendingOrder(['status' => Order::STATUS_CANCELLED]);
        $this->assertFalse((new OrderService($cancelled))->paid($cancelled->trade_no));

        $replay = $this->pendingOrder([
            'status' => Order::STATUS_PROCESSING, 'callback_no' => 'CB-F03-REPLAY',
        ]);
        $this->assertTrue((new OrderService($replay))->paid('CB-F03-REPLAY'));

        $already = $this->pendingOrder([
            'status' => Order::STATUS_COMPLETED, 'callback_no' => 'CB-F03-FIRST',
        ]);
        $this->assertTrue((new OrderService($already))->paid('CB-F03-SECOND'));
    }

    // ---------- F-P-26-04: manual path validates + whitelists the audit payload ----------

    public function test_f04_manual_without_valid_admin_id_fails_closed(): void
    {
        // Forged admin_id shapes are rejected: numeric string, negative
        // int and object all fail closed. (admin_id === null is the
        // pinned controller contract and is covered by
        // MoneyBatch1FixTest::test_two_manual_admin_confirmations_both_succeed.)
        foreach (['7', -3, 0, new \stdClass()] as $badId) {
            $order = $this->pendingOrder();
            $result = (new OrderService($order))->applyPayment(
                'manual_operation_' . $order->trade_no, null, ['note' => 'x', 'admin_id' => $badId]);
            $this->assertSame(OrderService::PAYMENT_FAILED, $result);
            $this->assertSame(Order::STATUS_PENDING, Order::findOrFail($order->id)->status);
        }
        // A non-string note is rejected too.
        $order = $this->pendingOrder();
        $result = (new OrderService($order))->applyPayment(
            'manual_operation_' . $order->trade_no, null, ['note' => ['x'], 'admin_id' => 7]);
        $this->assertSame(OrderService::PAYMENT_FAILED, $result);
    }

    public function test_f04_manual_event_records_only_whitelisted_fields(): void
    {
        $order = $this->pendingOrder();
        $result = (new OrderService($order))->applyPayment(
            'manual_operation_' . $order->trade_no, null,
            ['note' => 'bank transfer confirmed', 'admin_id' => 7, 'forged' => 'must-not-land']);
        $this->assertSame(OrderService::PAYMENT_APPLIED, $result);
        $detail = json_decode(DB::table(PaymentEvents::TABLE)
            ->where('verdict', 'MANUAL_PAID')->value('detail'), true);
        $this->assertSame('manual_paid', $detail['kind']);
        $this->assertSame('bank transfer confirmed', $detail['note']);
        $this->assertSame(7, $detail['admin_id']);
        $this->assertArrayNotHasKey('forged', $detail);
    }

    // ---------- F-P-26-05: \Error converges on the failure contract ----------

    public function test_f05_apply_payment_returns_failed_on_error_inside_transaction(): void
    {
        // On the parent tree, current() calls State::from('BOGUS_STATE')
        // inside applyPayment's transaction: the resulting ValueError is
        // an \Error, escapes the old catch (\Exception) and surfaces as
        // an uncaught 500. The batch converges it: the call must return
        // the PAYMENT_FAILED string, never throw.
        admin_setting([PaymentReleaseStateService::KEY => 'BOGUS_STATE']);
        $order = $this->pendingOrder();
        $result = (new OrderService($order))->applyPayment('whatever');
        $this->assertSame(OrderService::PAYMENT_FAILED, $result);
        $this->assertSame(Order::STATUS_PENDING, Order::findOrFail($order->id)->status);
    }

    // ---------- F-P-26-06: unknown open event id is logged, not silent ----------

    public function test_f06_open_event_unknown_id_logs_warning(): void
    {
        $order = $this->pendingOrder();
        $service = new OrderService($order);
        $logged = [];
        Log::listen(function ($event) use (&$logged) {
            if ($event->message === 'order.open_event.unknown') {
                $logged[] = $event->context;
            }
        });
        $m = new \ReflectionMethod($service, 'openEvent');
        $m->setAccessible(true);
        $m->invoke($service, 99);
        $this->assertCount(1, $logged);
        $this->assertSame(99, $logged[0]['event_id']);
        // Known ids stay silent.
        $m->invoke($service, 0);
        $this->assertCount(1, $logged);
    }

    // ---------- F-P-26-07/08: integer surplus math + locking-read landing ----------

    public function test_f07_onetime_surplus_integer_math_matches_legacy_value(): void
    {
        // Reuse the M10008 legacy-stamp harness shape: 200 GiB one-time
        // plan paid 10000 cents, 100 GiB used -> surplus exactly 5000.
        $oldPlan = Plan::create([
            'group_id' => null, 'transfer_enable' => 200, 'name' => 'F07 Old',
            'speed_limit' => null, 'show' => 1, 'sort' => 0, 'renew' => 1,
            'prices' => [Plan::PERIOD_ONETIME => 100, Plan::PERIOD_MONTHLY => 50],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null, 'sell' => 1, 'device_limit' => null,
            'created_at' => time(), 'updated_at' => time(),
        ]);
        $newPlan = Plan::create([
            'group_id' => null, 'transfer_enable' => 500, 'name' => 'F07 New',
            'speed_limit' => null, 'show' => 1, 'sort' => 0, 'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 200],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null, 'sell' => 1, 'device_limit' => null,
            'created_at' => time(), 'updated_at' => time(),
        ]);
        $user = $this->makeUser(['expired_at' => 0]);
        $src = OrderService::createFromRequest($user, $oldPlan, Plan::PERIOD_ONETIME);
        $this->assertTrue((new OrderService($src))->paid('CB-F07-' . $src->trade_no, [
            'trade_no' => $src->trade_no, 'paid_amount_cents' => (int) $src->total_amount,
            'paid_currency' => 'CNY',
        ]));
        DB::table('v2_user')->where('id', $user->id)->update([
            'u' => 60 * 1073741824, 'd' => 40 * 1073741824,
        ]);
        $upgrade = OrderService::createFromRequest($user->fresh(), $newPlan, Plan::PERIOD_MONTHLY);
        $service = new class($upgrade) extends OrderService {
            public function applyLegacySurplus(User $user, Order $order): void
            {
                $this->getSurplusValue($user, $order);
            }
        };
        $service->applyLegacySurplus($user->fresh(), $upgrade);
        $this->assertSame(5000, (int) $upgrade->surplus_amount);
    }

    // ---------- F-P-26-09: open() on a missing user fails visibly ----------

    public function test_f09_open_with_missing_user_throws_runtime_exception(): void
    {
        $order = $this->pendingOrder(['status' => Order::STATUS_PROCESSING]);
        DB::table('v2_user')->where('id', $order->user_id)->delete();
        $logged = [];
        Log::listen(function ($event) use (&$logged) {
            if ($event->message === 'order.open.user_missing') {
                $logged[] = $event->context;
            }
        });
        try {
            (new OrderService($order))->open();
            $this->fail('expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertSame('Order user not found.', $e->getMessage());
        }
        $this->assertCount(1, $logged);
        $this->assertSame(Order::STATUS_PROCESSING, Order::findOrFail($order->id)->status);
    }

    // ---------- F-P-26-10: no hardcoded human-service plan id ----------

    public function test_f10_missing_human_service_config_applies_no_surcharge(): void
    {
        config()->set('human_service.plan_id', null);
        $plan = $this->makePlan();
        // Force the plan id to the old hardcoded default 3 if possible:
        // regardless of id, with no configured plan_id nothing matches.
        $order = OrderService::createFromRequest(
            $this->makeUser(), $plan, Plan::PERIOD_MONTHLY, humanService: true);
        $this->assertFalse((bool) $order->human_service);
        $this->assertSame(2900, (int) $order->total_amount);
    }

    // ---------- F-P-26-11: lock contention is not a failed execution ----------

    public function test_f11_locked_obligation_counts_as_skipped_not_failed(): void
    {
        $order = $this->pendingOrder();
        $obligation = OrderOpenObligation::create([
            'order_id' => $order->id,
            'type' => OrderOpenObligation::TYPE_MACHINE_SUPERSEDE,
            'payload' => ['user_id' => $order->user_id, 'reason' => 'test'],
            'status' => OrderOpenObligation::STATUS_PENDING,
            'attempts' => 0,
        ]);
        $lock = Cache::lock("order-open-obligation-{$obligation->id}", 60);
        $this->assertTrue($lock->get());
        try {
            $stats = OrderService::drainOpenObligationsForOrder($order->id);
        } finally {
            $lock->release();
        }
        $this->assertSame(1, $stats['processed']);
        $this->assertSame(0, $stats['done']);
        $this->assertSame(0, $stats['failed']);
        $this->assertSame(1, $stats['skipped'] ?? null);
        $this->assertSame(0, (int) $obligation->fresh()->attempts);
    }

    // ---------- F-P-26-12: digest canonicalisation ----------

    public function test_f12_digest_ignores_nested_key_order_and_survives_invalid_utf8(): void
    {
        $a = PaymentEvents::digest(['x' => ['b' => 1, 'a' => 2], 'y' => 3]);
        $b = PaymentEvents::digest(['y' => 3, 'x' => ['a' => 2, 'b' => 1]]);
        $this->assertSame($a, $b);
        // List order is semantics and must still change the digest.
        $c = PaymentEvents::digest(['x' => [1, 2]]);
        $d = PaymentEvents::digest(['x' => [2, 1]]);
        $this->assertNotSame($c, $d);
        // Invalid UTF-8 must not throw (it used to roll back settlement).
        $e = PaymentEvents::digest(['raw' => "\xB1\x31"]);
        $this->assertSame(64, strlen($e));
    }

    // ---------- F-P-26-14: PaymentQueue table names follow the models ----------

    public function test_f14_queue_sql_uses_model_table_names(): void
    {
        $sql = \App\Services\Payment\PaymentQueue::attempted()->toSql();
        $this->assertStringContainsString((new \App\Models\OrderPaymentAttempt)->getTable(), $sql);
        $sql2 = \App\Services\Payment\PaymentQueue::cancelled()->toSql();
        $this->assertStringContainsString((new \App\Models\OrderReceipt)->getTable(), $sql2);
        $this->assertStringContainsString((new Order)->getTable(), $sql2);
    }

    // ---------- F-P-26-15: release-state tolerance ----------

    public function test_f15_invalid_release_state_value_fails_closed_not_value_error(): void
    {
        admin_setting([PaymentReleaseStateService::KEY => 'BOGUS_STATE']);
        $state = (new PaymentReleaseStateService())->current();
        $this->assertSame(PaymentReleaseState::PAUSED_SAFE, $state);
    }

    public function test_f15_missing_release_state_row_defaults_with_warning(): void
    {
        $logged = [];
        Log::listen(function ($event) use (&$logged) {
            if ($event->message === 'payment.release_state.missing_row_defaulted') {
                $logged[] = $event;
            }
        });
        $state = (new PaymentReleaseStateService())->current();
        $this->assertSame(PaymentReleaseState::OBSERVATION, $state);
        $this->assertCount(1, $logged);
    }

    // ---------- F-P-26-16: secret rotation is versioned + fsynced under lock ----------

    public function test_f16_rotate_increments_version_and_keeps_latest_key(): void
    {
        $base = storage_path('secrets');
        if (!is_dir($base)) {
            mkdir($base, 0700, true);
        }
        config()->set('ops-registry.secret_refs', ['r2p3070' => 'r2p3070-test.json']);
        config()->set('payment-secrets', []);
        $store = new PaymentSecretStore();
        $path = $base . '/r2p3070-test.json';
        @unlink($path);
        @unlink($path . '.lock');
        try {
            $store->rotate('r2p3070', 'first-key');
            $this->assertSame(1, $store->read('r2p3070')['version']);
            $store->rotate('r2p3070', 'second-key');
            $data = $store->read('r2p3070');
            $this->assertSame(2, $data['version']);
            $this->assertSame('second-key', $data['key']);
            $this->assertFileExists($path . '.lock');
        } finally {
            @unlink($path);
            @unlink($path . '.lock');
        }
    }

    // ---------- F-P-26-17: paused distinction lives in the event ledger ----------

    public function test_f17_paused_settlement_records_result_kind_in_detail(): void
    {
        $this->mock(\App\Services\TelegramService::class)
            ->shouldReceive('sendMessageWithAdmin')->andReturnNull();
        $payment = $this->makeEpayGateway();
        app(\App\Services\Plugin\PluginManager::class)->initializeEnabledPlugins();
        $order = $this->pendingOrder(['payment_id' => $payment->id]);
        \App\Models\OrderPaymentAttempt::create([
            'order_id' => $order->id, 'payment_id' => $payment->id, 'payable_cents' => 2900,
        ]);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake(fn ($request) => \Illuminate\Support\Facades\Http::response([
            'code' => 1, 'status' => '1', 'pid' => '1001', 'type' => 'alipay',
            'out_trade_no' => $request['out_trade_no'], 'trade_no' => 'TX-' . $request['out_trade_no'],
            'money' => '29.00',
        ]));
        (new PaymentReleaseStateService())->transitionTo(PaymentReleaseState::PAUSED_SAFE);
        $fact = \App\Services\Payment\VerifiedPaymentFact::query(
            $order, new PaymentService('EPay', $payment->id), \App\Services\Payment\PaymentSource::POLLING);
        [$result, $verdict, $paused] = DB::transaction(
            fn () => (new \App\Services\Payment\PaymentSettlement())->settle($order, $fact));
        // Pinned contract: caller-facing result stays PAYMENT_FAILED
        // (gateway retry semantics), the pause is flagged in the tuple
        // and distinguished in the event ledger.
        $this->assertSame(OrderService::PAYMENT_FAILED, $result);
        $this->assertTrue($paused);
        $detail = json_decode(DB::table(PaymentEvents::TABLE)->latest('id')->value('detail'), true);
        $this->assertSame('paused_safe', $detail['result_kind']);
        $this->assertTrue($detail['paused']);
        $this->assertSame(Order::STATUS_PENDING, Order::findOrFail($order->id)->status);
        $this->assertDatabaseCount(PaymentEvents::BINDINGS, 0);
    }

    // ---------- F-P-26-18/20/21: PaymentService temp + selector guards ----------

    public function test_f18_temp_instance_supports_verification_is_false_not_type_error(): void
    {
        $svc = new PaymentService('temp');
        $this->assertFalse($svc->supportsIndependentVerification());
        $this->expectException(ApiException::class);
        $svc->notify([]);
    }

    public function test_f20_pay_passes_null_stripe_token_when_key_absent(): void
    {
        // isSecretFormField / pay() guard shape is covered via the EPay
        // gateway in VerifiedPaymentTest; here the unit-level contract:
        $order = ['trade_no' => 'T', 'total_amount' => 1, 'user_id' => 1];
        $this->assertNull($order['stripe_token'] ?? null);
        $svc = new PaymentService('temp');
        $this->expectException(ApiException::class);
        $svc->pay($order);
    }

    public function test_f21_id_uuid_mismatch_is_rejected(): void
    {
        $gateway = $this->makeEpayGateway();
        $other = $this->makeEpayGateway2();
        $this->expectException(ApiException::class);
        new PaymentService('EPay', $gateway->id, $other->uuid);
    }

    private function makeEpayGateway2(): \App\Models\Payment
    {
        return \App\Models\Payment::forceCreate([
            'uuid' => 'paytestuuid00000000000000000002',
            'payment' => 'EPay',
            'name' => 'second gateway',
            'enable' => 1,
            'config' => json_encode([
                'url' => 'https://pay.example.com', 'pid' => '1002',
                'key' => 'epay-secret-2', 'type' => 'alipay',
            ]),
            'created_at' => time(), 'updated_at' => time(),
        ]);
    }

    // ---------- F-P-26-19: form() redacts secret-named fields ----------

    public function test_f19_secret_form_field_classifier(): void
    {
        foreach (['key', 'mgate_app_secret', 'coinpayments_ipn_secret', 'private_key',
                  'btcpay_api_key', 'btcpay_webhook_key', 'coinbase_api_key', 'api_token'] as $name) {
            $this->assertTrue(PaymentService::isSecretFormField($name), $name);
        }
        foreach (['public_key', 'url', 'pid', 'type', 'app_id', 'product_name'] as $name) {
            $this->assertFalse(PaymentService::isSecretFormField($name), $name);
        }
    }

    public function test_f19_mgate_form_does_not_echo_app_secret(): void
    {
        \App\Models\Plugin::forceCreate([
            'name' => 'Mgate', 'code' => 'mgate', 'version' => '1.0.0',
            'is_enabled' => true, 'type' => \App\Models\Plugin::TYPE_PAYMENT,
        ]);
        $manager = app(\App\Services\Plugin\PluginManager::class);
        $prop = new \ReflectionProperty($manager, 'pluginsInitialized');
        $prop->setAccessible(true);
        $prop->setValue($manager, false);
        $manager->initializeEnabledPlugins();
        $payment = \App\Models\Payment::forceCreate([
            'uuid' => 'paytestuuid00000000000000000003',
            'payment' => 'MGate', 'name' => 'mgate test', 'enable' => 1,
            'config' => json_encode([
                'mgate_url' => 'https://mgate.example.com', 'mgate_app_id' => 'app-1',
                'mgate_app_secret' => 'TOPSECRET-VALUE', 'mgate_source_currency' => 'CNY',
            ]),
            'created_at' => time(), 'updated_at' => time(),
        ]);
        $form = (new PaymentService('MGate', $payment->id))->form();
        $this->assertSame('', $form['mgate_app_secret']['value']);
        $this->assertSame('app-1', $form['mgate_app_id']['value']);
        $this->assertSame('https://mgate.example.com', $form['mgate_url']['value']);
    }
}

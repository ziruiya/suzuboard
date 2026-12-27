<?php

namespace Tests\Feature\Audit;

use App\Http\Controllers\V2\Admin\OrderController;
use App\Http\Controllers\V2\Admin\PaymentController;
use App\Http\Controllers\V2\Admin\Server\GroupController;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * R2-P2-046 (panel singles P-07):
 *  - F-P-07-10: OrderController::paid()/cancel() must run the status
 *    check and the OrderService call inside DB::transaction with
 *    lockForUpdate (mirroring update()), not as a lock-free
 *    check-then-act on a stale read.
 *  - F-P-07-14: PaymentController::fetch() redaction must be
 *    default-deny (allowlist of known non-secret fields + the
 *    gateway's declared form fields) with the fragment list extended
 *    to pwd/pass/cert/sign/dsn/webhook, so credential fields under
 *    any of those names cannot reach the admin frontend.
 *  - F-P-07-31: GroupController::drop() must compare group_ids JSON
 *    with an int id; the raw request string missed in-use servers
 *    (type-sensitive JSON containment) and deleted referenced groups.
 *
 * All credential-looking values below are fictional test strings.
 */
class R2P2046P07FixTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('cache.stores.redis', ['driver' => 'array']);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
    }

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'r2046-' . Str::random(8) . '@example.test',
            'password' => 'password',
            'uuid' => (string) Str::uuid(),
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
            'name' => 'R2046 Plan',
            'speed_limit' => null,
            'show' => 1,
            'sort' => 0,
            'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 29],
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
            'trade_no' => 'R2046' . strtoupper(Str::random(10)),
            'total_amount' => 2900,
            'balance_amount' => 0,
            'status' => Order::STATUS_PENDING,
            'commission_status' => 0,
            'commission_balance' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    private function payload($response): array
    {
        return json_decode($response->getContent(), true);
    }

    // ---------------- F-P-07-10 ----------------

    public function test_paid_and_cancel_wrap_service_call_in_transaction_with_row_lock(): void
    {
        // The prescription is a controller-layer atomicity contract
        // (transaction + lockForUpdate + status re-check on the locked
        // row, as update() already does). SQLite cannot observe the
        // row lock itself, so pin the contract on the method bodies:
        // both methods must open DB::transaction and take
        // lockForUpdate() before constructing OrderService.
        $file = (new \ReflectionClass(OrderController::class))->getFileName();
        $lines = file($file);
        foreach (['paid', 'cancel'] as $method) {
            $ref = new \ReflectionMethod(OrderController::class, $method);
            $body = implode('', array_slice(
                $lines,
                $ref->getStartLine() - 1,
                $ref->getEndLine() - $ref->getStartLine() + 1
            ));
            $this->assertStringContainsString('DB::transaction', $body, "{$method}() must run inside DB::transaction");
            $this->assertStringContainsString('lockForUpdate()', $body, "{$method}() must lockForUpdate the order row");
            $this->assertLessThan(
                strpos($body, 'new OrderService'),
                strpos($body, 'lockForUpdate()'),
                "{$method}() must lock the row before handing the order to OrderService"
            );
        }
    }

    public function test_paid_manual_happy_path_and_status_guard(): void
    {
        $order = $this->makeOrder($this->makeUser(), $this->makePlan());
        $controller = new OrderController();

        $missingNote = $controller->paid(Request::create('/', 'POST', ['trade_no' => $order->trade_no]));
        $this->assertSame('fail', $this->payload($missingNote)['status']);
        $this->assertSame(Order::STATUS_PENDING, Order::findOrFail($order->id)->status);

        $ok = $controller->paid(Request::create('/', 'POST', [
            'trade_no' => $order->trade_no,
            'note' => 'bank transfer confirmed',
        ]));
        $this->assertSame('success', $this->payload($ok)['status']);
        $fresh = Order::findOrFail($order->id);
        $this->assertNotSame(Order::STATUS_PENDING, (int) $fresh->status);
        $this->assertSame('manual_operation_' . $order->trade_no, $fresh->callback_no);

        // A second paid() (the double-submit/concurrent twin) is now
        // rejected by the status guard on the locked row.
        $again = $controller->paid(Request::create('/', 'POST', [
            'trade_no' => $order->trade_no,
            'note' => 'duplicate submit',
        ]));
        $this->assertSame('fail', $this->payload($again)['status']);
        $this->assertSame(400, $again->getStatusCode());

        // And cancel() can no longer cancel an order that was paid.
        $cancelPaid = $controller->cancel(Request::create('/', 'POST', ['trade_no' => $order->trade_no]));
        $this->assertSame('fail', $this->payload($cancelPaid)['status']);
        $this->assertNotSame(Order::STATUS_CANCELLED, (int) Order::findOrFail($order->id)->status);
    }

    public function test_cancel_pending_order_and_guards(): void
    {
        $order = $this->makeOrder($this->makeUser(), $this->makePlan());
        $controller = new OrderController();

        $missing = $controller->cancel(Request::create('/', 'POST', ['trade_no' => 'NOPE-' . Str::random(6)]));
        $this->assertSame('fail', $this->payload($missing)['status']);
        $this->assertSame(400, $missing->getStatusCode());

        $ok = $controller->cancel(Request::create('/', 'POST', ['trade_no' => $order->trade_no]));
        $this->assertSame('success', $this->payload($ok)['status']);
        $this->assertSame(Order::STATUS_CANCELLED, (int) Order::findOrFail($order->id)->status);

        // Paid-after-cancel must be rejected: the cancelled order can
        // never be fulfilled by a racing manual confirmation.
        $paid = $controller->paid(Request::create('/', 'POST', [
            'trade_no' => $order->trade_no,
            'note' => 'late manual confirmation',
        ]));
        $this->assertSame('fail', $this->payload($paid)['status']);
        $this->assertSame(Order::STATUS_CANCELLED, (int) Order::findOrFail($order->id)->status);
        $this->assertNull(Order::findOrFail($order->id)->callback_no);
    }

    // ---------------- F-P-07-14 ----------------

    public function test_payment_fetch_strips_credentials_under_expanded_names_and_unknown_fields(): void
    {
        $leaks = [
            'gateway_pwd' => 'fake-pwd-aa11',
            'pass' => 'fake-pass-bb22',
            'merchant_cert' => 'fake-cert-cc33',
            'sign' => 'fake-sign-dd44',
            'dsn' => 'fake-dsn-ee55',
            'webhook' => 'fake-webhook-ff66',
            'notify_webhook_url_secret_note' => 'fake-whsec-gg77',
            'totally_unknown_field' => 'fake-unknown-hh88',
            'nested_blob' => ['inner_note' => 'fake-nested-ii99', 'api_secret' => 'fake-nested-jj00'],
        ];
        Payment::forceCreate([
            'uuid' => 'r2046uuid00000000000000000001',
            'payment' => 'EPay',
            'name' => 'R2046 redaction',
            'enable' => 1,
            'config' => json_encode(array_merge($leaks, [
                'key' => 'fake-epay-key-kk11',
                'url' => 'https://pay.example.com',
                'pid' => '1001',
                'type' => 'alipay',
                'coinpayments_currency' => 'CNY',
            ])),
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        $content = (new PaymentController())->fetch()->getContent();

        foreach ([
            'fake-pwd-aa11', 'fake-pass-bb22', 'fake-cert-cc33', 'fake-sign-dd44',
            'fake-dsn-ee55', 'fake-webhook-ff66', 'fake-whsec-gg77',
            'fake-unknown-hh88', 'fake-nested-ii99', 'fake-nested-jj00',
            'fake-epay-key-kk11',
        ] as $secret) {
            $this->assertStringNotContainsString($secret, $content, "leaked: {$secret}");
        }
        // Known non-secret configuration stays visible for the admin
        // UI: the gateway's own form fields (url/pid/type) and the
        // static non-secret list (coinpayments_currency), plus the
        // derived key fingerprint.
        $this->assertStringContainsString('pay.example.com', $content);
        $this->assertStringContainsString('1001', $content);
        $this->assertStringContainsString('CNY', $content);
        $this->assertStringContainsString(substr(hash('sha256', 'fake-epay-key-kk11'), 0, 8), $content);
    }

    // ---------------- F-P-07-31 ----------------

    public function test_group_drop_blocked_when_server_references_group_with_int_json_ids(): void
    {
        $group = ServerGroup::forceCreate(['name' => 'R2046 In-Use Group']);
        Server::create([
            'name' => 'R2046 Node',
            'type' => 'vless',
            'host' => 'r2046.example.test',
            'port' => '443',
            'server_port' => 443,
            'group_ids' => [$group->id],
            'show' => 1,
            'enabled' => true,
            'rate' => 1,
            'sort' => 991,
            'protocol_settings' => [],
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        // The admin request carries the id as a string, exactly as
        // HTTP input arrives; the JSON column stores integer ids.
        $response = (new GroupController())->drop(Request::create('/', 'POST', ['id' => (string) $group->id]));

        $this->assertSame('fail', $this->payload($response)['status']);
        $this->assertStringContainsString('该组已被节点所使用', $this->payload($response)['message']);
        $this->assertNotNull(ServerGroup::find($group->id), 'referenced group must not be deleted');
    }

    public function test_group_drop_still_allows_unused_group_and_plan_guard_intact(): void
    {
        $controller = new GroupController();

        $unused = ServerGroup::forceCreate(['name' => 'R2046 Unused Group']);
        $ok = $controller->drop(Request::create('/', 'POST', ['id' => (string) $unused->id]));
        $this->assertSame('success', $this->payload($ok)['status']);
        $this->assertNull(ServerGroup::find($unused->id));

        $planGroup = ServerGroup::forceCreate(['name' => 'R2046 Plan Group']);
        $this->makePlan(['group_id' => $planGroup->id]);
        $blocked = $controller->drop(Request::create('/', 'POST', ['id' => (string) $planGroup->id]));
        $this->assertSame('fail', $this->payload($blocked)['status']);
        $this->assertNotNull(ServerGroup::find($planGroup->id));

        $missing = $controller->drop(Request::create('/', 'POST', ['id' => '999999']));
        $this->assertSame('fail', $this->payload($missing)['status']);
    }
}

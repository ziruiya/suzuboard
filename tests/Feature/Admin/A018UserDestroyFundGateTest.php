<?php

namespace Tests\Feature\Admin;

use App\Models\CommissionLog;
use App\Models\InviteCode;
use App\Models\Order;
use App\Models\Plan;
use App\Models\StatUser;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Plugin\HookManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * M05-C-025 (A01-8): verifies Admin\UserController::destroy() pre-delete fund
 * & financial-record gate, itemized refusal messages, hook semantics, full
 * history preservation on refusal, and unchanged cascade deletion when clean.
 */
class A018UserDestroyFundGateTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        // F-TP-01-04: hooks registered via the static HookManager facade must
        // not outlive the test that registered them.
        $this->unregisterDestroyHooks();
        parent::tearDown();
    }

    private function unregisterDestroyHooks(): void
    {
        HookManager::remove('admin.user.destroy.before');
        HookManager::remove('admin.user.destroy.after');
    }

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'destroy-gate-' . Str::random(8) . '@example.test',
            'password' => 'hashed-secret-pw',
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

    private function makePlan(): Plan
    {
        return Plan::create([
            'name' => 'Destroy Gate Plan',
            'transfer_enable' => 100,
            'show' => 1,
            'sell' => 1,
            'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 1000],
        ]);
    }

    private function makeOrder(User $user, Plan $plan, int $status): Order
    {
        return Order::forceCreate([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'A018ORD' . Str::upper(Str::random(10)),
            'total_amount' => 1000,
            'status' => $status,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    private function seedAuxiliaryRows(User $user): void
    {
        InviteCode::forceCreate([
            'user_id' => $user->id,
            'code' => Str::random(12),
            'status' => InviteCode::STATUS_UNUSED,
            'pv' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        StatUser::forceCreate([
            'user_id' => $user->id,
            'server_rate' => 1.0,
            'u' => 100,
            'd' => 200,
            'record_type' => 'd',
            'record_at' => 1767225600,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        Ticket::forceCreate([
            'user_id' => $user->id,
            'subject' => 'Support Ticket',
            'level' => '0',
            'status' => Ticket::STATUS_OPENING,
            'reply_status' => Ticket::REPLY_STATUS_WAITING,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    private ?User $adminUser = null;

    private function adminPath(string $path): string
    {
        return '/api/v2/' . admin_setting(
            'secure_path',
            admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback())
        ) . $path;
    }

    private function callDestroy(int $userId): array
    {
        // DB-08: go through the real admin route + middleware chain
        // (secure_path prefix, 'admin' + 'log' middleware, Sanctum auth)
        // instead of invoking the controller directly.
        $this->adminUser ??= $this->makeUser(['is_admin' => 1]);
        Sanctum::actingAs($this->adminUser);
        $response = $this->postJson($this->adminPath('/user/destroy'), ['id' => $userId]);
        return [
            'status' => $response->getStatusCode(),
            'body' => json_decode($response->getContent(), true),
        ];
    }

    public function test_destroy_via_real_route_rejects_anonymous_and_non_admin(): void
    {
        $target = $this->makeUser(['balance' => 1]);

        // No credentials at all.
        $this->postJson($this->adminPath('/user/destroy'), ['id' => $target->id])
            ->assertForbidden();

        // Authenticated but not an administrator.
        Sanctum::actingAs($this->makeUser());
        $this->postJson($this->adminPath('/user/destroy'), ['id' => $target->id])
            ->assertForbidden();

        $this->assertNotNull(User::find($target->id), 'rejected destroy must not delete the user');
    }

    public function test_fund_gate_matrix_refuses_every_blocker_and_allows_clean_user(): void
    {
        $plan = $this->makePlan();

        // 1. balance > 0
        $uBalance = $this->makeUser(['balance' => 1]);
        $this->seedAuxiliaryRows($uBalance);
        $afterFired = 0;
        HookManager::register('admin.user.destroy.after', function () use (&$afterFired): void {
            $afterFired++;
        });

        $res = $this->callDestroy($uBalance->id);
        $this->assertSame(400, $res['status']);
        $this->assertSame('fail', $res['body']['status']);
        $this->assertStringContainsString('balance=1', $res['body']['message']);
        $this->assertNotNull(User::find($uBalance->id));
        $this->assertSame(1, InviteCode::where('user_id', $uBalance->id)->count());
        $this->assertSame(0, $afterFired, 'after hook must not fire on refusal');

        // 2. commission_balance > 0
        $uCommission = $this->makeUser(['commission_balance' => 50]);
        $res = $this->callDestroy($uCommission->id);
        $this->assertSame(400, $res['status']);
        $this->assertStringContainsString('commission_balance=50', $res['body']['message']);
        $this->assertNotNull(User::find($uCommission->id));
        $this->assertSame(0, $afterFired);

        // 3. pending withdrawal (lists both pending withdrawal and withdrawal record)
        $uPendingWd = $this->makeUser();
        DB::table('suzu_commission_withdrawals')->insert([
            'user_id' => $uPendingWd->id,
            'reference' => 'WD-PEND-' . Str::random(6),
            'amount_cents' => 300,
            'method' => 'usdt',
            'account' => 'T-PEND',
            'status' => 'pending',
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        $res = $this->callDestroy($uPendingWd->id);
        $this->assertSame(400, $res['status']);
        $this->assertStringContainsString('suzu_commission_withdrawals.status=pending', $res['body']['message']);
        $this->assertStringContainsString('存在佣金提现记录（suzu_commission_withdrawals）', $res['body']['message']);
        $this->assertNotNull(User::find($uPendingWd->id));

        // 4. non-terminal orders (PENDING and PROCESSING)
        foreach ([Order::STATUS_PENDING, Order::STATUS_PROCESSING] as $orderStatus) {
            $uOrder = $this->makeUser();
            $this->makeOrder($uOrder, $plan, $orderStatus);
            $res = $this->callDestroy($uOrder->id);
            $this->assertSame(400, $res['status']);
            $this->assertStringContainsString('PENDING/PROCESSING', $res['body']['message']);
            $this->assertNotNull(User::find($uOrder->id));
            $this->assertSame(1, Order::where('user_id', $uOrder->id)->count());
        }

        // 5a. v2_commission_log row as buyer (user_id) and as inviter (invite_user_id)
        $uBuyerLog = $this->makeUser();
        $uInviterLog = $this->makeUser();
        CommissionLog::forceCreate([
            'invite_user_id' => $uInviterLog->id,
            'user_id' => $uBuyerLog->id,
            'trade_no' => 'CL-TRADE-' . Str::random(8),
            'order_amount' => 1000,
            'get_amount' => 100,
            'level' => 0,
        ]);
        foreach ([$uBuyerLog, $uInviterLog] as $uLog) {
            $res = $this->callDestroy($uLog->id);
            $this->assertSame(400, $res['status']);
            $this->assertStringContainsString('v2_commission_log', $res['body']['message']);
            $this->assertNotNull(User::find($uLog->id));
        }

        // 5b. settled withdrawal record (paid) -> refused without falsely reporting pending
        $uPaidWd = $this->makeUser();
        DB::table('suzu_commission_withdrawals')->insert([
            'user_id' => $uPaidWd->id,
            'reference' => 'WD-PAID-' . Str::random(6),
            'amount_cents' => 300,
            'method' => 'usdt',
            'account' => 'T-PAID',
            'status' => 'paid',
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        $res = $this->callDestroy($uPaidWd->id);
        $this->assertSame(400, $res['status']);
        $this->assertStringContainsString('suzu_commission_withdrawals', $res['body']['message']);
        $this->assertStringNotContainsString('status=pending', $res['body']['message']);
        $this->assertNotNull(User::find($uPaidWd->id));

        // 5c. payment attempt & receipt linked via user's order
        $uAttempt = $this->makeUser();
        $attemptOrder = $this->makeOrder($uAttempt, $plan, Order::STATUS_CANCELLED);
        DB::table('suzu_order_payment_attempts')->insert([
            'order_id' => $attemptOrder->id,
            'payment_id' => 1,
            'handling_amount' => 0,
            'payable_cents' => 1000,
            'callback_no' => null,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        $res = $this->callDestroy($uAttempt->id);
        $this->assertSame(400, $res['status']);
        $this->assertStringContainsString('suzu_order_payment_attempts', $res['body']['message']);
        $this->assertNotNull(User::find($uAttempt->id));

        $uReceipt = $this->makeUser();
        $receiptOrder = $this->makeOrder($uReceipt, $plan, Order::STATUS_COMPLETED);
        DB::table('suzu_order_receipts')->insert([
            'order_id' => $receiptOrder->id,
            'callback_no' => 'CB-REC-' . Str::random(6),
            'paid_amount_cents' => 1000,
            'paid_currency' => 'JPY',
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        $res = $this->callDestroy($uReceipt->id);
        $this->assertSame(400, $res['status']);
        $this->assertStringContainsString('suzu_order_receipts', $res['body']['message']);
        $this->assertNotNull(User::find($uReceipt->id));
        $this->assertSame(0, $afterFired, 'after hook must remain uncalled across all refusals');

        // 6. Clean user (all zero / terminal cancelled order with no attempts/receipts) -> deleted as before
        $uClean = $this->makeUser(['balance' => 0, 'commission_balance' => 0]);
        $this->makeOrder($uClean, $plan, Order::STATUS_CANCELLED);
        $this->seedAuxiliaryRows($uClean);

        $beforeFired = 0;
        HookManager::register('admin.user.destroy.before', function () use (&$beforeFired): void {
            $beforeFired++;
        });

        $res = $this->callDestroy($uClean->id);
        $this->assertSame(200, $res['status']);
        $this->assertSame('success', $res['body']['status']);
        $this->assertTrue((bool) $res['body']['data']);

        $this->assertNull(User::find($uClean->id));
        $this->assertSame(0, Order::where('user_id', $uClean->id)->count());
        $this->assertSame(0, InviteCode::where('user_id', $uClean->id)->count());
        $this->assertSame(0, StatUser::where('user_id', $uClean->id)->count());
        $this->assertSame(0, Ticket::where('user_id', $uClean->id)->count());
        $this->assertSame(1, $beforeFired);
        $this->assertSame(1, $afterFired);
    }

    public function test_preservation_cell_with_full_financial_history_keeps_every_table_and_identity_intact(): void
    {
        $plan = $this->makePlan();
        $inviter = $this->makeUser();
        $user = $this->makeUser([
            'email' => 'full-history@example.test',
            'password' => 'preserve-pw-hash',
            'balance' => 0,
            'commission_balance' => 0,
            'invite_user_id' => $inviter->id,
        ]);
        $this->seedAuxiliaryRows($user);

        $order = $this->makeOrder($user, $plan, Order::STATUS_COMPLETED);
        $commLog = CommissionLog::forceCreate([
            'invite_user_id' => $inviter->id,
            'user_id' => $user->id,
            'trade_no' => $order->trade_no,
            'order_amount' => 1000,
            'get_amount' => 100,
            'level' => 0,
        ]);
        $withdrawalId = DB::table('suzu_commission_withdrawals')->insertGetId([
            'user_id' => $user->id,
            'reference' => 'WD-HIST-' . Str::random(6),
            'amount_cents' => 500,
            'method' => 'usdt',
            'account' => 'T-HIST',
            'status' => 'paid',
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        $attemptId = DB::table('suzu_order_payment_attempts')->insertGetId([
            'order_id' => $order->id,
            'payment_id' => 2,
            'handling_amount' => 10,
            'payable_cents' => 1010,
            'callback_no' => 'CB-HIST-ATTEMPT',
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        $receiptId = DB::table('suzu_order_receipts')->insertGetId([
            'order_id' => $order->id,
            'callback_no' => 'CB-HIST-RECEIPT',
            'paid_amount_cents' => 1010,
            'paid_currency' => 'JPY',
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        $beforeFired = 0;
        $afterFired = 0;
        HookManager::register('admin.user.destroy.before', function () use (&$beforeFired): void {
            $beforeFired++;
        });
        HookManager::register('admin.user.destroy.after', function () use (&$afterFired): void {
            $afterFired++;
        });

        $res = $this->callDestroy($user->id);

        $this->assertSame(400, $res['status']);
        $this->assertSame('fail', $res['body']['status']);
        $this->assertStringContainsString('v2_commission_log', $res['body']['message']);
        $this->assertStringContainsString('suzu_commission_withdrawals', $res['body']['message']);
        $this->assertStringContainsString('suzu_order_payment_attempts', $res['body']['message']);
        $this->assertStringContainsString('suzu_order_receipts', $res['body']['message']);
        $this->assertSame(1, $beforeFired, 'before hook keeps its pre-transaction position');
        $this->assertSame(0, $afterFired, 'after hook must not fire when destroy is refused');

        // Read back every table verbatim: user identity + all related & financial rows intact.
        $freshUser = User::find($user->id);
        $this->assertNotNull($freshUser);
        $this->assertSame('full-history@example.test', $freshUser->email);
        $this->assertSame('preserve-pw-hash', $freshUser->password);
        $this->assertSame($user->token, $freshUser->token);
        $this->assertSame($user->uuid, $freshUser->uuid);

        $this->assertNotNull(Order::find($order->id));
        $this->assertNotNull(CommissionLog::find($commLog->id));
        $this->assertTrue(DB::table('suzu_commission_withdrawals')->where('id', $withdrawalId)->exists());
        $this->assertTrue(DB::table('suzu_order_payment_attempts')->where('id', $attemptId)->exists());
        $this->assertTrue(DB::table('suzu_order_receipts')->where('id', $receiptId)->exists());
        $this->assertSame(1, InviteCode::where('user_id', $user->id)->count());
        $this->assertSame(1, StatUser::where('user_id', $user->id)->count());
        $this->assertSame(1, Ticket::where('user_id', $user->id)->count());
    }

    public function test_destroy_hook_cleanup_stops_previously_registered_hooks_firing(): void
    {
        $clean = $this->makeUser();

        $fired = 0;
        HookManager::register('admin.user.destroy.after', function () use (&$fired): void {
            $fired++;
        });
        $this->assertTrue(HookManager::hasHook('admin.user.destroy.after'));

        $this->unregisterDestroyHooks();
        $this->assertFalse(HookManager::hasHook('admin.user.destroy.after'));

        $res = $this->callDestroy($clean->id);
        $this->assertSame(200, $res['status']);
        $this->assertSame(0, $fired, 'a hook removed by the cleanup path must not fire on later destroys');
    }
}

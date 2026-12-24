<?php

namespace Tests\Feature\BatchR2P3056;

use App\Models\AdminAuditLog;
use App\Models\AdminTotpCredential;
use App\Models\AdminTotpRecoveryCode;
use App\Models\CommissionLog;
use App\Models\CommissionWithdrawal;
use App\Models\Coupon;
use App\Models\EnterpriseKitContractSnapshot;
use App\Models\GiftCardCode;
use App\Models\User;
use App\Services\Auth\TotpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * R2-P3-056 (P-12 singles): model-layer regressions for
 * F-P-12-23/24/25/26/27/28/32/39/40/41.
 */
class P12ModelsTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email): User
    {
        return User::forceCreate([
            'email' => $email, 'password' => bcrypt('x'),
            'uuid' => (string) Str::uuid(), 'token' => Str::random(32),
        ]);
    }

    public function test_audit_log_mass_assignment_closed_and_immutable(): void
    {
        $log = new AdminAuditLog();
        $log->forceFill(['admin_id' => 1, 'action' => 'x', 'method' => 'GET', 'uri' => '/admin/x', 'response_status' => 200, 'ip' => '127.0.0.1', 'updated_at' => time()])->save();
        $this->assertSame(1, AdminAuditLog::count());
        // create() with attributes is refused outright (totally guarded,
        // same posture as BalanceLog whose writers use forceCreate).
        try {
            AdminAuditLog::create(['admin_id' => 2, 'action' => 'y']);
            $this->fail('mass assignment on AdminAuditLog must be refused');
        } catch (\Illuminate\Database\Eloquent\MassAssignmentException $e) {
            $this->addToAssertionCount(1);
        }
        try {
            $log->action = 'tampered';
            $log->save();
            $this->fail('audit log update must be rejected');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }
        try {
            $log->delete();
            $this->fail('audit log delete must be rejected');
        } catch (\RuntimeException $e) {
            $this->addToAssertionCount(1);
        }
        // Retention purge path (query builder) still works.
        AdminAuditLog::query()->where('id', $log->id)->delete();
        $this->assertSame(0, AdminAuditLog::count());
    }

    public function test_totp_models_mass_assignment_closed_but_service_still_works(): void
    {
        foreach ([[AdminTotpCredential::class, ['user_id' => 1, 'secret_encrypted' => 'pwned', 'enabled' => true]],
                  [AdminTotpRecoveryCode::class, ['user_id' => 1, 'code_hash' => 'pwned']]] as [$model, $attrs]) {
            try {
                $model::create($attrs);
                $this->fail("mass assignment on {$model} must be refused");
            } catch (\Illuminate\Database\Eloquent\MassAssignmentException $e) {
                $this->addToAssertionCount(1);
            }
        }

        $user = $this->makeUser('totp056@example.com');
        $result = app(TotpService::class)->setup($user);
        $this->assertArrayHasKey('secret', $result);
        $stored = AdminTotpCredential::whereUserId($user->id)->first();
        $this->assertNotNull($stored);
        $this->assertNotSame('', $stored->secret_encrypted);
        // setup() is an upsert: a second call must not duplicate the row.
        app(TotpService::class)->setup($user);
        $this->assertSame(1, AdminTotpCredential::whereUserId($user->id)->count());
    }

    public function test_commission_log_immutable_and_check_command_path_uses_force_create(): void
    {
        $row = CommissionLog::forceCreate(['invite_user_id' => 2, 'trade_no' => 'T056', 'user_id' => 1, 'order_amount' => 1000, 'get_amount' => 100, 'level' => 1]);
        $this->assertSame(1, CommissionLog::count());
        try {
            CommissionLog::create(['trade_no' => 'T057', 'get_amount' => 5]);
            $this->fail('mass assignment on CommissionLog must be refused');
        } catch (\Illuminate\Database\Eloquent\MassAssignmentException $e) {
            $this->addToAssertionCount(1);
        }
        try {
            $row->get_amount = 999;
            $row->save();
            $this->fail('commission log update must be rejected');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }
    }

    public function test_available_commission_never_negative(): void
    {
        $user = $this->makeUser('comm056@example.com');
        $user->forceFill(['commission_balance' => 100])->save();
        CommissionWithdrawal::forceCreate([
            'user_id' => $user->id, 'amount_cents' => 500, 'status' => CommissionWithdrawal::STATUS_PENDING,
            'reference' => 'WD056', 'method' => 'bank', 'account' => 'x',
        ]);
        $this->assertSame(0, CommissionWithdrawal::availableCommission($user->fresh()));
    }

    public function test_coupon_limit_period_single_read_path_and_in_memory_array(): void
    {
        $coupon = new Coupon();
        $coupon->forceFill(['code' => 'C056', 'name' => 'c056', 'type' => 1, 'value' => 100, 'started_at' => time() - 10, 'ended_at' => time() + 10000, 'limit_period' => ['month_price']])->save();
        $fresh = Coupon::find($coupon->id);
        $mapped = $fresh->limit_period;
        $this->assertIsArray($mapped);
        $this->assertContains(\App\Services\PlanService::getPeriodKey('month_price'), $mapped);
        // In-memory array assignment then read: previously (string) array warning + bad value.
        $fresh->limit_period = ['quarter_price'];
        $again = $fresh->limit_period;
        $this->assertContains(\App\Services\PlanService::getPeriodKey('quarter_price'), $again);
        $fresh->save();
        $this->assertContains(\App\Services\PlanService::getPeriodKey('quarter_price'), Coupon::find($coupon->id)->limit_period);
        // Raw array attribute (bypasses the mutator, e.g. setRawAttributes
        // hydration paths): the accessor must still not (string)-cast it.
        $raw = new Coupon();
        $raw->setRawAttributes(['limit_period' => ['quarter_price']], true);
        $this->assertContains(\App\Services\PlanService::getPeriodKey('quarter_price'), $raw->limit_period);
    }

    public function test_snapshot_is_immutable(): void
    {
        $snap = EnterpriseKitContractSnapshot::create(['kit_id' => 1, 'server_id' => 1, 'contract_version' => 1, 'entry_address' => 'e.example.test', 'entry_port' => 443, 'protocol' => 'vless_reality', 'uuid' => (string) Str::uuid(), 'target_ip' => '127.0.0.1', 'target_port' => 443, 'dns_alias' => 'a.example.test', 'captured_at' => now()]);
        try {
            $snap->contract_version = 2;
            $snap->save();
            $this->fail('snapshot update must be rejected');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }
        try {
            $snap->delete();
            $this->fail('snapshot delete must be rejected');
        } catch (\RuntimeException $e) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_gift_card_batch_id_is_unguessable_and_unique(): void
    {
        $a = GiftCardCode::batchGenerate(1, 2);
        $b = GiftCardCode::batchGenerate(1, 2);
        $this->assertNotSame($a, $b);
        $this->assertMatchesRegularExpression('/\Abatch_[0-9a-f]{32}\z/', $a);
        $this->assertSame(2, GiftCardCode::getByBatchId($a)->count());
    }

    public function test_gift_card_actual_rewards_tolerates_missing_template(): void
    {
        $code = GiftCardCode::create(['template_id' => 999999, 'code' => 'GCORPHAN056']);
        $this->assertSame([], $code->getActualRewards());
    }

    public function test_gift_card_cleanup_expired_returns_affected_count(): void
    {
        GiftCardCode::create(['template_id' => 1, 'code' => 'GCEXP056A', 'status' => GiftCardCode::STATUS_UNUSED, 'expires_at' => time() - 10]);
        GiftCardCode::create(['template_id' => 1, 'code' => 'GCEXP056B', 'status' => GiftCardCode::STATUS_UNUSED, 'expires_at' => time() + 10000]);
        $n = GiftCardCode::cleanupExpired();
        $this->assertSame(1, $n);
        $this->assertSame(GiftCardCode::STATUS_EXPIRED, GiftCardCode::where('code', 'GCEXP056A')->first()->status);
        $this->assertSame(0, GiftCardCode::cleanupExpired());
    }
}

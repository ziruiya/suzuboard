<?php

namespace Tests\Feature\User;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class A015ClearUserFundGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // F4 preparation (same disposition as PlanCapacity /
        // R2P2071 / R2P3058): SettingServiceProvider registers a
        // scoped Setting instance; if it is first resolved while the
        // settings table does not exist yet (migration window), its
        // load() failure latches and TrafficResetService's fail-closed
        // gate ("Traffic reset policy unavailable") fires for every
        // UserObserver touch in the test. Drop scoped instances once
        // migrations have completed so the next resolution re-reads.
        $this->app->forgetScopedInstances();
    }

    private function makeUnsubscribedUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'clear-' . Str::random(8) . '@example.test',
            'password' => bcrypt('password'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'plan_id' => null,
            'transfer_enable' => 0,
            'expired_at' => 0,
            'last_login_at' => null,
            'balance' => 0,
            'commission_balance' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'is_admin' => 0,
            'is_staff' => 0,
            'remind_expire' => 1,
            'remind_traffic' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    public function test_clear_user_retains_positive_balance_or_commission_and_deletes_zero_fund_accounts(): void
    {
        $withBalance = $this->makeUnsubscribedUser([
            'balance' => 100,
            'commission_balance' => 0,
        ]);
        $withCommission = $this->makeUnsubscribedUser([
            'balance' => 0,
            'commission_balance' => 250,
        ]);
        $bothZero = $this->makeUnsubscribedUser([
            'balance' => 0,
            'commission_balance' => 0,
        ]);

        $this->artisan('clear:user', ['--force' => true])->assertSuccessful();

        $this->assertNotNull(User::find($withBalance->id), 'User with positive balance must be retained');
        $this->assertNotNull(User::find($withCommission->id), 'User with positive commission_balance must be retained');
        $this->assertNull(User::find($bothZero->id), 'User with zero balance and zero commission_balance must be deleted');
    }

    public function test_clear_user_without_force_deletes_nothing(): void
    {
        $bothZero = $this->makeUnsubscribedUser();

        $this->artisan('clear:user')->assertSuccessful();

        $this->assertNotNull(User::find($bothZero->id), 'Without --force the command must only preview and delete nothing');
    }

    public function test_clear_user_dry_run_deletes_nothing_even_with_force(): void
    {
        $bothZero = $this->makeUnsubscribedUser();

        $this->artisan('clear:user', ['--force' => true, '--dry-run' => true])->assertSuccessful();

        $this->assertNotNull(User::find($bothZero->id), '--dry-run must delete nothing even when --force is given');
    }

    public function test_clear_user_retains_subscribed_admin_staff_and_negative_balance_accounts(): void
    {
        // F-TP-24-21: the fund gate is not the only retention axis
        // of this destructive command. Every account below is
        // zero-fund on the original fixture axes (plan-less shape
        // aside), so each one isolates a single additional axis:
        // an active subscription, an admin/staff role, and a
        // negative (owed) balance must each independently keep the
        // account out of the sweep.
        $plan = \App\Models\Plan::create([
            'group_id' => null,
            'name' => 'ClearGate Plan',
            'transfer_enable' => 200,
            'show' => 1,
            'sort' => 1,
            'renew' => 1,
            'prices' => ['monthly' => 1000],
            'content' => null,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        $withPlan = $this->makeUnsubscribedUser([
            'plan_id' => $plan->id,
            'expired_at' => time() + 30 * 86400,
        ]);
        $admin = $this->makeUnsubscribedUser(['is_admin' => 1]);
        $staff = $this->makeUnsubscribedUser(['is_staff' => 1]);
        $negativeBalance = $this->makeUnsubscribedUser(['balance' => -100]);
        $negativeCommission = $this->makeUnsubscribedUser(['commission_balance' => -50]);
        $bothZero = $this->makeUnsubscribedUser([]);

        $this->artisan('clear:user', ['--force' => true])->assertSuccessful();

        $this->assertNotNull(User::find($withPlan->id), 'User with an active plan must be retained');
        $this->assertNotNull(User::find($admin->id), 'Admin account must be retained');
        $this->assertNotNull(User::find($staff->id), 'Staff account must be retained');
        $this->assertNotNull(User::find($negativeBalance->id), 'User with a negative (owed) balance must be retained');
        $this->assertNotNull(User::find($negativeCommission->id), 'User with a negative commission balance must be retained');
        $this->assertNull(User::find($bothZero->id), 'Plain zero-fund unsubscribed user must still be deleted');
    }
}

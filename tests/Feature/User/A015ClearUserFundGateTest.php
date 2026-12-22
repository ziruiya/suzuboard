<?php

namespace Tests\Feature\User;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class A015ClearUserFundGateTest extends TestCase
{
    use RefreshDatabase;

    private function makeUnsubscribedUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'clear-' . Str::random(8) . '@example.test',
            'password' => 'password',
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
}

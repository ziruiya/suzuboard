<?php

namespace Tests\Feature\Audit;

use App\Console\Commands\CheckCommission;
use App\Models\CommissionLog;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * R2-P2-041 (singles P-01) regression tests.
 */
class R2P2041PanelCommandsTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email, array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => $email,
            'password' => 'password',
            'uuid' => '00000000-0000-0000-0000-' . str_pad((string) random_int(1, 999999999999), 12, '0'),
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

    /** F-P-01-13: a missing first-level inviter must NOT settle the order. */
    public function test_commission_missing_inviter_stays_queued(): void
    {
        $plan = Plan::create([
            'group_id' => null, 'transfer_enable' => 200, 'name' => 'P41 Plan',
            'speed_limit' => null, 'show' => 1, 'sort' => 0, 'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 29],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null, 'sell' => 1, 'device_limit' => null,
            'created_at' => time(), 'updated_at' => time(),
        ]);
        $buyer = $this->makeUser('buyer41@example.com');
        $order = Order::forceCreate([
            'user_id' => $buyer->id,
            'plan_id' => $plan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'P41' . uniqid(),
            'total_amount' => 2900,
            'balance_amount' => 0,
            'status' => Order::STATUS_COMPLETED,
            'invite_user_id' => 999999,
            'commission_status' => 1,
            'commission_balance' => 1000,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        (new CheckCommission())->autoPayCommission();

        $this->assertSame(1, (int) Order::findOrFail($order->id)->commission_status);
        $this->assertSame(0, CommissionLog::count());
    }

    /** F-P-01-23: clear:user must fire Eloquent deleting events. */
    public function test_clear_user_fires_model_events(): void
    {
        $user = $this->makeUser('clear41@example.com', [
            'plan_id' => null, 'expired_at' => 0, 'last_login_at' => null,
        ]);
        $fired = [];
        User::deleting(function ($u) use (&$fired) {
            $fired[] = $u->id;
        });

        // The merged command keeps the TP-24 safety gate (preview
        // unless --force); F-P-01-23's per-model deletion + events
        // contract is exercised through the forced run.
        $this->artisan('clear:user', ['--force' => true])->assertSuccessful();

        $this->assertNull(User::find($user->id));
        $this->assertSame([$user->id], $fired);
    }

    /** F-P-01-27: --kits outside the frozen whitelist is refused at the command layer. */
    public function test_recovery_batch_refuses_non_frozen_kit(): void
    {
        $exit = Artisan::call('enterprise:recovery-batch', [
            'batch_id' => 'p41-test',
            '--kits' => '1,999',
        ]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('outside the frozen whitelist', Artisan::output());
    }

    /** F-P-01-30: an unknown phase anywhere in the list aborts before anything runs. */
    public function test_relay_migrate_validates_all_phases_upfront(): void
    {
        $exit = Artisan::call('enterprise:relay-migrate', [
            '--phase' => 'capacity,bogus',
            '--dry-run' => true,
        ]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('unknown phase', Artisan::output());
    }

    /** F-P-01-31: while the fallback flock is held, a real run is refused. */
    public function test_relay_migrate_fallback_flock_blocks_second_executor(): void
    {
        $path = storage_path('app/enterprise-relay-migrate.lock');
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        $fh = fopen($path, 'c');
        $this->assertNotFalse($fh);
        $this->assertTrue(flock($fh, LOCK_EX | LOCK_NB));
        try {
            $exit = Artisan::call('enterprise:relay-migrate', ['--phase' => 'capacity']);
            $this->assertSame(1, $exit);
            $this->assertStringContainsString('mutex held', Artisan::output());
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
            @unlink($path);
        }
    }

    /** F-P-01-11: while the maintain lock is held, a second run is refused. */
    public function test_central_cert_maintain_refuses_concurrent_run(): void
    {
        config(['suzu_endpoint.cloudflare.central_cert.enabled' => true]);
        $lock = Cache::lock('certs:central-maintain', 60);
        $this->assertTrue($lock->acquire());
        try {
            $this->artisan('certs:central-maintain')->assertExitCode(1);
        } finally {
            $lock->release();
        }
    }

    /** F-P-01-35/36: code match wins over id; plaintext never reaches stdout. */
    public function test_issue_node_credential_prefers_code_and_writes_file_not_stdout(): void
    {
        $byId = Server::create([
            'name' => 'byid', 'type' => Server::TYPE_TROJAN, 'host' => '203.0.113.10',
            'port' => 8443, 'server_port' => 8443, 'rate' => '1', 'group_id' => [1], 'enabled' => true,
            'protocol_settings' => ['tls' => 1],
        ]);
        // Another node whose CODE equals the first node's id.
        $byCode = Server::create([
            'name' => 'bycode', 'type' => Server::TYPE_TROJAN, 'host' => '203.0.113.11',
            'port' => 8443, 'server_port' => 8443, 'rate' => '1', 'group_id' => [1], 'enabled' => true,
            'protocol_settings' => ['tls' => 1],
            'code' => (string) $byId->id,
        ]);
        $out = tempnam(sys_get_temp_dir(), 'p41cred') . '.txt';
        @unlink(substr($out, 0, -4));

        $this->artisan('node:credential', ['server' => (string) $byId->id, '--out' => $out])
            ->assertExitCode(0)
            ->doesntExpectOutputToContain('credential=');

        $this->assertNotEmpty($byCode->fresh()->node_token_hash, 'credential must be issued to the code-matched node');
        $this->assertEmpty($byId->fresh()->node_token_hash, 'the id-matched node must NOT receive the credential');
        $this->assertFileExists($out);
        $plain = file_get_contents($out);
        $this->assertSame(hash('sha256', $plain), (string) $byCode->fresh()->node_token_hash);
        $this->assertSame(0600, fileperms($out) & 0777);
        @unlink($out);
    }

    /** F-P-01-42: missing singleton state row warns instead of crashing. */
    public function test_log2_reconcile_survives_missing_state_row(): void
    {
        DB::table('log_forensic_state')->where('id', 1)->delete();
        $this->artisan('log2:reconcile')->assertSuccessful();
    }

    /** F-P-01-47: shortening configured retention without --force is refused. */
    public function test_purge_retention_refuses_shortening_without_force(): void
    {
        $exit = Artisan::call('log3:purge-retention', ['--days' => 1]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--force', Artisan::output());
    }

    /** F-P-01-25: a health sweep with any failed kit must exit FAILURE. */
    public function test_enterprise_health_check_fails_when_a_kit_fails(): void
    {
        \App\Models\EnterpriseInventoryKit::forceCreate([
            'purpose_id' => 1,
            'stock_group_id' => 987001,
            'status' => \App\Models\EnterpriseInventoryKit::STATUS_READY,
        ]);
        $health = \Mockery::mock(\App\Services\Enterprise\EnterpriseInventoryHealthService::class);
        $health->shouldReceive('verifyKit')->andReturn(['ok' => false]);
        $this->app->instance(\App\Services\Enterprise\EnterpriseInventoryHealthService::class, $health);

        $this->artisan('suzu:enterprise-health')->assertExitCode(1);
    }

    /** F-P-01-07: backup streams to a valid .gz on disk (sqlite test DB). */
    public function test_backup_database_produces_valid_gzip(): void
    {
        $dir = storage_path('backup');
        $before = glob($dir . '/*.sql.gz') ?: [];
        $this->artisan('backup:database')->assertSuccessful();
        $after = array_diff(glob($dir . '/*.sql.gz') ?: [], $before);
        $this->assertNotEmpty($after, 'a compressed backup file must be produced');
        $gz = reset($after);
        $raw = gzdecode(file_get_contents($gz));
        $this->assertNotFalse($raw);
        $this->assertNotSame('', $raw);
        @unlink($gz);
    }
}

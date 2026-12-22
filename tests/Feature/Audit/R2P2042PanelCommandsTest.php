<?php
namespace Tests\Feature\Audit;

use App\Models\PoolCohort;
use App\Models\PoolLabel;
use App\Models\PoolParentDomain;
use App\Models\PoolSentinelSignal;
use App\Models\User;
use App\Services\Payment\PaymentReleaseState;
use App\Services\Payment\PaymentReleaseStateService;
use App\Services\Pool\LabelGenerator;
use App\Services\Pool\NullDnsProvisioner;
use App\Services\Pool\ReplenishmentService;
use App\Services\SubscriptionTokenService;
use App\Services\TelegramService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * R2-P2-042 (P-02 singles): guards on destructive / money-path artisan
 * commands - F-P-02-01, 07, 14, 17, 19, 20, 23, 27, 31, 36.
 */
class R2P2042PanelCommandsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Same Setting/Redis workaround as the payment suites: the test
        // environment has no Redis, back the hardcoded store by array.
        config()->set('cache.stores.redis', ['driver' => 'array']);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        // Pool commands resolve DnsProvisioner fail-closed; tests opt
        // into the explicit null provisioner.
        config()->set('pool.dns.provider', 'null');
    }

    private function makeUser(string $email): User
    {
        DB::table('v2_user')->insert([
            'email' => $email,
            'password' => password_hash('old-password', PASSWORD_DEFAULT),
            'uuid' => sprintf('00000000-0000-0000-0000-%012d', random_int(1, 999999)),
            'token' => substr(md5(uniqid('', true)), 0, 32),
            'expired_at' => time() + 86400,
            'banned' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
        return User::byEmail($email)->firstOrFail();
    }

    public function test_migrate_from_v2b_refuses_destructive_ddl_without_force(): void
    {
        $exit = Artisan::call('migrateFromV2b', ['version' => 'dev231027']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--force', Artisan::output());
    }

    public function test_ops_export_sentinel_write_failure_returns_failure(): void
    {
        $stub = \Mockery::mock(\App\Services\OpsRegistryService::class);
        $stub->shouldReceive('sentinelExport')->andReturn(['version' => 3, 'hosts' => [['host' => 'a.example']], 'exported_at' => 'now']);
        $this->app->instance(\App\Services\OpsRegistryService::class, $stub);
        $dir = sys_get_temp_dir() . '/p042-sentinel-' . uniqid();
        mkdir($dir, 0500, true);
        try {
            $exit = Artisan::call('ops:export-sentinel', ['path' => $dir . '/out.json']);
            $this->assertSame(1, $exit);
            $this->assertStringNotContainsString('sentinel truth exported', Artisan::output());
        } finally {
            chmod($dir, 0700);
            @unlink($dir . '/out.json');
            @rmdir($dir);
        }
    }

    public function test_payment_release_transition_requires_admin_and_records_operator(): void
    {
        $this->mock(TelegramService::class)->shouldReceive('sendMessageWithAdmin')->andReturnNull();
        admin_setting(['payment_poll_last_success_at' => time()]);

        $exit = Artisan::call('payment:release-state', ['state' => 'PREPARED']);
        $this->assertSame(1, $exit);
        $this->assertSame(PaymentReleaseState::OBSERVATION, (new PaymentReleaseStateService())->current());

        $exit = Artisan::call('payment:release-state', ['state' => 'PREPARED', '--admin' => 7]);
        $this->assertSame(0, $exit);
        $this->assertSame(PaymentReleaseState::PREPARED, (new PaymentReleaseStateService())->current());

        // Read-only query stays ungated.
        $exit = Artisan::call('payment:release-state');
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('PREPARED', Artisan::output());
    }

    public function test_pool_cohort_drill_refused_in_production_without_force(): void
    {
        $mint = new ReplenishmentService(new LabelGenerator(), new NullDnsProvisioner());
        foreach (['drill.example', 'drill-b.example', 'drill-c.example'] as $name) {
            $d = PoolParentDomain::create([
                'domain' => $name, 'tld' => 'example', 'registrar' => 'e2e-test',
                'dns_provider' => 'cloudflare', 'role' => PoolParentDomain::ROLE_IN_USE, 'enabled' => true,
            ]);
            $mint->forceMint($d, 20);
        }

        $this->app->instance('env', 'production');
        $exit = Artisan::call('pool:cohort');
        $this->assertSame(1, $exit);
        $this->assertSame(0, PoolCohort::count());

        $this->app->instance('env', 'testing');
        $exit = Artisan::call('pool:cohort');
        $this->assertSame(0, $exit);
        $this->assertSame(1, PoolCohort::count());
    }

    public function test_pool_inject_refused_in_production_without_force(): void
    {
        $this->app->instance('env', 'production');
        $exit = Artisan::call('pool:inject', ['fqdn' => 'whatever.example']);
        $this->assertSame(1, $exit);
        $this->assertSame(0, PoolSentinelSignal::count());
    }

    public function test_pool_mint_validates_domain_and_role_and_refuses_production(): void
    {
        $exit = Artisan::call('pool:mint', ['domain' => 'bad_domain!.example']);
        $this->assertSame(1, $exit);
        $this->assertSame(0, PoolParentDomain::count());

        $exit = Artisan::call('pool:mint', ['domain' => 'ok.example', '--role' => 'BOGUS']);
        $this->assertSame(1, $exit);
        $this->assertSame(0, PoolParentDomain::count());

        $this->app->instance('env', 'production');
        $exit = Artisan::call('pool:mint', ['domain' => 'ok.example']);
        $this->assertSame(1, $exit);
        $this->assertSame(0, PoolParentDomain::count());
        $this->app->instance('env', 'testing');

        $exit = Artisan::call('pool:mint', ['domain' => 'ok.example', '--count' => 3]);
        $this->assertSame(0, $exit);
        $this->assertTrue(PoolParentDomain::where('domain', 'ok.example')->firstOrFail()->enabled);
    }

    public function test_pool_export_nginx_map_refuses_unsafe_fqdn(): void
    {
        $domain = PoolParentDomain::create([
            'domain' => 'map.example', 'tld' => 'example', 'registrar' => 'e2e-test',
            'dns_provider' => 'cloudflare', 'role' => PoolParentDomain::ROLE_IN_USE, 'enabled' => true,
        ]);
        PoolLabel::create([
            'label' => 'evil', 'parent_domain_id' => $domain->id,
            'fqdn' => 'evil"; injected "x', 'state' => PoolLabel::STATE_ACTIVE,
            'minted_at' => CarbonImmutable::parse('2026-12-19 10:00:00'),
        ]);
        $path = sys_get_temp_dir() . '/p042-map-' . uniqid() . '.conf';
        $exit = Artisan::call('pool:export-nginx-map', ['path' => $path]);
        $this->assertSame(1, $exit);
        $this->assertFileDoesNotExist($path);
    }

    public function test_reset_password_never_echoes_password(): void
    {
        $user = $this->makeUser('reset-target@example.invalid');

        $exit = Artisan::call('reset:password', ['email' => $user->email, 'password' => 'SuppliedSecret123!']);
        $this->assertSame(0, $exit);
        $this->assertStringNotContainsString('SuppliedSecret123!', Artisan::output());
        $this->assertTrue(password_verify('SuppliedSecret123!', $user->fresh()->password));

        $exit = Artisan::call('reset:password', ['email' => $user->email]);
        $this->assertSame(0, $exit);
        $out = Artisan::output();
        $files = glob(storage_path('app/password-resets/reset-' . $user->id . '-*.txt'));
        $this->assertNotEmpty($files, 'generated password must be delivered via a one-time file');
        $generated = trim((string) file_get_contents($files[0]));
        $this->assertTrue(password_verify($generated, $user->fresh()->password));
        $this->assertStringNotContainsString($generated, $out);
        $this->assertSame(0600, fileperms($files[0]) & 0777);
        unlink($files[0]);
    }

    public function test_reset_user_continues_after_failure_and_reports_counts(): void
    {
        $bad = $this->makeUser('reset-bad@example.invalid');
        $good = $this->makeUser('reset-good@example.invalid');

        $service = \Mockery::mock(SubscriptionTokenService::class);
        $service->shouldReceive('resetForBulk')->with(\Mockery::on(fn ($u) => $u->id === $bad->id))
            ->andThrow(new \RuntimeException('boom for bad user'));
        $service->shouldReceive('resetForBulk')->with(\Mockery::on(fn ($u) => $u->id === $good->id))
            ->andReturn($good);
        $this->app->instance(SubscriptionTokenService::class, $service);

        $this->artisan('reset:user')
            ->expectsConfirmation('确定要重置所有用户安全信息吗？', 'yes')
            ->expectsOutputToContain('成功 1 人，失败 1 人')
            ->assertExitCode(1);
    }

    public function test_shard_backfill_non_dry_run_requires_actor_and_force(): void
    {
        DB::table('v2_server')->insert([
            'id' => 1, 'type' => 'vless', 'name' => 'p042-s1', 'host' => 'example.invalid', 'port' => '443',
            'server_port' => 443, 'group_ids' => json_encode(['1']), 'rate' => 1, 'show' => 1,
            'enabled' => 1, 'machine_id' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $lineFile = tempnam(sys_get_temp_dir(), 'p042-lines-');
        file_put_contents($lineFile, "1\n");
        try {
            $exit = Artisan::call('shard:backfill', ['--line-ids-file' => $lineFile]);
            $this->assertSame(1, $exit);
            $this->assertStringContainsString('--actor', Artisan::output());

            $exit = Artisan::call('shard:backfill', ['--line-ids-file' => $lineFile, '--actor' => 'p042-operator']);
            $this->assertSame(1, $exit);
            $this->assertStringContainsString('--force', Artisan::output());

            $exit = Artisan::call('shard:backfill', ['--line-ids-file' => $lineFile, '--actor' => 'p042-operator', '--force' => true]);
            $this->assertSame(0, $exit);
        } finally {
            @unlink($lineFile);
        }
    }
}

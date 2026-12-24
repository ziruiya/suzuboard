<?php

namespace Tests\Feature\Audit;

use App\Console\Commands\CheckCommission;
use App\Models\CommissionLog;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\User;
use App\Services\Enterprise\EnterpriseBlueprintAlertService;
use App\Services\Enterprise\EnterpriseLifecycleService;
use App\Services\Enterprise\EnterpriseRelayKitBuilderService;
use App\Services\Enterprise\EnterpriseReplenishmentService;
use App\Services\Log1\Anomalies;
use App\Services\Log1\Baselines;
use App\Services\Log1\Inbox;
use App\Services\Log1\Retention;
use App\Services\Log1\Rollups;
use App\Services\Log2\ForensicInbox;
use App\Services\Autoheal\ObjectRegistry;
use App\Services\Autoheal\SystemChecks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/**
 * R2-P3-043 (singles P-01, P3 wave) regression tests.
 */
class R2P3043PanelCommandsTest extends TestCase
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

    private function makePlan(): Plan
    {
        return Plan::create([
            'group_id' => null, 'transfer_enable' => 200, 'name' => 'P43 Plan',
            'speed_limit' => null, 'show' => 1, 'sort' => 0, 'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 29],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null, 'sell' => 1, 'device_limit' => null,
            'created_at' => time(), 'updated_at' => time(),
        ]);
    }

    private function makeOrder(User $buyer, int $planId, ?int $inviterId, string $trade): Order
    {
        return Order::forceCreate([
            'user_id' => $buyer->id,
            'plan_id' => $planId,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => $trade,
            'total_amount' => 2900,
            'balance_amount' => 0,
            'status' => Order::STATUS_COMPLETED,
            'invite_user_id' => $inviterId,
            'commission_status' => 1,
            'commission_balance' => 1000,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    /** F-P-01-37: unknown log0 task must say why it was rejected. */
    public function test_log0_unknown_task_prints_reason(): void
    {
        $exit = Artisan::call('log0:maintain', ['task' => 'bogus']);
        $this->assertSame(2, $exit);
        $this->assertStringContainsString('Unknown LOG-0 task', Artisan::output());
    }

    /** F-P-01-33: --hours above the cap is refused before any work. */
    public function test_gov_raw_backfill_refuses_unbounded_hours(): void
    {
        $exit = Artisan::call('suzu:gov-raw-backfill', ['--hours' => 99999]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('capped at 720', Artisan::output());
    }

    /** F-P-01-32: --ack-timeout below 1 is refused up front. */
    public function test_relay_migrate_refuses_zero_ack_timeout(): void
    {
        $exit = Artisan::call('enterprise:relay-migrate', ['--ack-timeout' => 0, '--dry-run' => true]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--ack-timeout must be at least 1', Artisan::output());
    }

    /** F-P-01-28: nested evidence values are rejected, not cast to "Array". */
    public function test_recovery_batch_rejects_nested_evidence(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ev') . '.json';
        file_put_contents($path, json_encode(['1' => ['nested' => 'x']]));
        try {
            $exit = Artisan::call('enterprise:recovery-batch', ['batch_id' => 'b1', '--evidence' => $path]);
        } finally {
            @unlink($path);
        }
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('must be a scalar', Artisan::output());
    }

    /** F-P-01-29: a non-numeric --admin is refused instead of becoming 0. */
    public function test_recovery_batch_rejects_non_numeric_admin(): void
    {
        $exit = Artisan::call('enterprise:recovery-batch', ['batch_id' => 'b1', '--admin' => 'abc']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--admin must be a positive admin user ID', Artisan::output());
    }

    /** F-P-01-05: a free-form --actor with spaces/punctuation is refused. */
    public function test_sc02_remediate_rejects_free_form_actor(): void
    {
        $exit = Artisan::call('autoheal:sc02-remediate', ['--actor' => 'bad actor!']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--actor must be a plain operator identifier', Artisan::output());
    }

    /** F-P-01-45: a future hour must not create a repair request. */
    public function test_browse_repair_hour_rejects_future_hour(): void
    {
        $future = (intdiv(time(), 3600) + 2) * 3600;
        $exit = Artisan::call('log3:browse-repair-hour', ['hour' => (string) $future]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('must not be in the future', Artisan::output());
    }

    /** F-P-01-24: missing result keys must not raise undefined-key warnings. */
    public function test_blueprint_evaluate_tolerates_missing_keys(): void
    {
        $alerts = Mockery::mock(EnterpriseBlueprintAlertService::class);
        $alerts->shouldReceive('evaluateAlerts')->andReturn([['verdict' => 'OK']]);
        $this->app->instance(EnterpriseBlueprintAlertService::class, $alerts);
        $exit = Artisan::call('enterprise:blueprint-evaluate');
        $this->assertSame(0, $exit);
    }

    /** F-P-01-26: one failing stage must not starve the later stages. */
    public function test_lifecycle_isolates_stage_failures(): void
    {
        $lifecycle = Mockery::mock(EnterpriseLifecycleService::class);
        $lifecycle->shouldReceive('releaseExpiredHolds')->andThrow(new \RuntimeException('boom'));
        $lifecycle->shouldReceive('expireAssignedKits')->andReturn(0);
        $lifecycle->shouldReceive('quarantineStaleGraceKits')->andReturn(0);
        $lifecycle->shouldReceive('drainWaitingIntents')->once()->andReturn(0);
        $lifecycle->shouldReceive('escalateWaitingIntents')->once()->andReturn(0);
        $replenishment = Mockery::mock(EnterpriseReplenishmentService::class);
        $replenishment->shouldReceive('replenishAll');
        $relay = Mockery::mock(EnterpriseRelayKitBuilderService::class);
        $relay->shouldReceive('advanceInFlightKits')->andReturn([]);
        $this->app->instance(EnterpriseLifecycleService::class, $lifecycle);
        $this->app->instance(EnterpriseReplenishmentService::class, $replenishment);
        $this->app->instance(EnterpriseRelayKitBuilderService::class, $relay);
        Log::spy();
        $exit = Artisan::call('suzu:enterprise-lifecycle');
        $this->assertSame(1, $exit);
    }

    /** F-P-01-38: drain failures are logged, not silently swallowed. */
    public function test_log1_drain_logs_failure(): void
    {
        $inbox = Mockery::mock(Inbox::class);
        $inbox->shouldReceive('drain')->andThrow(new \RuntimeException('inbox down'));
        $this->app->instance(Inbox::class, $inbox);
        Log::spy();
        $exit = Artisan::call('log1:drain');
        $this->assertSame(1, $exit);
        Log::shouldHaveReceived('error')->once();
    }

    /** F-P-01-40: forensic drain failures are logged. */
    public function test_log2_drain_logs_failure(): void
    {
        $inbox = Mockery::mock(ForensicInbox::class);
        $inbox->shouldReceive('drain')->andThrow(new \RuntimeException('inbox down'));
        $this->app->instance(ForensicInbox::class, $inbox);
        Log::spy();
        $exit = Artisan::call('log2:drain');
        $this->assertSame(1, $exit);
        Log::shouldHaveReceived('error')->once();
    }

    /** F-P-01-39: maintain failures are logged. */
    public function test_log1_maintain_logs_failure(): void
    {
        $rollups = Mockery::mock(Rollups::class);
        $rollups->shouldReceive('run')->andThrow(new \RuntimeException('rollup down'));
        $this->app->instance(Rollups::class, $rollups);
        $this->app->instance(Baselines::class, Mockery::mock(Baselines::class));
        $this->app->instance(Anomalies::class, Mockery::mock(Anomalies::class));
        $this->app->instance(Retention::class, Mockery::mock(Retention::class));
        Log::spy();
        $exit = Artisan::call('log1:maintain', ['task' => 'rollup']);
        $this->assertSame(1, $exit);
        Log::shouldHaveReceived('error')->once();
    }

    /** F-P-01-06: registry sync failures are logged. */
    public function test_autoheal_sync_logs_failure(): void
    {
        $registry = Mockery::mock(ObjectRegistry::class);
        $registry->shouldReceive('syncFromSources')->andThrow(new \RuntimeException('sync down'));
        $this->app->instance(ObjectRegistry::class, $registry);
        $this->app->instance(SystemChecks::class, Mockery::mock(SystemChecks::class));
        Log::spy();
        $exit = Artisan::call('autoheal:sync');
        $this->assertSame(1, $exit);
        Log::shouldHaveReceived('error')->once();
    }

    /** F-P-01-03: autoheal maintain failures are logged. */
    public function test_autoheal_maintain_logs_failure(): void
    {
        $checks = Mockery::mock(SystemChecks::class);
        $checks->shouldReceive('runP05')->andThrow(new \RuntimeException('checks down'));
        $this->app->instance(SystemChecks::class, $checks);
        Log::spy();
        $exit = Artisan::call('autoheal:maintain', ['task' => 'checks']);
        $this->assertSame(1, $exit);
        Log::shouldHaveReceived('error')->once();
    }

    /** F-P-01-16: a second scheduler run inside the window does not re-dispatch. */
    public function test_check_order_dedupes_dispatch(): void
    {
        Queue::fake();
        $plan = $this->makePlan();
        $buyer = $this->makeUser('buyer43@example.com');
        $order = $this->makeOrder($buyer, $plan->id, null, 'P43' . uniqid());
        $order->commission_status = 0;
        $order->status = Order::STATUS_PENDING;
        $order->save();
        Artisan::call('check:order');
        Artisan::call('check:order');
        Queue::assertPushed(\App\Jobs\OrderHandleJob::class, 1);
    }

    /** F-P-01-14: one throwing order must not abort the rest of the batch. */
    public function test_commission_batch_continues_after_order_failure(): void
    {
        $plan = $this->makePlan();
        $inviter = $this->makeUser('inviter43@example.com');
        $buyer1 = $this->makeUser('buyer431@example.com');
        $buyer2 = $this->makeUser('buyer432@example.com');
        $bad = $this->makeOrder($buyer1, $plan->id, $inviter->id, 'P43BAD' . uniqid());
        $good = $this->makeOrder($buyer2, $plan->id, $inviter->id, 'P43GOOD' . uniqid());
        CommissionLog::creating(function ($log) use ($bad) {
            if ($log->trade_no === $bad->trade_no) {
                throw new \RuntimeException('simulated payout failure');
            }
        });
        (new CheckCommission())->autoPayCommission();
        $this->assertSame(1, (int) $bad->fresh()->commission_status);
        $this->assertSame(2, (int) $good->fresh()->commission_status);
        $this->assertSame(1, CommissionLog::count());
    }

    /** F-P-01-18: an offline notification is throttled per server. */
    public function test_check_server_throttles_offline_notification(): void
    {
        Queue::fake();
        $server = Server::create([
            'name' => 'offline-node', 'type' => Server::TYPE_TROJAN, 'host' => '203.0.113.10',
            'port' => 8443, 'server_port' => 8443, 'rate' => '1', 'group_id' => [1], 'enabled' => true,
        ]);
        Cache::put(\App\Utils\CacheKey::get('SERVER_' . strtoupper($server->type) . '_LAST_CHECK_AT', $server->id), time() - 7200);
        Artisan::call('check:server');
        $this->assertTrue(Cache::has('server-offline-notified:' . $server->id));
    }

    /** F-P-01-12: dry-run summary counts renew/reissue separately from issue. */
    public function test_central_cert_dry_run_counts_renewals_separately(): void
    {
        config()->set('suzu_endpoint.cloudflare.central_cert', ['enabled' => true, 'renew_before_days' => 30]);
        $mk = function (string $name, string $domain, array $extra = []) {
            return Server::create([
                'name' => $name, 'type' => Server::TYPE_TROJAN, 'host' => '203.0.113.10',
                'port' => 8443, 'server_port' => 8443, 'rate' => '1', 'group_id' => [1], 'enabled' => true,
                'protocol_settings' => ['tls' => 1],
                'cert_config' => array_merge([
                    'cert_mode' => 'content', 'domain' => $domain,
                    'managed_by' => 'central', 'email' => 'ops@suzu.example',
                ], $extra),
            ]);
        };
        $mk('issue-node', 'issue43.example');
        // Expiring certificate (valid 5 more days) -> renew reason.
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($key, $keyPem);
        $csr = openssl_csr_new(['commonName' => 'renew43.example'], $key, ['digest_alg' => 'sha256']);
        $cert = openssl_csr_sign($csr, null, $key, 5, ['digest_alg' => 'sha256']);
        openssl_x509_export($cert, $certPem);
        $mk('renew-node', 'renew43.example', ['cert_content' => $certPem, 'key_content' => $keyPem]);

        $exit = Artisan::call('certs:central-maintain', ['--dry-run' => true]);
        $certOutput = Artisan::output();
        $this->assertSame(0, $exit, $certOutput);
        $this->assertStringContainsString('issued=1 renewed=1', $certOutput);
    }

    /** F-P-01-49: a name-colliding foreign plan is never overwritten. */
    public function test_machine_plan_seed_refuses_foreign_plan(): void
    {
        $other = ServerGroup::forceCreate(['name' => 'someone-elses-group']);
        $foreign = Plan::create([
            'group_id' => $other->id, 'transfer_enable' => 100, 'name' => \App\Console\Commands\MachinePlanSeed::PLAN_NAME,
            'speed_limit' => null, 'show' => 1, 'sort' => 0, 'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 29],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null, 'sell' => 1, 'device_limit' => null,
            'content' => 'hand-made foreign content',
            'created_at' => time(), 'updated_at' => time(),
        ]);
        $exit = Artisan::call('suzu:machine-plan-seed');
        $this->assertSame(1, $exit);
        $this->assertSame('hand-made foreign content', $foreign->fresh()->content);
    }

    /** F-P-01-21: cleanup still resets every stale user (chunked path). */
    public function test_cleanup_online_status_resets_stale_users(): void
    {
        foreach (range(1, 3) as $i) {
            $this->makeUser("stale43{$i}@example.com", [
                'online_count' => 2,
                'last_online_at' => now()->subHour(),
            ]);
        }
        $exit = Artisan::call('cleanup:online-status');
        $this->assertSame(0, $exit);
        $this->assertSame(0, User::where('online_count', '>', 0)->count());
    }

    /** F-P-01-34: hook listing still finds hooks with the streaming scan. */
    public function test_hook_list_runs(): void
    {
        $exit = Artisan::call('hook:list');
        $this->assertSame(0, $exit);
    }

    /** F-P-01-10+09: sqlite upload must not demand mysql config, and the
     *  failure output must not dump the raw exception text. */
    public function test_backup_sqlite_upload_skips_mysql_config_check(): void
    {
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.mysql.database', null);
        config()->set('cloud_storage.google_cloud.key_file', '/nonexistent/p43-key.json');
        config()->set('cloud_storage.google_cloud.storage_bucket', 'p43-bucket');
        $exit = Artisan::call('backup:database', ['upload' => 'upload']);
        $output = Artisan::output();
        $this->assertSame(1, $exit);
        $this->assertStringNotContainsString('缺少必要配置项: database.connections.mysql', $output);
        $this->assertStringContainsString('数据库备份失败（', $output);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}

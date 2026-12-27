<?php

namespace Tests\Feature\Audit;

use App\Http\Controllers\V2\Admin\Server\ManageController;
use App\Http\Controllers\V2\Admin\Server\RouteController;
use App\Http\Controllers\V2\Admin\ShardController;
use App\Http\Controllers\V2\Admin\StatController;
use App\Http\Controllers\V2\Admin\SuzuEndpointController;
use App\Http\Controllers\V2\Admin\SystemController;
use App\Models\Order;
use App\Models\Server;
use App\Models\ServerShard;
use App\Models\SuzuEndpointBinding;
use App\Models\SuzuEndpointContract;
use App\Models\User;
use App\Services\Shard\ShardAdminService;
use App\Services\Shard\ShardAttributionService;
use App\Services\Shard\ShardEnterpriseGuard;
use App\Services\Shard\ShardLifecycleService;
use App\Services\Shard\ShardMoveExecutor;
use App\Services\Shard\ShardMoveService;
use App\Services\Shard\ShardPhaseService;
use App\Services\SuzuDnsCutoverService;
use App\Services\SuzuEndpointContractService;
use App\Services\SuzuOriginPreflightService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Str;
use Laravel\Horizon\Contracts\JobRepository;
use Mockery;
use Tests\TestCase;

class R2P2047P08PanelTest extends TestCase
{
    use RefreshDatabase;

    // F-P-08-05: update() must re-read the server row inside the
    // transaction (a second retrieval), not act on the pre-transaction
    // snapshot alone.
    public function test_manage_update_rereads_server_inside_transaction(): void
    {
        DB::table('v2_server')->insert([
            'id' => 601, 'type' => 'vless', 'name' => 'r2p47-s-601',
            'host' => 'example.invalid', 'port' => '443', 'server_port' => 443,
            'group_ids' => json_encode(['1']), 'rate' => 1, 'show' => 1,
            'enabled' => 1, 'machine_id' => null, 'shard_id' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $retrievals = 0;
        Server::retrieved(function () use (&$retrievals) {
            $retrievals++;
        });

        $response = (new ManageController)->update(
            Request::create('/', 'POST', ['id' => 601, 'show' => 0])
        );
        $retrievalsDuringUpdate = $retrievals;

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, (int) Server::find(601)->show);
        $this->assertGreaterThanOrEqual(2, $retrievalsDuringUpdate, 'update() must re-read the row under lock inside the transaction');
    }

    // F-P-08-10: save() with a nonexistent id must be a handled fail,
    // not an uncaught Error (500 stack).
    public function test_route_save_with_missing_id_returns_handled_fail(): void
    {
        $response = (new RouteController)->save(Request::create('/', 'POST', [
            'id' => 999999,
            'remarks' => 'r2p47',
            'match' => ['example.com'],
            'action' => 'block',
        ]));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('fail', $response->getData(true)['status']);
    }

    public function test_route_save_create_path_still_works(): void
    {
        $response = (new RouteController)->save(Request::create('/', 'POST', [
            'remarks' => 'r2p47-create',
            'match' => ['example.com'],
            'action' => 'direct',
        ]));
        $this->assertSame(200, $response->getStatusCode());
    }

    // F-P-08-16: DomainException from the shard service layer must be
    // a 422 on assignMachine / machineCarries, like assignServer.
    // ShardAdminService is final and its current code has no live
    // DomainException path for these two methods, so the catch is
    // pinned structurally per method (removing it fails this test),
    // and the live happy path is exercised end-to-end below.
    public function test_shard_assign_machine_domain_exception_becomes_422(): void
    {
        $src = file_get_contents(app_path('Http/Controllers/V2/Admin/ShardController.php'));
        foreach (['assignMachine', 'machineCarries'] as $method) {
            $start = strpos($src, "function {$method}(");
            $this->assertNotFalse($start, $method);
            $body = substr($src, $start, strpos($src, "\n    public function ", $start + 10) - $start);
            $this->assertStringContainsString('catch (\\DomainException $e)', $body, "{$method} must catch DomainException");
            $this->assertStringContainsString('fail([422, $e->getMessage()])', $body, "{$method} must map DomainException to 422");
        }

        // Live happy path through the real controller + services.
        \App\Models\ServerMachine::forceCreate([
            'id' => 5, 'name' => 'r2p47-m-5', 'role' => 'landing',
            'is_active' => 1, 'shard_id' => null, 'carries_enterprise' => 0,
            'token' => Str::random(32),
        ]);
        $controller = app(ShardController::class);
        // R4: direct calls must name their actor explicitly (fail-closed
        // actor()); an in-memory admin identity is the explicit supply.
        $request = Request::create('/', 'POST', ['shard_id' => null]);
        $request->setUserResolver(fn () => (new User)->forceFill(['id' => 1]));
        $r = $controller->assignMachine($request, 5);
        $this->assertSame(200, $r->getStatusCode());
    }

    // F-P-08-17: refusal lists must carry totals + truncation flags.
    public function test_subscription_refusals_reports_truncation(): void
    {
        DB::table('v2_server_shard')->where('id', 1)->delete();
        DB::table('v2_server_shard')->insert([
            'id' => 1, 'name' => 'prep', 'code' => 'prep1',
            'status' => ServerShard::STATUS_PREPARING, 'capacity' => null,
            'subscribe_hosts' => null, 'remark' => 'r2p47',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $rows = [];
        for ($i = 0; $i < 205; $i++) {
            $rows[] = [
                'email' => 'r2p47-' . $i . '@example.invalid',
                'password' => 'password',
                'uuid' => (string) Str::uuid(),
                'token' => bin2hex(random_bytes(16)),
                'balance' => 0, 'transfer_enable' => 0, 'banned' => 0,
                'plan_id' => null, 'group_id' => 1, 'expired_at' => 0,
                'shard_id' => 1, 'shard_kind' => 0,
                'created_at' => time(), 'updated_at' => time(),
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('v2_user')->insert($chunk);
        }

        $controller = app(ShardController::class);
        $method = new \ReflectionMethod($controller, 'subscriptionRefusals');
        $method->setAccessible(true);
        $result = $method->invoke($controller);

        $this->assertArrayHasKey('meta', $result);
        $this->assertSame(205, $result['meta']['total_f']);
        $this->assertSame(200, $result['meta']['returned_f']);
        $this->assertTrue($result['meta']['truncated_f']);
        $this->assertCount(200, $result['items']);
    }

    // F-P-08-22 (money): getOverride commission_pending_total must use
    // the same COMPLETED-only口径 as getStats.
    public function test_override_commission_pending_counts_completed_only(): void
    {
        // Mac has no ext-redis; point the hardcoded redis cache store
        // at an array store (PanelA pattern) - test-local only.
        \Illuminate\Support\Facades\Cache::extend('r2p47-array', fn () => \Illuminate\Support\Facades\Cache::repository(new \Illuminate\Cache\ArrayStore()));
        config(['cache.stores.redis' => ['driver' => 'r2p47-array']]);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');

        $mk = function (int $id, int $status, int $balance) {
            DB::table('v2_order')->insert([
                'id' => $id, 'user_id' => 1, 'plan_id' => 1,
                'invite_user_id' => 9, 'type' => 1, 'period' => 'month_price',
                'trade_no' => 'R2P47-' . $id, 'total_amount' => 100,
                'status' => $status, 'commission_status' => 0,
                'commission_balance' => $balance,
                'created_at' => time(), 'updated_at' => time(),
            ]);
        };
        $mk(1, Order::STATUS_PROCESSING, 100);
        $mk(2, Order::STATUS_COMPLETED, 100);
        $mk(3, Order::STATUS_DISCOUNTED, 100);
        $mk(4, Order::STATUS_COMPLETED, 0);

        // StatisticalService's constructor connects to Redis (absent
        // on this Mac); getOverride() never uses the service, so build
        // the controller with a constructor-less service instance.
        $service = (new \ReflectionClass(\App\Services\StatisticalService::class))->newInstanceWithoutConstructor();
        $result = (new StatController($service))->getOverride(Request::create('/', 'GET'));
        $this->assertSame(1, (int) $result['data']['commission_pending_total']);
    }

    private function endpointFixture(string $finishedAt): array
    {
        $contract = SuzuEndpointContract::create([
            'logical_node_id' => 999, 'version' => 1,
            'legacy_hostname' => 'node.example.test',
            'client_port' => 8443, 'server_port' => 8443,
            'protocol' => 'vless', 'transport' => 'tcp',
            'auth_namespace' => 'user-uuid',
            'contract_hash' => hash('sha256', 'fixture'),
            'status' => 'active',
        ]);
        $binding = SuzuEndpointBinding::create([
            'contract_id' => $contract->id, 'entry_mode' => 'dns',
            'dns_zone_id' => 'zone-1', 'dns_record_id' => 'rec-1',
            'current_entry_ip' => '192.0.2.10', 'health_status' => 'passed',
            'revision' => 3,
            'last_preflight' => [
                'overall' => SuzuEndpointBinding::HEALTH_PASSED,
                'target_ip' => '198.51.100.20',
                'finished_at' => $finishedAt,
            ],
        ]);
        return [$contract, $binding];
    }

    private function cutoverRequest(int $contractId): \Illuminate\Http\Request
    {
        // R2-P3-051 gate: write operations require an authenticated
        // admin (actorId); direct controller calls must present one.
        $admin = User::forceCreate([
            'email' => 'r2p47-cutover-admin@example.test', 'password' => 'x', 'is_admin' => 1,
            'uuid' => (string) Str::uuid(), 'token' => Str::random(32),
        ]);
        $request = Request::create('/', 'POST', [
            'contract_id' => $contractId, 'new_ip' => '198.51.100.20',
            'expected_revision' => 3, 'confirm' => true,
        ]);
        $request->setUserResolver(fn () => $admin);
        return $request;
    }

    // F-P-08-28: a stale passed preflight must not authorise cutover.
    public function test_cutover_rejects_stale_preflight(): void
    {
        [$contract] = $this->endpointFixture(now()->subHours(2)->toIso8601String());
        $dns = Mockery::mock(SuzuDnsCutoverService::class);
        $dns->shouldNotReceive('cutover');
        $controller = new SuzuEndpointController(
            Mockery::mock(SuzuEndpointContractService::class),
            Mockery::mock(SuzuOriginPreflightService::class),
            $dns,
        );
        $response = $controller->cutover($this->cutoverRequest($contract->id));
        $this->assertSame(422, $response->getStatusCode());
    }

    public function test_cutover_accepts_fresh_preflight(): void
    {
        [$contract, $binding] = $this->endpointFixture(now()->subMinutes(5)->toIso8601String());
        $dns = Mockery::mock(SuzuDnsCutoverService::class);
        $dns->shouldReceive('cutover')->once()->andReturn([
            'binding' => $binding, 'change' => null, 'idempotent' => false,
        ]);
        $controller = new SuzuEndpointController(
            Mockery::mock(SuzuEndpointContractService::class),
            Mockery::mock(SuzuOriginPreflightService::class),
            $dns,
        );
        $response = $controller->cutover($this->cutoverRequest($contract->id));
        $this->assertSame(200, $response->getStatusCode());
    }

    // F-P-08-29: secret-shaped keys nested in the binding relation
    // must never reach the frontend.
    public function test_present_contract_redacts_nested_binding_secrets(): void
    {
        [$contract, $binding] = $this->endpointFixture(now()->toIso8601String());
        $binding->setAttribute('api_token', 'SECRET-TOKEN-VALUE');
        $binding->setAttribute('password', 'SECRET-PASSWORD');
        $contract->setRelation('binding', $binding);

        $controller = new SuzuEndpointController(
            Mockery::mock(SuzuEndpointContractService::class),
            Mockery::mock(SuzuOriginPreflightService::class),
            Mockery::mock(SuzuDnsCutoverService::class),
        );
        $method = new \ReflectionMethod($controller, 'presentContract');
        $method->setAccessible(true);
        $data = $method->invoke($controller, $contract);

        $this->assertArrayNotHasKey('api_token', $data['binding']);
        $this->assertArrayNotHasKey('password', $data['binding']);
        $this->assertSame('zone-1', $data['binding']['dns_zone_id']);
        $this->assertStringNotContainsString('SECRET-TOKEN-VALUE', json_encode($data));
    }

    // F-P-08-33: the forensic coverage query must be bounded (LIMIT)
    // and return only shortfall rows.
    public function test_health_activity_coverage_query_is_bounded(): void
    {
        if (!Schema::hasTable('server_machines')) {
            Schema::create('server_machines', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->dateTime('last_seen_at')->nullable();
                $table->boolean('is_active')->default(true);
            });
        }
        if (!Schema::hasTable('servers')) {
            Schema::create('servers', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('machine_id')->nullable();
            });
        }
        $machineId = DB::table('server_machines')->insertGetId([
            'last_seen_at' => now()->toDateTimeString(), 'is_active' => true,
        ]);
        $base = [
            'agent_generation' => 1,
            'window_start_utc' => now('UTC')->subHour()->toDateTimeString(),
            'window_end_utc' => now('UTC')->toDateTimeString(),
            'machine_id' => $machineId,
            'header_digest' => str_repeat('a', 64),
            'declared_shard_total' => 1, 'received_shard_count' => 1,
            'applied_shard_count' => 1, 'observed_connections' => 1,
            'dropped_total' => 0, 'sketch_overflow_users' => 0,
            'mapping_confidence' => 'VERIFIED_DIRECT',
        ];
        $rows = [];
        for ($i = 0; $i < 600; $i++) {
            $rows[] = array_merge($base, [
                'node_id' => 200, 'coverage_ratio' => 1.0, 'coverage_state' => 'measured',
                'window_start_utc' => now('UTC')->subHour()->subMinutes($i)->toDateTimeString(),
            ]);
        }
        for ($i = 0; $i < 3; $i++) {
            $rows[] = array_merge($base, [
                'node_id' => 201, 'coverage_ratio' => 0.5, 'coverage_state' => 'measured',
                'window_start_utc' => now('UTC')->subHour()->subMinutes(1000 + $i)->toDateTimeString(),
            ]);
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('log_forensic_windows')->insert($chunk);
        }

        // Admin gate for the health route (Log3WorkbenchTest pattern),
        // with the redis cache store redirected to array (no ext-redis
        // on this Mac; test-local only).
        \Illuminate\Support\Facades\Cache::extend('r2p47-array', fn () => \Illuminate\Support\Facades\Cache::repository(new \Illuminate\Cache\ArrayStore()));
        config(['cache.stores.redis' => ['driver' => 'r2p47-array']]);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        $admin = User::forceCreate([
            'uuid' => 'r2p47-admin', 'token' => 'r2p47-admin-token',
            'email' => 'r2p47-admin@example.test', 'password' => 'x', 'is_admin' => 1,
        ]);
        \Laravel\Sanctum\Sanctum::actingAs($admin);
        DB::table('v2_settings')->updateOrInsert(
            ['name' => 'log3_investigation_admin_ids'],
            ['value' => (string) $admin->id],
        );

        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            if (str_contains($q->sql, 'log_forensic_windows')) {
                $queries[] = strtolower($q->sql);
            }
        });

        $response = $this->getJson(route('suzu.health.activity', absolute: false));
        $response->assertOk();
        $this->assertCount(3, $response->json('data.log3.forensic_coverage_shortfalls'));
        $this->assertNotEmpty($queries);
        $this->assertTrue(
            collect($queries)->contains(fn ($sql) => str_contains($sql, 'limit')),
            'forensic coverage query must carry a LIMIT'
        );
    }

    // F-P-08-38: Horizon failed jobs must page across chunks - page 3
    // of a 120-job set returns a full 20 rows, not a sliced first chunk.
    public function test_horizon_failed_jobs_pages_across_chunks(): void
    {
        $jobs = [];
        for ($i = 0; $i < 120; $i++) {
            $jobs[] = ['id' => $i + 1, 'failed_at' => 100000 - $i];
        }
        $repo = Mockery::mock(JobRepository::class);
        $repo->shouldReceive('countFailed')->andReturn(120);
        $repo->shouldReceive('getFailed')->andReturnUsing(function ($afterIndex = null) use ($jobs) {
            $start = ($afterIndex === null ? -1 : $afterIndex) + 1;
            return collect(array_slice($jobs, $start, 50));
        });

        $response = (new SystemController)->getHorizonFailedJobs(
            Request::create('/', 'GET', ['current' => 3, 'page_size' => 20]),
            $repo,
        );
        $payload = $response->getData(true);
        $this->assertSame(120, $payload['total']);
        $this->assertCount(20, $payload['data']);
        $this->assertSame(41, $payload['data'][0]['id']);
        $this->assertSame(60, $payload['data'][19]['id']);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}

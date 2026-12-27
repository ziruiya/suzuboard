<?php

namespace Tests\Feature\Audit;

use App\Exceptions\ApiException;
use App\Http\Controllers\V2\Admin\Server\ManageController;
use App\Http\Controllers\V2\Admin\Server\RouteController;
use App\Http\Controllers\V2\Admin\ShardController;
use App\Http\Controllers\V2\Admin\StatController;
use App\Http\Controllers\V2\Admin\SuzuEndpointController;
use App\Http\Controllers\V2\Admin\SuzuHealthController;
use App\Http\Controllers\V2\Admin\SystemController;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\ServerShard;
use App\Models\ShardMove;
use App\Models\SuzuEndpointBinding;
use App\Models\SuzuEndpointContract;
use App\Models\User;
use App\Services\Shard\ShardAttributionService;
use App\Services\SuzuDnsCutoverService;
use App\Services\SuzuEndpointContractService;
use App\Services\SuzuOriginPreflightService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class R2P3051P08PanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
    }

    private function serverRow(int $id, array $extra = []): void
    {
        DB::table('v2_server')->insert($extra + [
            'id' => $id, 'type' => 'vless', 'name' => 'p51-s-' . $id,
            'host' => 'example.invalid', 'port' => '443', 'server_port' => 443,
            'group_ids' => json_encode(['1']), 'rate' => 1, 'show' => 1,
            'enabled' => 1, 'machine_id' => null, 'shard_id' => null,
            'parent_id' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function userRow(array $attrs = []): User
    {
        return User::forceCreate($attrs + [
            'email' => 'p51-' . Str::uuid() . '@example.invalid',
            'password' => 'password',
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0, 'transfer_enable' => 0, 'banned' => 0,
            'plan_id' => null, 'group_id' => 1, 'expired_at' => 0,
            'shard_id' => null, 'shard_kind' => 0,
        ]);
    }

    private function shardRow(int $id, int $status = 0): void
    {
        DB::table('v2_server_shard')->where('id', $id)->delete();
        DB::table('v2_server_shard')->insert([
            'id' => $id, 'name' => 'p51-g' . $id, 'code' => 'p51g' . $id,
            'status' => $status, 'capacity' => null, 'subscribe_hosts' => null,
            'remark' => 'p51', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function statController(): StatController
    {
        $service = (new \ReflectionClass(\App\Services\StatisticalService::class))
            ->newInstanceWithoutConstructor();
        return new StatController($service);
    }

    // ---------- ManageController ----------

    // F-P-08-01: one groups query for the whole node list.
    public function test_get_nodes_batches_group_and_parent_queries(): void
    {
        DB::table('v2_server_group')->insert([
            ['id' => 1, 'name' => 'g-one', 'created_at' => time(), 'updated_at' => time()],
            ['id' => 2, 'name' => 'g-two', 'created_at' => time(), 'updated_at' => time()],
        ]);
        $this->serverRow(11, ['group_ids' => json_encode(['1', '2'])]);
        $this->serverRow(12, ['group_ids' => json_encode(['1'])]);
        $this->serverRow(13, ['group_ids' => json_encode(['2']), 'parent_id' => 11]);

        $groupQueries = 0;
        DB::listen(function ($q) use (&$groupQueries) {
            if (str_contains($q->sql, 'v2_server_group')) {
                $groupQueries++;
            }
        });
        $response = (new ManageController)->getNodes(Request::create('/', 'GET'));
        $data = $response->getData(true)['data'];
        $byId = collect($data)->keyBy('id');
        $this->assertSame(['g-one', 'g-two'], collect($byId[11]['groups'])->pluck('name')->all());
        $this->assertSame(11, (int) $byId[13]['parent']['id']);
        $this->assertSame(1, $groupQueries, 'groups must be batch-loaded in one query');
    }

    // F-P-08-02: sort() works and the dead ini_set is gone.
    public function test_sort_updates_order_without_ini_set(): void
    {
        $this->serverRow(21);
        $response = (new ManageController)->sort(Request::create('/', 'POST', [
            ['id' => 21, 'order' => 7],
        ]));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(7, (int) DB::table('v2_server')->where('id', 21)->value('sort'));
        $src = file_get_contents(app_path('Http/Controllers/V2/Admin/Server/ManageController.php'));
        $this->assertStringNotContainsString("ini_set('post_max_size'", $src);
    }

    // F-P-08-03/04: defensive guards (ServerSave already requires
    // type and suzu_profile.code on the validated path - see build
    // note; these pin the controller-level defence in depth).
    public function test_save_defensive_guards_present(): void
    {
        $src = file_get_contents(app_path('Http/Controllers/V2/Admin/Server/ManageController.php'));
        $this->assertStringContainsString("(\$params['type'] ?? null) === \$server->type", $src);
        $this->assertStringContainsString("empty(\$profile['code'])", $src);
        $this->assertStringContainsString('suzu_profile.code 不能为空', $src);
    }

    // F-P-08-06: batchDelete of only-nonexistent ids is a failure,
    // not a success; drop() still deletes.
    public function test_batch_delete_zero_rows_fails_and_drop_works(): void
    {
        $c = new ManageController;
        $r = $c->batchDelete(Request::create('/', 'POST', ['ids' => [987001, 987002]]));
        $this->assertSame(500, $r->getStatusCode());

        $this->serverRow(31);
        $r = $c->drop(Request::create('/', 'POST', ['id' => 31]));
        $this->assertSame(200, $r->getStatusCode());
        $this->assertNull(Server::find(31));

        $this->serverRow(32);
        $this->serverRow(33);
        $r = $c->batchDelete(Request::create('/', 'POST', ['ids' => [32, 33]]));
        $this->assertSame(200, $r->getStatusCode());
        $this->assertSame(0, Server::whereIn('id', [32, 33])->count());
    }

    // F-P-08-07: copy() duplicates the SuzuNodeProfile too.
    public function test_copy_duplicates_profile(): void
    {
        $this->serverRow(41);
        \App\Models\SuzuNodeProfile::create([
            'server_id' => 41, 'profile_code' => 'sw1', 'schema_version' => 1,
            'relay_policy' => 'required', 'rollout_stage' => 'draft',
            'client_policy' => 'standard', 'udp_enabled' => 0,
        ]);
        $r = (new ManageController)->copy(Request::create('/', 'POST', ['id' => 41]));
        $this->assertSame(200, $r->getStatusCode());
        $copy = Server::where('id', '!=', 41)->first();
        $this->assertNotNull($copy);
        $profile = \App\Models\SuzuNodeProfile::where('server_id', $copy->id)->first();
        $this->assertNotNull($profile, 'copied node must carry the source profile');
        $this->assertSame('sw1', $profile->profile_code);
    }

    // F-P-08-08/09: ECH public_name required + must be a hostname.
    public function test_ech_public_name_validation(): void
    {
        $c = new ManageController;
        foreach ([[], ['public_name' => 'bad name!'], ['public_name' => 'exa mple.com'],
                  ['public_name' => str_repeat('a', 250) . '.com'],
                  ['public_name' => '-lead.example.com'], ['public_name' => 'under_score.example.com']] as $payload) {
            try {
                $c->generateEchKey(Request::create('/', 'POST', $payload));
                $this->fail('payload must be rejected: ' . json_encode($payload));
            } catch (ApiException $e) {
                $this->assertStringContainsString('valid domain', $e->getMessage());
            }
        }
        $r = $c->generateEchKey(Request::create('/', 'POST', ['public_name' => 'ech.example.org']));
        $this->assertSame(200, $r->getStatusCode());
        $config = base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $r->getData(true)['data']['config']));
        $this->assertStringContainsString('ech.example.org', $config);
    }

    // ---------- RouteController ----------

    // F-P-08-11: match '0' survives filtering; nested/non-string
    // values are rejected.
    public function test_route_save_validation_and_zero_match(): void
    {
        $c = new RouteController;
        $r = $c->save(Request::create('/', 'POST', [
            'remarks' => 'p51', 'match' => ['0', '', 'example.com'],
            'action' => 'block', 'action_value' => 'x',
        ]));
        $this->assertSame(200, $r->getStatusCode());
        $row = \App\Models\ServerRoute::first();
        $this->assertSame(['0', 'example.com'], array_values((array) $row->match));

        foreach ([
            ['remarks' => 'x', 'match' => [['nested']], 'action' => 'block'],
            ['remarks' => ['a'], 'match' => ['a.com'], 'action' => 'block'],
            ['remarks' => 'x', 'match' => ['a.com'], 'action' => 'block', 'action_value' => ['v']],
            ['remarks' => str_repeat('r', 256), 'match' => ['a.com'], 'action' => 'block'],
        ] as $bad) {
            try {
                $c->save(Request::create('/', 'POST', $bad));
                $this->fail('payload must fail validation: ' . json_encode($bad));
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
    }

    // F-P-08-12/13: TODO marker gone; fetch uses success() wrapper.
    public function test_route_fetch_wrapper_and_todo_removed(): void
    {
        $src = file_get_contents(app_path('Http/Controllers/V2/Admin/Server/RouteController.php'));
        $this->assertStringNotContainsString('TODO: remove on 1.8.0', $src);
        \App\Models\ServerRoute::create([
            'remarks' => 'p51-f', 'match' => ['a.com'], 'action' => 'direct',
        ]);
        $r = (new RouteController)->fetch(Request::create('/', 'GET'));
        $data = $r->getData(true);
        $this->assertSame('success', $data['status']);
        $this->assertCount(1, $data['data']);
    }

    // ---------- ShardController ----------

    // F-P-08-14: list() query count stays flat as shards grow, and
    // the batched counts/metrics equal the per-shard definitions.
    public function test_shard_list_batched_counts_and_flat_queries(): void
    {
        $this->shardRow(1, ServerShard::STATUS_SERVING);
        $this->serverRow(51, ['shard_id' => 1]);
        $this->serverRow(52, ['shard_id' => 1]);
        ServerMachine::forceCreate([
            'id' => 51, 'name' => 'p51-m51', 'role' => 'landing', 'is_active' => 1,
            'shard_id' => 1, 'carries_enterprise' => 0, 'token' => Str::random(32),
        ]);
        $paid = $this->userRow(['shard_id' => 1, 'shard_kind' => ShardAttributionService::KIND_FORMAL,
            'plan_id' => 3, 'expired_at' => time() + 86400]);
        $this->userRow(['shard_id' => 1]);
        DB::table('v2_shard_fulfillment_exception')->insert([
            'user_id' => $paid->id, 'order_id' => 1, 'reason' => 'x',
            'state' => \App\Models\ShardFulfillmentException::STATE_OPEN,
            'created_at' => time(),
        ]);

        $controller = app(ShardController::class);
        $countQueries = function () use ($controller) {
            $n = 0;
            DB::listen(function () use (&$n) { $n++; });
            $controller->list(Request::create('/', 'GET'));
            return $n;
        };
        $q1 = $countQueries();
        $response = $controller->list(Request::create('/', 'GET'));
        $shards = collect($response->getData(true)['data']['shards'])->keyBy('id');
        $this->assertSame(2, $shards[1]['server_count']);
        $this->assertSame(1, $shards[1]['machine_count']);
        $this->assertSame(2, $shards[1]['attributed_users']);
        $this->assertSame(1, $shards[1]['open_exceptions']);
        $this->assertSame(1, $shards[1]['effective_paid']);
        $this->assertSame(1, $shards[1]['occupancy']);

        for ($i = 2; $i <= 6; $i++) {
            $this->shardRow($i, ServerShard::STATUS_SERVING);
        }
        $q2 = $countQueries();
        $this->assertLessThanOrEqual($q1 + 2, $q2, "list() queries must not scale per shard ({$q1} -> {$q2})");
    }

    // F-P-08-15: subscribe_hosts shape enforced at the controller.
    public function test_shard_update_subscribe_hosts_shape(): void
    {
        $this->shardRow(1);
        $controller = app(ShardController::class);
        // R4: direct calls supply their actor explicitly (fail-closed
        // actor()); same setUserResolver form as exceptionRepair below.
        $admin = $this->userRow(['is_admin' => 1]);
        $asAdmin = function (array $params) use ($admin) {
            $request = Request::create('/', 'POST', $params);
            $request->setUserResolver(fn () => $admin);
            return $request;
        };
        foreach ([[['nested']], [123], 42] as $bad) {
            try {
                $controller->update($asAdmin(['subscribe_hosts' => $bad]), 1);
                $this->fail('subscribe_hosts must be rejected: ' . json_encode($bad));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('subscribe_hosts', $e->errors());
            }
        }
        $r = $controller->update($asAdmin([
            'subscribe_hosts' => ['a.example.org', 'b.example.org'],
        ]), 1);
        $this->assertSame(200, $r->getStatusCode());
        $this->assertSame(['a.example.org', 'b.example.org'],
            ServerShard::find(1)->subscribe_hosts);
    }

    // F-P-08-18: G-class behaviour identical, driven by the service
    // constant (no plan-id literals left in the controller method).
    public function test_refusals_g_class_rules(): void
    {
        $this->userRow(['plan_id' => 1, 'shard_kind' => ShardAttributionService::KIND_TEMPORARY]);
        $this->userRow(['plan_id' => 1, 'shard_kind' => ShardAttributionService::KIND_FORMAL]);
        $this->userRow(['plan_id' => 4, 'shard_kind' => ShardAttributionService::KIND_FORMAL]);
        $this->userRow(['plan_id' => 2, 'shard_kind' => ShardAttributionService::KIND_TEMPORARY]);
        $this->userRow(['plan_id' => 2, 'shard_kind' => ShardAttributionService::KIND_LEGACY]);

        $controller = app(ShardController::class);
        $m = new \ReflectionMethod($controller, 'subscriptionRefusals');
        $m->setAccessible(true);
        $result = $m->invoke($controller);
        // F-P-08-17 (merged shape): the method returns
        // {items: [...rows], meta: {...totals/truncation}}; the
        // per-user rows with their 'classes' live under 'items'.
        $g = collect($result['items'])->filter(fn ($r) => in_array('G', $r['classes'], true));
        $this->assertSame(3, $g->count());
        $this->assertSame([1 => ShardAttributionService::KIND_FORMAL,
            2 => ShardAttributionService::KIND_LEGACY,
            4 => ShardAttributionService::KIND_TEMPORARY],
            array_intersect_key(ShardAttributionService::PLAN_REQUIRED_KIND, array_flip([1, 2, 4])));
        $src = file_get_contents(app_path('Http/Controllers/V2/Admin/ShardController.php'));
        $start = strpos($src, 'function subscriptionRefusals');
        $body = substr($src, $start, strpos($src, "\n    public function ", $start + 10) - $start);
        $this->assertStringNotContainsString("where('plan_id', 1)", $body);
        $this->assertStringContainsString('PLAN_REQUIRED_KIND', $body);
    }

    // F-P-08-19: repair happy path; order re-read inside the
    // transaction; no $openError residue.
    public function test_exception_repair_rereads_order_in_transaction(): void
    {
        $this->shardRow(2, ServerShard::STATUS_SERVING);
        DB::table('v2_server_shard')->where('id', 2)->update(['capacity' => 100]);
        \App\Models\Plan::forceCreate([
            'id' => 3, 'group_id' => 1, 'name' => 'p51-plan', 'transfer_enable' => 200,
            'show' => 1, 'sort' => 0, 'renew' => 1, 'sell' => 1,
            'prices' => [\App\Models\Plan::PERIOD_MONTHLY => 29],
            'reset_traffic_method' => \App\Models\Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
        ]);
        $user = $this->userRow(['plan_id' => 3, 'expired_at' => time() + 86400]);
        DB::table('v2_order')->insert([
            'id' => 71, 'user_id' => $user->id, 'plan_id' => 3, 'type' => 1,
            'period' => 'month_price', 'trade_no' => 'P51-71', 'total_amount' => 100,
            'status' => \App\Models\Order::STATUS_COMPLETED, 'paid_at' => time(),
            'created_at' => time(), 'updated_at' => time(),
        ]);
        $exceptionId = DB::table('v2_shard_fulfillment_exception')->insertGetId([
            'user_id' => $user->id, 'order_id' => 71, 'reason' => 'x',
            'state' => \App\Models\ShardFulfillmentException::STATE_OPEN,
            'created_at' => time(),
        ]);
        $admin = $this->userRow(['is_admin' => 1]);
        $request = Request::create('/', 'POST', ['target_shard_id' => 2]);
        $request->setUserResolver(fn () => $admin);
        $r = app(ShardController::class)->exceptionRepair($request, $exceptionId);
        $this->assertSame(200, $r->getStatusCode());
        $data = $r->getData(true)['data'];
        $this->assertNull($data['open_error']);
        $this->assertSame(\App\Models\Order::STATUS_COMPLETED, $data['order']['status']);

        $src = file_get_contents(app_path('Http/Controllers/V2/Admin/ShardController.php'));
        $this->assertStringNotContainsString('$openError', $src);
        $this->assertStringContainsString('lockForUpdate()->find($exception->order_id)', $src);
    }

    // F-P-08-20: in_flight_move is whitelisted via movePayload().
    public function test_user_attribution_move_whitelist(): void
    {
        $user = $this->userRow();
        $move = ShardMove::forceCreate([
            'user_id' => $user->id, 'from_shard_id' => null, 'to_shard_id' => 2,
            'state' => ShardMove::STATE_PREPARED, 'prepared_at' => time(), 'actor' => 'admin:1',
        ]);
        $move->setAttribute('internal_debug_blob', 'MUST-NOT-LEAK');
        // Persist a real extra attribute value through the model instance
        // returned by the controller path: emulate by checking the keys.
        $r = app(ShardController::class)->userAttribution(Request::create('/', 'GET'), $user->id);
        $inFlight = $r->getData(true)['data']['in_flight_move'];
        $this->assertSame((int) $move->id, $inFlight['id']);
        $this->assertSame(
            ['id', 'user_id', 'from_shard_id', 'to_shard_id', 'state', 'prepared_at',
             'committed_at', 'converged_at', 'verify_first_at', 'failure_reason', 'actor'],
            array_keys($inFlight)
        );
    }

    // ---------- StatController ----------

    // F-P-08-21/26: online-node count equals the accessor semantics
    // via the shared helper used by both endpoints.
    public function test_online_node_count_matches_accessor(): void
    {
        $this->serverRow(61);
        $this->serverRow(62);
        $this->serverRow(63);
        // last_check_at is a cache-backed accessor (see build note).
        Cache::put(\App\Utils\CacheKey::get('SERVER_VLESS_LAST_CHECK_AT', 61), time(), 3600);
        Cache::put(\App\Utils\CacheKey::get('SERVER_VLESS_LAST_CHECK_AT', 62), time() - 1000, 3600);
        $result = $this->statController()->getOverride(Request::create('/', 'GET'));
        $this->assertSame(1, $result['data']['online_nodes']);
        $src = file_get_contents(app_path('Http/Controllers/V2/Admin/StatController.php'));
        $this->assertSame(3, substr_count($src, 'onlineNodeCount'));
        $this->assertStringNotContainsString('Server::all()', $src);
    }

    // F-P-08-23: empty statistics report null dates, not 1970.
    public function test_get_order_empty_summary_dates_are_null(): void
    {
        $result = $this->statController()->getOrder(Request::create('/', 'GET'));
        $this->assertNull($result['data']['summary']['start_date']);
        $this->assertNull($result['data']['summary']['end_date']);
    }

    // F-P-08-24: pageSize clamped to 100.
    public function test_get_stat_user_pagesize_clamped(): void
    {
        $user = $this->userRow();
        $rows = [];
        for ($i = 0; $i < 150; $i++) {
            $rows[] = ['user_id' => $user->id, 'server_rate' => 1, 'u' => 1, 'd' => 1,
                'record_type' => 'd', 'record_at' => 1700000000 + $i,
                'created_at' => time(), 'updated_at' => time()];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('v2_stat_user')->insert($chunk);
        }
        $result = $this->statController()->getStatUser(Request::create('/', 'GET', [
            'user_id' => $user->id, 'pageSize' => 100000,
        ]));
        $this->assertSame(150, $result['total']);
        $this->assertCount(100, $result['data']);
    }

    // F-P-08-25: type whitelist on getStatRecord.
    public function test_get_stat_record_type_whitelist(): void
    {
        $c = $this->statController();
        try {
            $c->getStatRecord(Request::create('/', 'GET', ['type' => 'bogus_type']));
            $this->fail('bogus type must fail validation');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('type', $e->errors());
        }
        $service = (new \ReflectionClass(\App\Services\StatisticalService::class))
            ->newInstanceWithoutConstructor();
        $service->setStartAt(strtotime('-1 day'));
        $service->setEndAt(time() + 3600);
        $result = (new StatController($service))->getStatRecord(
            Request::create('/', 'GET', ['type' => 'register_count']));
        $this->assertSame([], $result['data'] === null ? [] : (is_array($result['data']) ? $result['data'] : iterator_to_array($result['data'])));
    }

    // F-P-08-27: growth from a zero previous base is null, not 0.
    public function test_traffic_rank_change_from_zero_base_is_null(): void
    {
        $now = time();
        DB::table('v2_stat_server')->insert([
            'server_id' => 61, 'server_type' => 'vless', 'u' => 500, 'd' => 500, 'record_at' => $now - 3600,
            'record_type' => 'd', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $result = $this->statController()->getTrafficRank(Request::create('/', 'GET', [
            'type' => 'node', 'start_time' => $now - 86400, 'end_time' => $now,
        ]));
        $this->assertCount(1, $result['data']);
        $this->assertNull($result['data'][0]['change']);
        $this->assertSame(0, (int) $result['data'][0]['previousValue']);
    }

    // ---------- SuzuEndpointController ----------

    private function endpointController(): SuzuEndpointController
    {
        return new SuzuEndpointController(
            Mockery::mock(SuzuEndpointContractService::class),
            Mockery::mock(SuzuOriginPreflightService::class),
            Mockery::mock(SuzuDnsCutoverService::class),
        );
    }

    private function contractRow(int $node, int $version): SuzuEndpointContract
    {
        return SuzuEndpointContract::create([
            'logical_node_id' => $node, 'version' => $version,
            'legacy_hostname' => 'node' . $node . '.example.test',
            'client_port' => 8443, 'server_port' => 8443,
            'protocol' => 'vless', 'transport' => 'tcp',
            'auth_namespace' => 'user-uuid',
            'contract_hash' => hash('sha256', 'fixture-' . $node . '-' . $version),
            'status' => 'active',
        ]);
    }

    // F-P-08-30: changes() discloses total + truncation.
    public function test_changes_discloses_truncation(): void
    {
        $contract = $this->contractRow(901, 1);
        $rows = [];
        for ($i = 0; $i < 205; $i++) {
            $rows[] = ['contract_id' => $contract->id, 'action' => 'snapshot',
                'actor_id' => 1, 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('suzu_endpoint_changes')->insert($chunk);
        }
        $r = $this->endpointController()->changes(Request::create('/', 'GET'));
        $this->assertCount(200, $r->getData(true)['data']);
        $this->assertSame('205', $r->headers->get('X-Total-Count'));
        $this->assertSame('1', $r->headers->get('X-Truncated'));
    }

    // F-P-08-31: writes refuse a null actor.
    public function test_snapshot_requires_actor(): void
    {
        $this->serverRow(91);
        $r = $this->endpointController()->snapshot(Request::create('/', 'POST', [
            'server_id' => 91, 'confirm' => true,
        ]));
        $this->assertSame(401, $r->getStatusCode());
    }

    // F-P-08-32: contracts() capped at 200 with disclosure headers.
    public function test_contracts_capped_with_headers(): void
    {
        for ($i = 0; $i < 205; $i++) {
            $this->contractRow(1000 + $i, 1);
        }
        $r = $this->endpointController()->contracts(Request::create('/', 'GET'));
        $this->assertCount(200, $r->getData(true)['data']);
        $this->assertSame('205', $r->headers->get('X-Total-Count'));
        $this->assertSame('1', $r->headers->get('X-Truncated'));
    }

    // ---------- SuzuHealthController ----------

    // F-P-08-34/35/37: deterministic slice order, cleanup column
    // whitelist, bounded entries - pinned at the query source plus
    // one live activity() pass for the ordering/columns.
    public function test_health_activity_slices_order_cleanup_columns_entries_bound(): void
    {
        $base = [
            'machine_id' => 1, 'node_id' => 7, 'agent_generation' => 1,
            'entry_mapping_id' => 1, 'entry_mapping_version' => 'v1',
            'window_start_utc' => now()->subHour()->toDateTimeString(),
            'window_end_utc' => now()->toDateTimeString(),
            'row_count' => 1, 'sha256' => str_repeat('a', 64),
            'freeze_reason' => 'x', 'operator' => 'p51',
            'expires_at' => now()->addDay()->toDateTimeString(),
        ];
        $sameTime = now()->toDateTimeString();
        foreach ([1, 2, 3] as $i) {
            DB::table('log3_evidence_slices')->insert($base + [
                'command_id' => 5000 + $i, 'received_at' => $sameTime,
            ]);
        }
        DB::table('log3_access_audit')->insert([
            'actor_type' => 'admin', 'actor_id' => '1', 'action' => 'cleanup',
            'target_type' => 'slice', 'target_id' => '9',
            'scope' => json_encode(['success' => true]),
            'reason' => 'INTERNAL-NOTE-MUST-NOT-SHIP',
            'created_at' => now()->toDateTimeString(),
        ]);
        $entryRows = [];
        for ($i = 0; $i < 505; $i++) {
            $entryRows[] = ['provider' => 'p51', 'entry_key' => 'k' . $i,
                'hostname' => 'h' . $i . '.example', 'kind' => 'direct',
                'shared_flag' => 'unknown', 'config_version' => 1,
                'created_at' => now()->toDateTimeString(), 'updated_at' => now()->toDateTimeString()];
        }
        foreach (array_chunk($entryRows, 200) as $chunk) {
            DB::table('log_entries')->insert($chunk);
        }

        $r = (new SuzuHealthController)->activity();
        $data = $r->getData(true)['data'];
        $sliceIds = collect($data['log3']['slices'])->pluck('id')->all();
        $this->assertSame([3, 2, 1], array_map('intval', $sliceIds), 'same-second slices must order by id DESC');
        $cleanup = $data['log3']['slice_expiry_outcomes'][0];
        $this->assertArrayNotHasKey('reason', $cleanup);
        $this->assertArrayHasKey('scope', $cleanup);
        $this->assertCount(500, $data['log_entries']);
    }

    // F-P-08-36: counters are cached across immediate calls.
    public function test_health_counters_cached_briefly(): void
    {
        $c = new SuzuHealthController;
        $first = $c->activity()->getData(true)['data']['counters']['observations_total'];
        DB::table('autoheal_observations')->insert([
            'object_id' => 1, 'source' => 'probe', 'signal' => 'x',
            'value' => json_encode(['v' => 1]),
            'observed_at' => now()->toDateTimeString(),
            'received_at' => now()->toDateTimeString(),
            'evidence_expires_at' => now()->addDay()->toDateTimeString(),
        ]);
        $second = $c->activity()->getData(true)['data']['counters']['observations_total'];
        $this->assertSame($first, $second, 'counters must come from the 60s cache on the second call');
        Cache::flush();
        $third = $c->activity()->getData(true)['data']['counters']['observations_total'];
        $this->assertSame($first + 1, $third);
    }

    // ---------- SystemController ----------

    // F-P-08-39: pageSize upper bound on both endpoints.
    public function test_audit_log_pagesize_capped(): void
    {
        $rows = [];
        for ($i = 0; $i < 150; $i++) {
            $rows[] = ['admin_id' => 1, 'action' => 'x.y', 'method' => 'GET',
                'uri' => '/p51/' . $i, 'request_data' => null,
                'created_at' => time(), 'updated_at' => time()];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('v2_admin_audit_log')->insert($chunk);
        }
        $r = (new SystemController)->getAuditLog(Request::create('/', 'GET', ['page_size' => 100000]));
        $payload = json_decode($r->getContent(), true);
        $this->assertCount(100, $payload['data']);
        $this->assertSame(150, $payload['total']);
    }

    // F-P-08-40: LIKE wildcards in the keyword are escaped in the
    // generated binding (MySQL LIKE semantics honour \% and \_;
    // Log3BrowseController uses the same pattern).
    public function test_audit_log_keyword_escaped_in_binding(): void
    {
        $bindings = [];
        DB::listen(function ($q) use (&$bindings) {
            if (str_contains($q->sql, 'v2_admin_audit_log') && str_contains($q->sql, 'like')) {
                $bindings = array_merge($bindings, $q->bindings);
            }
        });
        (new SystemController)->getAuditLog(Request::create('/', 'GET', ['keyword' => 'a%b_c']));
        $this->assertContains('%a\\%b\\_c%', $bindings);
    }

    // F-P-08-41: unused ResponseEnum import removed.
    public function test_system_controller_unused_import_removed(): void
    {
        $src = file_get_contents(app_path('Http/Controllers/V2/Admin/SystemController.php'));
        $this->assertStringNotContainsString('ResponseEnum', $src);
        $horizon = file_get_contents(app_path('Http/Controllers/V2/Admin/SystemController.php'));
        $this->assertStringContainsString('min(100, max(10', $horizon);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}

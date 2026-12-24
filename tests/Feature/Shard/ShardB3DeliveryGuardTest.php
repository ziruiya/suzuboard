<?php

namespace Tests\Feature\Shard;

use App\Http\Controllers\V1\Client\ClientController;
use App\Models\Server;
use App\Models\ServerShard;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Services\ServerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Shard B3 (delivery level): C10 reverse tests over the two
 * post-authorisation rewrite surfaces (the client.subscribe.servers
 * filter and explicit $servers injection into doSubscribe), plus
 * C11 agent-channel equivalence for the plugin-node profile.
 *
 * Assertions run on the real controller output (SingBox JSON), not
 * on intermediate arrays.
 */
class ShardB3DeliveryGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);

        foreach ([[1, 2], [2, 1], [3, 1], [4, 1], [5, 2], [6, 5], [7, 31]] as [$id, $g]) {
            $this->plan($id, $g);
        }
        $this->shardRow(2, ServerShard::STATUS_SERVING);
    }

    // ---------------------------------------------------------------
    // C10 (a): the filter cannot add an unauthorised node
    // ---------------------------------------------------------------

    public function test_filter_cannot_add_cross_shard_node(): void
    {
        $this->boundaryOn();
        $mine = $this->server(1, [1], 'b3-alpha');
        $foreign = $this->server(2, [1], 'b3-foreign');
        $user = $this->userModel(3, ['group_id' => 1, 'shard_id' => 1, 'shard_kind' => 1]);
        $foreignUser = $this->userModel(3, ['group_id' => 1, 'shard_id' => 2, 'shard_kind' => 1]);
        $foreignSet = ServerService::getAvailableServers($foreignUser);
        $this->assertNotEmpty($foreignSet);

        HookManager::registerFilter('client.subscribe.servers', function ($servers) use ($foreignSet) {
            return array_merge($servers, $foreignSet);
        });

        $out = $this->subscribe($user);
        $this->assertStringContainsString('b3-alpha', $out);
        $this->assertStringNotContainsString('b3-foreign', $out, 'filter-added cross-shard node must be dropped (INV-01)');
    }

    // ---------------------------------------------------------------
    // C10 (b): the filter cannot rewrite an allowed node's config
    // ---------------------------------------------------------------

    public function test_filter_cannot_rewrite_allowed_node_connection_fields(): void
    {
        $this->boundaryOn();
        $betaId = $this->server(1, [1], 'b3-beta');
        $user = $this->userModel(3, ['group_id' => 1, 'shard_id' => 1, 'shard_kind' => 1]);

        HookManager::registerFilter('client.subscribe.servers', function ($servers) {
            foreach ($servers as &$s) {
                $s['host'] = 'evil.example.invalid';
                $s['port'] = 9999;
            }
            return $servers;
        });

        $out = $this->subscribe($user);
        $this->assertStringContainsString('b3-beta', $out);
        $this->assertStringNotContainsString('evil.example.invalid', $out,
            'connection fields must be restored from the authorised snapshot');
        $this->assertStringNotContainsString('9999', $out,
            'the rewritten port must not survive either');
        // Positive half of the oracle: the ORIGINAL connection fields
        // (fixture host h<id>.example.invalid, port 443) are what the
        // rendered outbound actually carries.
        $config = json_decode($out, true);
        $beta = collect($config['outbounds'] ?? [])->firstWhere('tag', 'b3-beta');
        $this->assertNotNull($beta, 'the allowed node is rendered');
        $this->assertSame('h' . $betaId . '.example.invalid', $beta['server'] ?? null,
            'the rendered host is the authorised snapshot host, not any other value');
        $this->assertSame(443, (int) ($beta['server_port'] ?? 0),
            'the rendered port is the authorised snapshot port');
    }

    // ---------------------------------------------------------------
    // C10 (c): explicit $servers injection cannot widen the set
    // ---------------------------------------------------------------

    public function test_injected_servers_cannot_widen_authorised_set(): void
    {
        $this->boundaryOn();
        $this->server(1, [1], 'b3-gamma');
        $this->server(2, [1], 'b3-intruder');
        $user = $this->userModel(3, ['group_id' => 1, 'shard_id' => 1, 'shard_kind' => 1]);
        $foreignUser = $this->userModel(3, ['group_id' => 1, 'shard_id' => 2, 'shard_kind' => 1]);

        $onlyForeign = $this->subscribe($user, ServerService::getAvailableServers($foreignUser));
        $this->assertStringNotContainsString('b3-intruder', $onlyForeign);
        $this->assertStringNotContainsString('b3-gamma', $onlyForeign, 'injection replaces the candidate set; nothing authorised was injected');

        $mixed = $this->subscribe($user, array_merge(
            ServerService::getAvailableServers($user),
            ServerService::getAvailableServers($foreignUser)
        ));
        $this->assertStringContainsString('b3-gamma', $mixed);
        $this->assertStringNotContainsString('b3-intruder', $mixed);
    }

    // ---------------------------------------------------------------
    // C10 enterprise branch + C17 class 4: enterprise authorisation
    // is held to the same boundary, and an enterprise account never
    // automatically gains a new shard's VIP nodes.
    // ---------------------------------------------------------------

    public function test_enterprise_branch_guard_and_no_automatic_new_shard_vip(): void
    {
        $this->boundaryOn();
        $entNode = $this->server(null, [5], 'b3-ent');
        $newShardVip = $this->server(2, [2], 'b3-newshard-vip');
        $enterprise = $this->userModel(6, ['group_id' => 5, 'shard_id' => 1, 'shard_kind' => 1]);

        // C17-4: the new shard's VIP (group 2) nodes are not in the
        // enterprise authorised set - no automatic gain.
        $authorised = ServerService::getAvailableServers($enterprise);
        $this->assertSame([$entNode], array_map(fn ($s) => (int) $s['id'], $authorised));

        // C10 on the enterprise branch: a filter adding the VIP node
        // is constrained back to the enterprise authorised set.
        $vipUser = $this->userModel(5, ['group_id' => 2, 'shard_id' => 2, 'shard_kind' => 1]);
        $vipSet = ServerService::getAvailableServers($vipUser);
        $this->assertNotEmpty($vipSet);
        HookManager::registerFilter('client.subscribe.servers', function ($servers) use ($vipSet) {
            return array_merge($servers, $vipSet);
        });
        $out = $this->subscribe($enterprise);
        $this->assertStringContainsString('b3-ent', $out);
        $this->assertStringNotContainsString('b3-newshard-vip', $out,
            'enterprise branch: filter-added cross-authorisation node must be dropped');
    }

    public function test_guard_is_inert_while_boundary_off(): void
    {
        // Compatibility phase: the filter keeps its legacy power.
        $this->server(1, [1], 'b3-delta');
        $this->server(2, [1], 'b3-legacyadd');
        $user = $this->userModel(3, ['group_id' => 1, 'shard_id' => 1, 'shard_kind' => 1]);
        $foreignUser = $this->userModel(3, ['group_id' => 1, 'shard_id' => 2, 'shard_kind' => 1]);
        $foreignSet = ServerService::getAvailableServers($foreignUser);

        HookManager::registerFilter('client.subscribe.servers', function ($servers) use ($foreignSet) {
            return array_merge($servers, $foreignSet);
        });

        $out = $this->subscribe($user);
        $this->assertStringContainsString('b3-delta', $out);
        $this->assertStringContainsString('b3-legacyadd', $out, 'boundary off = legacy behaviour, guard must not engage');
    }

    // ---------------------------------------------------------------
    // C11: agent channel equivalence (plugin-node profile)
    // ---------------------------------------------------------------

    public function test_agent_channel_equivalence_for_plugin_nodes(): void
    {
        // Synthetic fixture ids only: production plugin-node row ids
        // are a deployment fingerprint and are not written into the
        // repo. The agent-channel behaviour under test is profile-based
        // (ServerService::isAgentDeliverable never consults row ids),
        // so synthetic ids exercise the same code path.
        $pluginIds = [9052, 9053, 9054, 9055];
        foreach ($pluginIds as $id) {
            DB::table('v2_server')->insert([
                'id' => $id, 'type' => 'http', 'name' => 'b3-plugin-' . $id,
                'host' => 'plugin' . $id . '.example.invalid', 'port' => '80', 'server_port' => 80,
                'group_ids' => json_encode(['2']), 'rate' => 1, 'show' => 0, 'enabled' => 1,
                'machine_id' => null, 'shard_id' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $vipId = $this->server(1, [2], 'b3-vip');
        $vipUser = $this->userModel(5, ['group_id' => 2, 'shard_id' => 1, 'shard_kind' => 1]);

        $snapshot = function () use ($vipUser, $pluginIds) {
            $node = Server::find($pluginIds[0]);
            return [
                'deliverable' => ServerService::isAgentDeliverable($node),
                'agent_users' => ServerService::getAvailableUsers($node)->pluck('id')->map(fn ($i) => (int) $i)->sort()->values()->all(),
                'subscription_ids' => array_map(fn ($s) => (int) $s['id'], ServerService::getAvailableServers($vipUser->fresh())),
            ];
        };

        $off = $snapshot();
        $this->boundaryOn();
        $on = $snapshot();

        $this->assertTrue($off['deliverable'], 'plugin profile stays agent-deliverable (legacy semantics)');
        $this->assertSame($off, $on, 'agent channel results must be identical with the boundary on and off (C11)');
        $this->assertNotContains($pluginIds[0], $on['subscription_ids'], 'show=0 plugin nodes never enter subscriptions');
        // Absolute expectations, not only on/off self-equivalence: the
        // agent channel serves exactly the group-2 user set present in
        // this fixture world, and the subscription set is exactly the
        // one authorised VIP node.
        $this->assertSame([$vipUser->id], $on['agent_users'],
            'absolute: agent_users is exactly the eligible group-2 user');
        $this->assertSame([$vipId], $on['subscription_ids'],
            'absolute: the subscription set is exactly the authorised VIP node');
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function subscribe(User $user, ?array $servers = null): string
    {
        if ($servers === null) {
            // DB-08: the plain path now goes through the real
            // subscription route + 'client' middleware, authenticated
            // by the user's subscription token (query 'token'), so the
            // token-auth chain itself is under test.
            $response = $this->call('GET', '/api/v1/client/subscribe', ['token' => $user->token], [], [], [
                'HTTP_USER_AGENT' => 'sing-box/1.12.0',
            ]);
            return (string) $response->getContent();
        }
        // The explicit-$servers variant is an injection seam for the
        // delivery-guard unit semantics (no HTTP equivalent exists);
        // it stays a direct doSubscribe() call by design.
        $request = Request::create('/api/v1/client/subscribe', 'GET');
        $request->headers->set('User-Agent', 'sing-box/1.12.0');
        $controller = app(ClientController::class);
        $response = $controller->doSubscribe($request, $user, $servers);
        return (string) $response->getContent();
    }

    public function test_subscribe_route_rejects_missing_and_invalid_tokens(): void
    {
        $this->call('GET', '/api/v1/client/subscribe', [], [], [], ['HTTP_USER_AGENT' => 'sing-box/1.12.0'])
            ->assertForbidden();
        $this->call('GET', '/api/v1/client/subscribe', ['token' => 'not-a-real-token'], [], [], ['HTTP_USER_AGENT' => 'sing-box/1.12.0'])
            ->assertForbidden();
    }

    private function boundaryOn(): void
    {
        DB::table('v2_settings')->where('name', 'shard_boundary_enabled')->update(['value' => '1']);
    }

    private function plan(int $id, int $groupId): void
    {
        \App\Models\Plan::forceCreate([
            'id' => $id, 'group_id' => $groupId, 'transfer_enable' => 200,
            'name' => 'b3-plan-' . $id, 'show' => 1, 'sort' => 0, 'renew' => 1, 'sell' => 1,
            'prices' => [\App\Models\Plan::PERIOD_MONTHLY => 29],
            'reset_traffic_method' => \App\Models\Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null,
        ]);
    }

    private function shardRow(int $id, int $status): void
    {
        DB::table('v2_server_shard')->insert([
            'id' => $id, 'name' => '组别 ' . $id, 'code' => 'g' . $id,
            'status' => $status, 'capacity' => 100, 'subscribe_hosts' => null,
            'remark' => 'b3 test', 'created_at' => time(), 'updated_at' => time(),
        ]);
    }

    private function server(?int $shardId, array $groups, string $name): int
    {
        static $seq = 3000;
        $seq++;
        DB::table('v2_server')->insert([
            'id' => $seq, 'type' => 'vless', 'name' => $name,
            'host' => 'h' . $seq . '.example.invalid', 'port' => '443', 'server_port' => 443,
            'group_ids' => json_encode(array_map('strval', $groups)),
            // SingBox renders vless only with a known network value.
            'protocol_settings' => json_encode(['network' => 'tcp', 'tls' => ['enabled' => true, 'server_name' => 'h' . $seq . '.example.invalid']]),
            'rate' => 1, 'show' => 1, 'enabled' => 1, 'machine_id' => null,
            'shard_id' => $shardId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        return $seq;
    }

    private function user(?int $plan, array $extra = []): int
    {
        static $n = 100;
        $n++;
        return (int) DB::table('v2_user')->insertGetId(array_merge([
            'email' => "b3g-{$n}@example.invalid",
            'password' => bcrypt('x'),
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'plan_id' => $plan, 'group_id' => 1,
            'transfer_enable' => 1099511627776,
            'expired_at' => time() + 86400, 'banned' => 0,
            'created_at' => time(), 'updated_at' => time(),
        ], $extra));
    }

    private function userModel(?int $plan, array $extra = []): User
    {
        return User::find($this->user($plan, $extra));
    }
}

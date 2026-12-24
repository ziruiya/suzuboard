<?php

namespace Tests\Feature\Audit;

use App\Exceptions\SuzuEndpointException;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\ServerShard;
use App\Models\Setting;
use App\Models\StatUser;
use App\Models\SuzuEndpointBinding;
use App\Models\SuzuEndpointContract;
use App\Models\TokenSecurityEvent;
use App\Models\User;
use App\Services\Shard\ShardEnterpriseGuard;
use App\Services\Shard\ShardException;
use App\Services\Shard\ShardLifecycleException;
use App\Services\Shard\ShardPhaseService;
use App\Services\StatisticalService;
use App\Services\SubscribeUpdateIntervalService;
use App\Services\SubscriptionTokenService;
use App\Services\SuzuDnsCutoverService;
use App\Services\SuzuEndpointContractService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * R2-P3-075 (P-31 singles): regression coverage for the 30 items
 * in this batch. Items whose判别 is structural (lock scope, doc
 * blocks, parameter removal) are covered by the paired full-suite
 * run and are noted as such in the build report.
 */
class R2P3075P31Test extends TestCase
{
    use RefreshDatabase;

    private function statServiceWithRedis(array $zrange): StatisticalService
    {
        $redis = \Mockery::mock();
        $redis->shouldReceive('zrange')->andReturn($zrange);
        $redis->shouldReceive('zincrby')->andReturn(1.0);
        $redis->shouldReceive('del')->andReturn(1);
        Redis::shouldReceive('connection')->andReturn($redis);
        return new StatisticalService();
    }

    public function test_f02_enterprise_plan_ids_single_constant(): void
    {
        $this->assertSame([6, 7], ShardEnterpriseGuard::ENTERPRISE_PLAN_IDS);
    }

    public function test_f04_unknown_operation_rejected(): void
    {
        $guard = new ShardEnterpriseGuard();
        $machine = new ServerMachine(['carries_enterprise' => 0]);
        $this->expectException(\InvalidArgumentException::class);
        $guard->assertMachineOperationAllowed($machine, 'disablee');
    }

    public function test_f04_known_operation_passes_on_clean_machine(): void
    {
        $guard = new ShardEnterpriseGuard();
        $machine = new ServerMachine(['carries_enterprise' => 0]);
        // machine with no servers and no purposes: DB queries run
        // against the empty test schema and find nothing.
        $guard->assertMachineOperationAllowed($machine, ShardEnterpriseGuard::OP_DISABLE);
        $this->assertTrue(true);
    }

    public function test_f05_shard_exception_reason_whitelist(): void
    {
        $e = new ShardException('move_disabled');
        $this->assertSame('move_disabled', $e->reason);
        $this->expectException(\InvalidArgumentException::class);
        new ShardException('move_disabeld');
    }

    public function test_f06_lifecycle_exception_requires_a_failure(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ShardLifecycleException([
            ['key' => 'a', 'label' => 'A', 'ok' => true, 'count' => 0, 'detail' => ''],
        ]);
    }

    public function test_f06_lifecycle_exception_rejects_missing_keys(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ShardLifecycleException([
            ['key' => 'a', 'ok' => false],
        ]);
    }

    public function test_f06_lifecycle_exception_message_lists_failures(): void
    {
        $e = new ShardLifecycleException([
            ['key' => 'active_users', 'label' => 'users', 'ok' => false, 'count' => 3, 'detail' => ''],
            ['key' => 'other', 'label' => 'other', 'ok' => true, 'count' => 0, 'detail' => ''],
        ]);
        $this->assertStringContainsString('active_users=3', $e->getMessage());
    }

    public function test_f21_malformed_user_members_are_skipped(): void
    {
        $svc = $this->statServiceWithRedis([
            '1.00_5_u' => 3.0,
            '1.00_5_d' => 2.0,
            '1.00_5_record_at' => 99.0,
            'garbage' => 7.0,
            '1.00_5_u_extra' => 5.0,
        ]);
        $svc->setStartAt(1000);
        $rows = $svc->getStatUserByUserID(5);
        $this->assertCount(1, $rows);
        $this->assertSame(1000, $rows[0]['record_at']);
        $this->assertEquals(3.0, $rows[0]['u']);
        $this->assertEquals(2.0, $rows[0]['d']);
        $all = $svc->getStatUser();
        $this->assertCount(1, $all);
    }

    public function test_f22_unknown_types_throw(): void
    {
        $svc = $this->statServiceWithRedis([]);
        try {
            $svc->getRanking('bogus_rank');
            $this->fail('getRanking should throw');
        } catch (\InvalidArgumentException) {
        }
        $this->expectException(\InvalidArgumentException::class);
        $svc->getStatRecord('bogus_type');
    }

    public function test_f23_server_rank_argument_validation(): void
    {
        foreach ([['tomorrow'], [200, 100], [1, 2, 3], ['x', 'y']] as $args) {
            try {
                StatisticalService::getServerRank(...$args);
                $this->fail('expected throw for ' . json_encode($args));
            } catch (\InvalidArgumentException) {
            }
        }
        $this->assertTrue(true);
    }

    public function test_f25_uninitialized_window_throws(): void
    {
        $svc = $this->statServiceWithRedis([]);
        $this->expectException(\LogicException::class);
        $svc->statUser('1.00', 5, 1, 1);
    }

    public function test_f24_rank_drops_deleted_user_rows(): void
    {
        $user = User::forceCreate([
            'email' => 'rank-alive@example.test', 'password' => 'x', 'token' => 'tok-alive',
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
        ]);
        $now = time();
        StatUser::forceCreate(['user_id' => $user->id, 'record_at' => $now, 'u' => 10, 'd' => 10, 'server_rate' => '1.00', 'record_type' => 'd']);
        StatUser::forceCreate(['user_id' => 999999, 'record_at' => $now, 'u' => 50, 'd' => 50, 'server_rate' => '1.00', 'record_type' => 'd']);
        $svc = $this->statServiceWithRedis([]);
        $svc->setStartAt($now - 10);
        $svc->setEndAt($now + 10);
        $rows = $svc->getRanking('user_consumption_rank');
        $this->assertCount(1, $rows);
        $this->assertSame('rank-alive@example.test', $rows[0]['email']);
    }

    public function test_f26_reset_last_valid_also_forgets_persisted_copy(): void
    {
        config()->set('subscribe_update_interval.cache_store', 'array');
        Cache::store('array')->forever('subscribe_update_interval:last_valid_hours', 9);
        SubscribeUpdateIntervalService::resetLastValid();
        $this->assertNull(Cache::store('array')->get('subscribe_update_interval:last_valid_hours'));
    }

    public function test_f27_last_valid_store_follows_config(): void
    {
        config()->set('subscribe_update_interval.cache_store', 'array');
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        Cache::store('array')->forever('subscribe_update_interval:last_valid_hours', 9);
        $svc = new SubscribeUpdateIntervalService();
        $this->assertSame(9, $svc->hours());
    }

    public function test_f30_prev_pull_anomaly_fires_once_at_threshold(): void
    {
        config()->set('cache.default', 'array');
        $svc = new SubscriptionTokenService();
        for ($i = 0; $i < SubscriptionTokenService::PREV_PULL_LIMIT_PER_MINUTE + 5; $i++) {
            $svc->observePrevPull(4242);
        }
        $this->assertSame(1, TokenSecurityEvent::where('user_id', 4242)
            ->where('event_type', 'prev_pull_anomaly')->count());
    }

    public function test_f31_admin_reset_notice_tracks_latest_reset_kind(): void
    {
        $user = User::forceCreate([
            'email' => 'notice@example.test', 'password' => 'x', 'token' => 'tok-notice',
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
        ]);
        $svc = new SubscriptionTokenService();
        $mk = function (string $type) use ($user) {
            TokenSecurityEvent::create([
                'user_id' => $user->id, 'event_type' => $type, 'actor_type' => 'system',
                'actor_id' => null, 'mode' => null, 'prev_expires_at' => null, 'reason' => null,
                'result' => 'success', 'request_id' => (string) \Illuminate\Support\Str::uuid(),
                'created_at' => time(),
            ]);
        };
        $mk('reset_bulk');
        $this->assertSame('bulk_reset', $svc->adminResetNotice($user)['type'] ?? null);
        $mk('reset_admin');
        $this->assertSame('admin_reset', $svc->adminResetNotice($user)['type'] ?? null);
        $mk('reset_bulk');
        $this->assertSame('bulk_reset', $svc->adminResetNotice($user)['type'] ?? null);
        $mk('reset_secure');
        $this->assertNull($svc->adminResetNotice($user));
    }

    public function test_f34_cutover_refuses_ip_into_cname_record(): void
    {
        config()->set('suzu_endpoint.cloudflare.api_token', 'test-token');
        config()->set('suzu_endpoint.cloudflare.base_url', 'https://api.cloudflare.com/client/v4');
        $contract = SuzuEndpointContract::create([
            'logical_node_id' => 998, 'version' => 1, 'legacy_hostname' => 'n.example.test',
            'client_port' => 8443, 'server_port' => 8443, 'protocol' => 'vless', 'transport' => 'tcp',
            'auth_namespace' => 'user-uuid', 'contract_hash' => hash('sha256', 'fx'), 'status' => 'active',
        ]);
        $binding = SuzuEndpointBinding::create([
            'contract_id' => $contract->id, 'entry_mode' => 'dns', 'dns_zone_id' => 'zone-1',
            'dns_record_id' => 'rec-1', 'current_entry_ip' => '192.0.2.10',
            'health_status' => 'passed', 'revision' => 3,
        ]);
        Http::fake([
            'https://api.cloudflare.com/client/v4/zones/zone-1/dns_records/rec-1' =>
                Http::response(['success' => true, 'result' => ['id' => 'rec-1', 'type' => 'CNAME', 'content' => 'target.example.test']], 200),
        ]);
        try {
            app(SuzuDnsCutoverService::class)->cutover($binding, '198.51.100.20', 3, 1);
            $this->fail('cutover into a CNAME record must be refused');
        } catch (SuzuEndpointException $e) {
            $this->assertStringContainsString('CNAME', $e->getMessage());
        }
    }

    public function test_f34_cutover_refuses_ipv6_into_a_record(): void
    {
        config()->set('suzu_endpoint.cloudflare.api_token', 'test-token');
        config()->set('suzu_endpoint.cloudflare.base_url', 'https://api.cloudflare.com/client/v4');
        $contract = SuzuEndpointContract::create([
            'logical_node_id' => 997, 'version' => 1, 'legacy_hostname' => 'n.example.test',
            'client_port' => 8443, 'server_port' => 8443, 'protocol' => 'vless', 'transport' => 'tcp',
            'auth_namespace' => 'user-uuid', 'contract_hash' => hash('sha256', 'fy'), 'status' => 'active',
        ]);
        $binding = SuzuEndpointBinding::create([
            'contract_id' => $contract->id, 'entry_mode' => 'dns', 'dns_zone_id' => 'zone-1',
            'dns_record_id' => 'rec-1', 'current_entry_ip' => '192.0.2.10',
            'health_status' => 'passed', 'revision' => 3,
        ]);
        Http::fake([
            'https://api.cloudflare.com/client/v4/zones/zone-1/dns_records/rec-1' =>
                Http::response(['success' => true, 'result' => ['id' => 'rec-1', 'type' => 'A', 'content' => '192.0.2.10']], 200),
        ]);
        try {
            app(SuzuDnsCutoverService::class)->cutover($binding, '2001:db8::1', 3, 1);
            $this->fail('IPv6 into an A record must be refused');
        } catch (SuzuEndpointException $e) {
            $this->assertStringContainsString('family does not match', $e->getMessage());
        }
    }

    private function makeNode(array $overrides = []): Server
    {
        return Server::create(array_merge([
            'name' => 'p31-node', 'type' => Server::TYPE_VLESS, 'host' => 'a1.example.test',
            'port' => 8443, 'server_port' => 8443, 'rate' => '1', 'enabled' => true,
            'protocol_settings' => ['network' => 'tcp'],
        ], $overrides));
    }

    public function test_f37_port_mismatch_without_relay_is_dns_not_vx(): void
    {
        $server = $this->makeNode(['port' => 2854, 'server_port' => 8443]);
        $result = app(SuzuEndpointContractService::class)->snapshotFromServer($server);
        $binding = SuzuEndpointBinding::where('contract_id', $result['contract']->id)->first();
        $this->assertSame('dns', $binding->entry_mode);
    }

    public function test_f38_unknown_server_type_refuses_snapshot(): void
    {
        $server = $this->makeNode(['type' => 'wireguard-x']);
        $this->expectException(\InvalidArgumentException::class);
        app(SuzuEndpointContractService::class)->extractFrozenFields($server);
    }

    public function test_f39_contract_hash_rejects_invalid_utf8(): void
    {
        $svc = app(SuzuEndpointContractService::class);
        $fields = [];
        foreach (SuzuEndpointContract::FROZEN_FIELDS as $f) {
            $fields[$f] = null;
        }
        $fields['sni'] = "\xB1\x31invalid";
        $this->expectException(\InvalidArgumentException::class);
        $svc->contractHash($fields);
    }

    public function test_f18_home_shard_is_lowest_id_not_hardcoded_1(): void
    {
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
        \Illuminate\Support\Facades\DB::table('v2_server_shard')->delete();
        \Illuminate\Support\Facades\DB::table('v2_server_shard')->insert(['id' => 5, 'name' => 'home5', 'code' => 'g5', 'status' => ServerShard::STATUS_SERVING, 'created_at' => time(), 'updated_at' => time()]);
        Setting::query()->updateOrCreate(['name' => ShardPhaseService::BOUNDARY_KEY], ['value' => '1']);
        $phase = app(ShardPhaseService::class);
        $this->assertTrue($phase->boundaryEnabled());
        // Only the home shard (id 5) is serving; disabling must be
        // allowed. The old id!=1 logic counted shard 5 as "other".
        $phase->setBoundaryEnabled(false, 'tester');
        $this->assertFalse($phase->boundaryEnabled());
    }

    public function test_f18_other_serving_shard_still_bars_disable(): void
    {
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
        \Illuminate\Support\Facades\DB::table('v2_server_shard')->delete();
        \Illuminate\Support\Facades\DB::table('v2_server_shard')->insert([
            ['id' => 5, 'name' => 'home5', 'code' => 'g5', 'status' => ServerShard::STATUS_DISABLED, 'created_at' => time(), 'updated_at' => time()],
            ['id' => 6, 'name' => 'other6', 'code' => 'g6', 'status' => ServerShard::STATUS_SERVING, 'created_at' => time(), 'updated_at' => time()],
        ]);
        Setting::query()->updateOrCreate(['name' => ShardPhaseService::BOUNDARY_KEY], ['value' => '1']);
        $phase = app(ShardPhaseService::class);
        $this->expectException(ShardException::class);
        $phase->setBoundaryEnabled(false, 'tester');
    }
}

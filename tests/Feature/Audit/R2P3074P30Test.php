<?php

namespace Tests\Feature\Audit;

use App\Models\Order;
use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\ServerService;
use App\Services\SettingService;
use App\Services\Shard\EnterpriseDependencyException;
use App\Services\Shard\ShardActivationService;
use App\Services\Shard\ShardAdminService;
use App\Services\Shard\ShardAttributionService;
use App\Services\Shard\ShardCapacityCalibrator;
use App\Services\Shard\ShardCompareExpectation;
use App\Services\Shard\ShardDeliveryGuard;
use App\Services\Shard\ShardException;
use App\Utils\CacheKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * R2-P3-074 (P-30 singles): targeted regression tests for the
 * 28 findings F-P-30-02..33 (see the batch build record for the
 * per-finding disposition table).
 */
class R2P3074P30Test extends TestCase
{
    use RefreshDatabase;

    private int $now;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
        $this->now = time();

        Plan::forceCreate([
            'id' => 3, 'group_id' => 1, 'name' => 'p30-personal',
            'prices' => [Plan::PERIOD_MONTHLY => 29],
            'transfer_enable' => 200, 'show' => 1, 'sort' => 0, 'renew' => 1, 'sell' => 1,
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY, 'capacity_limit' => null,
        ]);
        DB::table('v2_server_group')->insert([
            ['id' => 1, 'name' => 'g1', 'created_at' => $this->now, 'updated_at' => $this->now],
        ]);
    }

    private function shardRow(int $id, int $status = 1, ?int $capacity = null, ?string $code = null): void
    {
        DB::table('v2_server_shard')->where('id', $id)->delete();
        DB::table('v2_server_shard')->insert([
            'id' => $id, 'name' => 'shard ' . $id, 'code' => $code ?? 'g' . $id,
            'status' => $status, 'capacity' => $capacity,
            'subscribe_hosts' => null, 'remark' => 'p30 test',
            'created_at' => $this->now, 'updated_at' => $this->now,
        ]);
    }

    private function serverRow(int $id, array $attrs = []): void
    {
        DB::table('v2_server')->insert($attrs + [
            'id' => $id, 'type' => 'vless', 'name' => 'p30-s-' . $id,
            'host' => 'example.invalid', 'port' => '443', 'server_port' => 443,
            'group_ids' => json_encode(['1']),
            'rate' => 1, 'show' => 1, 'enabled' => 1, 'machine_id' => null,
            'shard_id' => null, 'code' => null, 'sort' => $id,
            'created_at' => $this->now, 'updated_at' => $this->now,
        ]);
    }

    private function userRow(array $attrs = []): User
    {
        return User::forceCreate($attrs + [
            'email' => 'p30-' . Str::uuid() . '@example.invalid',
            'password' => 'password',
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0, 'transfer_enable' => 1000, 'banned' => 0,
            'plan_id' => null, 'group_id' => 1, 'expired_at' => $this->now + 86400,
            'shard_id' => null, 'shard_kind' => 0,
        ]);
    }

    // F-P-30-02 (conflict-adjusted): code-first precedence is the
    // pinned Batch5 collision contract and is preserved; distinct
    // id and code lookups both resolve, and the colliding lookup
    // follows the Batch5 contract (code owner). See build record §3.
    public function test_get_server_keeps_batch5_code_first_contract(): void
    {
        $this->serverRow(9101, ['code' => '9202']);
        $this->serverRow(9202, ['code' => 'node-b']);

        $this->assertSame(9101, (int) ServerService::getServer(9202)->id,
            'Batch5 pinned contract: a colliding identifier resolves to the code owner');
        $this->assertSame(9101, (int) ServerService::getServer(9101)->id);
        $this->assertSame(9202, (int) ServerService::getServer('node-b')->id,
            'pure code lookup still resolves by code');
    }

    // F-P-30-03: chunked getAllServers returns the full ordered set.
    public function test_get_all_servers_returns_every_server_in_sort_order(): void
    {
        $this->serverRow(9303, ['sort' => 3]);
        $this->serverRow(9301, ['sort' => 1]);
        $this->serverRow(9302, ['sort' => 2]);

        $all = ServerService::getAllServers();
        $this->assertSame([9301, 9302, 9303], $all->pluck('id')->map(fn ($v) => (int) $v)->all());
        $this->assertArrayHasKey('online', $all->first()->toArray());
    }

    // F-P-30-04: non-numeric / non-positive uid keys are dropped.
    public function test_process_online_drops_untrusted_uid_keys(): void
    {
        $this->serverRow(9401);
        $node = Server::findOrFail(9401);

        ServerService::processOnline($node, ['evil-key' => 5, '123' => 7, '-4' => 9, '0' => 1]);

        $good = CacheKey::get('USER_ONLINE_CONN_vless_9401', 123);
        $this->assertSame(7, (int) Cache::get($good));
        $evil = CacheKey::get('USER_ONLINE_CONN_vless_9401', 'evil-key');
        $this->assertNull(Cache::get($evil), 'arbitrary string uid must not reach the cache key space');
    }

    // F-P-30-05: subscription-facing set must not carry the
    // server_key secret; cache_key is a non-secret ETag digest the
    // user server-list endpoint consumes and must stay.
    public function test_available_servers_omit_server_key_only(): void
    {
        $this->serverRow(9501);
        $user = $this->userRow();

        $servers = ServerService::getAvailableServers($user);
        $this->assertCount(1, $servers);
        $this->assertArrayNotHasKey('server_key', $servers[0]);
        $this->assertArrayHasKey('cache_key', $servers[0]);
        $this->assertArrayHasKey('password', $servers[0]);
    }

    // F-P-30-07 / F-P-30-08: getAll redacts credential-shaped keys;
    // get() is deterministic (newest row) and unchanged for secrets.
    public function test_setting_service_redaction_and_deterministic_get(): void
    {
        DB::table('v2_settings')->insert([
            ['name' => 'app_name', 'value' => 'Suzu', 'created_at' => $this->now, 'updated_at' => $this->now],
            ['name' => 'smtp_password', 'value' => 'hunter2', 'created_at' => $this->now, 'updated_at' => $this->now],
            ['name' => 'telegram_bot_token', 'value' => 'tok123', 'created_at' => $this->now, 'updated_at' => $this->now],
        ]);
        $svc = new SettingService();

        $all = $svc->getAll();
        $this->assertSame('Suzu', $all['app_name']);
        $this->assertSame(SettingService::REDACTED, $all['smtp_password']);
        $this->assertSame(SettingService::REDACTED, $all['telegram_bot_token']);

        // Note: the current schema declares v2_settings.name UNIQUE,
        // so the F-P-30-08 duplicate-name case cannot be reproduced
        // in this test DB; the orderByDesc('id') in get() is the
        // deterministic guard for legacy tables without the
        // constraint. Behaviour pinned here: value + default.
        $this->assertSame('Suzu', $svc->get('app_name'));
        $this->assertSame('fallback', $svc->get('no_such_key', 'fallback'));
        $this->assertSame('hunter2', $svc->get('smtp_password'), 'single-key get is the intended consumer path and stays intact');
    }

    // F-P-30-09: partial dependency rows render placeholders, not warnings.
    public function test_enterprise_dependency_exception_tolerates_missing_keys(): void
    {
        $e = new EnterpriseDependencyException([
            ['type' => 'server'],
            ['type' => 'machine', 'id' => 7, 'label' => 'm7', 'detail' => 'hosts enterprise nodes'],
        ], 'reassign');
        $this->assertStringContainsString('server#?', $e->getMessage());
        $this->assertStringContainsString('(unnamed)', $e->getMessage());
        $this->assertStringContainsString('machine#7 m7 (hosts enterprise nodes)', $e->getMessage());
    }

    // F-P-30-10 / F-P-30-11: activation refuses an empty actor and a
    // second write.
    public function test_mark_activated_actor_and_single_write(): void
    {
        $svc = app(ShardActivationService::class);

        try {
            $svc->markActivated('   ');
            $this->fail('empty actor must be refused');
        } catch (ShardException $e) {
            $this->assertSame('actor_required', $e->reason);
        }

        $svc->markActivated('admin:1');
        $this->assertTrue($svc->isActivated());

        $this->expectException(ShardException::class);
        $svc->markActivated('admin:1');
    }

    // F-P-30-14: subscribe_hosts accepts only plain hostnames.
    public function test_update_shard_fields_validates_subscribe_hosts(): void
    {
        $this->shardRow(1, 1);
        $admin = app(ShardAdminService::class);

        foreach (['https://evil.example.com', '*.example.com', '1.2.3.4', 'bad_host.example.com', '-bad.example.com', 'nodot'] as $bad) {
            try {
                $admin->updateShardFields(1, ['subscribe_hosts' => [$bad]]);
                $this->fail("host {$bad} must be rejected");
            } catch (\DomainException) {
            }
        }

        $shard = $admin->updateShardFields(1, ['subscribe_hosts' => ['OK.Example.com', 'ok.example.com', 'a.b-c.example.org']]);
        $this->assertSame(['ok.example.com', 'a.b-c.example.org'], $shard->subscribe_hosts);
    }

    // F-P-30-15: createShard yields a well-formed unique code.
    public function test_create_shard_generates_unique_code(): void
    {
        $admin = app(ShardAdminService::class);
        $a = $admin->createShard('alpha');
        $b = $admin->createShard('beta');
        $this->assertMatchesRegularExpression('/^shard-[a-z0-9]{10}$/', $a->code);
        $this->assertNotSame($a->code, $b->code);
    }

    // F-P-30-16: a machine move that contradicts hosted servers is refused.
    public function test_assign_machine_shard_refuses_conflicting_hosted_servers(): void
    {
        $this->shardRow(2, 1);
        $this->shardRow(3, 1);
        ServerMachine::forceCreate([
            'id' => 501, 'name' => 'p30-m-501', 'role' => 'landing',
            'is_active' => 1, 'shard_id' => null, 'carries_enterprise' => 0,
            'token' => Str::random(32),
        ]);
        $this->serverRow(9601, ['machine_id' => 501, 'shard_id' => 2]);

        $admin = app(ShardAdminService::class);
        try {
            $admin->assignMachineShard(501, 3);
            $this->fail('conflicting hosted server shard must block the machine move');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('9601', $e->getMessage());
        }

        $machine = $admin->assignMachineShard(501, 2);
        $this->assertSame(2, (int) $machine->shard_id);
    }

    // F-P-30-18: negative capacity refused at the coordination entry.
    public function test_set_shard_capacity_rejects_negative(): void
    {
        $this->shardRow(1, 1, 10);
        $svc = app(ShardAttributionService::class);
        $this->expectException(\DomainException::class);
        $svc->setShardCapacity(1, -5, 'admin:1');
    }

    // F-P-30-19: exception rows require an existing order.
    public function test_record_exception_requires_existing_order(): void
    {
        $user = $this->userRow();
        $svc = app(ShardAttributionService::class);

        try {
            $svc->recordException(999999, (int) $user->id, 'no_candidate');
            $this->fail('non-existent order must be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('does not exist', $e->getMessage());
        }

        $orderId = DB::table('v2_order')->insertGetId([
            'user_id' => $user->id, 'plan_id' => 3, 'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'p30' . Str::random(16), 'total_amount' => 2900,
            'status' => Order::STATUS_PENDING, 'type' => Order::TYPE_NEW_PURCHASE,
            'created_at' => $this->now, 'updated_at' => $this->now,
        ]);
        $row = $svc->recordException($orderId, (int) $user->id, 'no_candidate');
        $this->assertSame($orderId, (int) $row->order_id);
    }

    // F-P-30-20: trial grant requires shard 1 to be serving.
    public function test_grant_trial_requires_serving_shard_one(): void
    {
        $svc = app(ShardAttributionService::class);
        $user = $this->userRow(['plan_id' => 4]);

        $this->shardRow(1, 0); // preparing
        $this->assertFalse($svc->grantTrial($user->fresh()));

        $this->shardRow(1, 3); // disabled
        $this->assertFalse($svc->grantTrial($user->fresh()));

        $this->shardRow(1, 1); // serving
        $this->assertTrue($svc->grantTrial($user->fresh()));
    }

    // F-P-30-27: baseline accessors default to the measured constants.
    public function test_calibrator_baseline_defaults(): void
    {
        $this->assertSame(ShardCapacityCalibrator::BASELINE_MACHINES, ShardCapacityCalibrator::baselineMachines());
        $this->assertSame(ShardCapacityCalibrator::BASELINE_SATURATED_EFFECTIVE_PAID, ShardCapacityCalibrator::baselineSaturatedPaid());
    }

    // F-P-30-28: a defaulted capacity for a machine-less shard needs force.
    public function test_calibrator_apply_defaulted_zero_requires_force(): void
    {
        $this->shardRow(7, 0, null);
        $cal = app(ShardCapacityCalibrator::class);

        try {
            $cal->apply(7, null, 'admin:1');
            $this->fail('defaulted degenerate 0 must require the explicit force flag');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('defaulted capacity of 0', $e->getMessage());
        }

        $basis = $cal->apply(7, null, 'admin:1', true);
        $this->assertSame(0, $basis['applied_capacity']);
    }

    // F-P-30-29: traffic basis aggregates via SQL join (same numbers,
    // no in-memory id list).
    public function test_calibrator_traffic_basis_matches_stat_rows(): void
    {
        $this->shardRow(8, 1, null);
        $u1 = $this->userRow(['shard_id' => 8, 'shard_kind' => 1]);
        $u2 = $this->userRow(['shard_id' => 8, 'shard_kind' => 1]);
        $this->userRow(['shard_id' => 9, 'shard_kind' => 1]); // other shard, no stats

        foreach ([[$u1->id, 100, 50], [$u2->id, 200, 70]] as [$uid, $up, $down]) {
            DB::table('v2_stat_user')->insert([
                'user_id' => $uid, 'record_at' => $this->now - 3600,
                'u' => $up, 'd' => $down, 'record_type' => 'd', 'server_rate' => 1,
                'created_at' => $this->now, 'updated_at' => $this->now,
            ]);
        }

        $basis = app(ShardCapacityCalibrator::class)->recommend(8, $this->now);
        $this->assertSame(420, $basis['traffic_7d']['bytes']);
        $this->assertSame(2, $basis['traffic_7d']['active_users']);
    }

    // F-P-30-30: form 1 follows the enterprise group set, not the id range.
    public function test_compare_expectation_form1_uses_enterprise_group_set(): void
    {
        $withSet = ShardCompareExpectation::classify(null, 8, null, 0, [], [8]);
        $this->assertSame(ShardCompareExpectation::SERVE_BASELINE, $withSet['disposition']);
        $this->assertStringContainsString('form 1', $withSet['basis']);

        $noSet = ShardCompareExpectation::classify(null, 8, null, 0, [], []);
        $this->assertSame(ShardCompareExpectation::SERVE_BASELINE, $noSet['disposition']);
        $this->assertStringNotContainsString('form 1', $noSet['basis'],
            'an ordinary group id >= 3 must not be inferred to be an enterprise stock group');
    }

    // F-P-30-33: array users still work through the guard (legacy
    // caller shape preserved); a non-string candidate name cannot
    // override the authorised name.
    public function test_delivery_guard_array_user_and_name_type(): void
    {
        DB::table('v2_settings')->where('name', 'shard_boundary_enabled')->update(['value' => '1']);
        $this->shardRow(1, 1);
        $this->serverRow(9701, ['shard_id' => 1]);
        $user = $this->userRow(['plan_id' => 3, 'shard_id' => 1, 'shard_kind' => 1]);

        $authorised = ServerService::getAvailableServers($user);
        $this->assertNotEmpty($authorised);

        $candidate = $authorised;
        $candidate[0]['name'] = ['not-a-string'];
        $out = ShardDeliveryGuard::constrain($user->toArray(), $candidate, $authorised);
        $this->assertCount(1, $out);
        $this->assertIsString($out[0]['name']);
        $this->assertSame($authorised[0]['name'], $out[0]['name']);

        $candidate[0]['name'] = 'renamed-node';
        $out = ShardDeliveryGuard::constrain($user, $candidate, $authorised);
        $this->assertSame('renamed-node', $out[0]['name'], 'string name override (presentation) still passes');
    }
}

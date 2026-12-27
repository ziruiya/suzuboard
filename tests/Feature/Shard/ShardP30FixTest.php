<?php

namespace Tests\Feature\Shard;

use App\Models\AdminAuditLog;
use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\ServerShard;
use App\Models\ShardMove;
use App\Models\User;
use App\Services\ServerService;
use App\Services\Shard\ShardAdminService;
use App\Services\Shard\ShardAttributionService;
use App\Http\Controllers\V2\Admin\ShardController;
use App\Services\Shard\ShardDeliveryGuard;
use App\Services\Shard\ShardException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * R2-P2-068 (audit P-30, P2 findings) regression tests:
 *  - F-P-30-01 getAvailableUsers traffic predicate alignment
 *  - F-P-30-13 ShardAdminService actor + audit rows
 *  - F-P-30-17 switchFormalAttribution capacity gate state-order
 *  - F-P-30-32 ShardDeliveryGuard array-user attribution forgery
 */
class ShardP30FixTest extends TestCase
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

        foreach ([3, 8] as $id) {
            Plan::forceCreate([
                'id' => $id, 'group_id' => 1, 'name' => 'p30-plan-' . $id,
                'transfer_enable' => 200, 'show' => 1, 'sort' => 0, 'renew' => 1, 'sell' => 1,
                'prices' => [Plan::PERIOD_MONTHLY => 29],
                'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
                'capacity_limit' => null,
                'machine_region_required' => $id === 8 ? 1 : 0,
            ]);
        }
        DB::table('v2_server_group')->insert([
            ['id' => 1, 'name' => '基础', 'created_at' => $this->now, 'updated_at' => $this->now],
        ]);
    }

    // ---------------------------------------------------------------
    // Fixtures
    // ---------------------------------------------------------------

    private function shardRow(int $id, int $status = 1, ?int $capacity = 10): void
    {
        DB::table('v2_server_shard')->where('id', $id)->delete();
        DB::table('v2_server_shard')->insert([
            'id' => $id, 'name' => '组别 ' . $id, 'code' => 'g' . $id,
            'status' => $status, 'capacity' => $capacity,
            'subscribe_hosts' => null, 'remark' => 'p30 test',
            'created_at' => $this->now, 'updated_at' => $this->now,
        ]);
    }

    private function serverRow(int $id, ?int $shardId, array $groups): Server
    {
        DB::table('v2_server')->insert([
            'id' => $id, 'type' => 'vless', 'name' => 'p30-s-' . $id,
            'host' => 'h' . $id . '.example.invalid', 'port' => '443', 'server_port' => 443,
            'group_ids' => json_encode(array_map('strval', $groups)),
            'rate' => 1, 'show' => 1, 'enabled' => 1, 'machine_id' => null,
            'shard_id' => $shardId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        return Server::findOrFail($id);
    }

    private function userRow(array $attrs = []): User
    {
        return User::forceCreate($attrs + [
            'email' => 'p30-' . Str::uuid() . '@example.invalid',
            'password' => 'password',
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0, 'transfer_enable' => 0, 'banned' => 0,
            'plan_id' => null, 'group_id' => 1, 'expired_at' => 0,
            'shard_id' => null, 'shard_kind' => 0, 'u' => 0, 'd' => 0,
        ]);
    }

    // ---------------------------------------------------------------
    // F-P-30-01: NULL / 0 transfer_enable = unlimited in the agent
    // user list too, exactly like the subscription predicate.
    // ---------------------------------------------------------------

    public function test_available_users_includes_unlimited_transfer_users(): void
    {
        $node = $this->serverRow(7101, null, [1]);

        // NOTE: v2_user.transfer_enable is NOT NULL in the current
        // schema, so the NULL branch of the fix cannot be built as a
        // fixture here; 0 is the schema-representable unlimited
        // sentinel and is the discriminating case. The NULL branch
        // stays as legacy-data defence (see build notes).
        $zeroCap = $this->userRow(['plan_id' => 3, 'transfer_enable' => 0, 'u' => 500, 'd' => 500,
            'expired_at' => $this->now + 86400]);
        $underCap = $this->userRow(['plan_id' => 3, 'transfer_enable' => 1000, 'u' => 10, 'd' => 10,
            'expired_at' => $this->now + 86400]);
        $overCap = $this->userRow(['plan_id' => 3, 'transfer_enable' => 100, 'u' => 60, 'd' => 60,
            'expired_at' => $this->now + 86400]);
        $machineRegion = $this->userRow(['plan_id' => 8, 'transfer_enable' => 100, 'u' => 9999, 'd' => 9999,
            'expired_at' => $this->now + 86400]);

        $ids = ServerService::getAvailableUsers($node)->pluck('id')->map(fn ($i) => (int) $i)->all();

        $this->assertContains($zeroCap->id, $ids, 'transfer_enable 0 (unlimited) user must reach the agent');
        $this->assertContains($underCap->id, $ids);
        $this->assertNotContains($overCap->id, $ids, 'over-cap user stays excluded');
        $this->assertContains($machineRegion->id, $ids, 'machine-region plan bypass stays as before');
    }

    // ---------------------------------------------------------------
    // F-P-30-13: every ShardAdminService write carries an actor and
    // lands an AdminAuditLog row with old -> new values.
    // ---------------------------------------------------------------

    public function test_admin_writes_record_actor_audit_rows(): void
    {
        $this->shardRow(1, ServerShard::STATUS_SERVING, 10);
        $this->serverRow(7601, null, [1]);
        ServerMachine::forceCreate([
            'id' => 7501, 'name' => 'p30-m-7501', 'role' => 'landing',
            'is_active' => 1, 'shard_id' => null, 'carries_enterprise' => 0,
            'token' => Str::random(32),
        ]);
        $admin = app(ShardAdminService::class);

        $admin->assignServerShard(7601, 1, '42');
        $admin->assignMachineShard(7501, 1, 'ops-lead');
        $admin->setMachineCarriesEnterprise(7501, true, '42');
        $admin->updateShardFields(1, ['name' => '改名分片'], '42');
        $created = $admin->createShard('审计分片', '42');

        $rows = AdminAuditLog::query()->orderBy('id')->get();
        $this->assertCount(5, $rows, 'one audit row per admin write');

        $byAction = $rows->keyBy('action');
        $this->assertSame(42, (int) $byAction['shard.assign_server_shard']->admin_id);
        $data = json_decode((string) $byAction['shard.assign_server_shard']->request_data, true);
        $this->assertSame('42', $data['actor']);
        $this->assertSame(7601, $data['server_id']);
        $this->assertNull($data['old_shard_id']);
        $this->assertSame(1, $data['new_shard_id']);

        $data = json_decode((string) $byAction['shard.assign_machine_shard']->request_data, true);
        $this->assertSame('ops-lead', $data['actor'], 'non-numeric actor label is preserved verbatim');
        $this->assertSame(0, (int) $byAction['shard.assign_machine_shard']->admin_id);

        $data = json_decode((string) $byAction['shard.set_machine_carries_enterprise']->request_data, true);
        $this->assertFalse($data['old_value']);
        $this->assertTrue($data['new_value']);

        $data = json_decode((string) $byAction['shard.update_shard_fields']->request_data, true);
        $this->assertSame('改名分片', $data['new_name']);

        $data = json_decode((string) $byAction['shard.create_shard']->request_data, true);
        $this->assertSame((int) $created->id, $data['target_shard_id']);
    }

    // ---------------------------------------------------------------
    // F-P-30-17: the capacity gate must hold even when the move row
    // is no longer PREPARED at switch time (pre-occupation not in
    // the occupancy count), and must still let a prepared move at
    // exactly capacity convert.
    // ---------------------------------------------------------------

    public function test_switch_formal_capacity_gate_holds_when_move_not_prepared(): void
    {
        $this->shardRow(1, ServerShard::STATUS_SERVING, 10);
        $this->shardRow(2, ServerShard::STATUS_SERVING, 1);
        // One effective paid occupant already fills shard 2 (cap 1).
        $this->userRow(['plan_id' => 3, 'expired_at' => $this->now + 86400,
            'shard_id' => 2, 'shard_kind' => ShardAttributionService::KIND_FORMAL]);
        $mover = $this->userRow(['plan_id' => 3, 'expired_at' => $this->now + 86400,
            'shard_id' => 1, 'shard_kind' => ShardAttributionService::KIND_FORMAL]);
        // The executor has already advanced this move past PREPARED,
        // so occupancyCount does NOT include its pre-occupation.
        ShardMove::forceCreate([
            'user_id' => $mover->id, 'from_shard_id' => 1, 'to_shard_id' => 2,
            'state' => ShardMove::STATE_COMMITTED, 'prepared_at' => $this->now,
            'actor' => 'admin:1',
        ]);

        try {
            app(ShardAttributionService::class)->switchFormalAttribution(
                $mover, 2, 'admin:1', [ServerShard::STATUS_SERVING], true);
            $this->fail('switch into a full shard must be refused when the move is not PREPARED-counted');
        } catch (ShardException $e) {
            $this->assertSame(ShardAttributionService::EXC_NO_CANDIDATE, $e->reason);
        }
        $this->assertSame(1, (int) User::find($mover->id)->shard_id, 'attribution must stay on the origin shard');
    }

    public function test_switch_formal_prepared_move_at_exact_capacity_still_converts(): void
    {
        $this->shardRow(1, ServerShard::STATUS_SERVING, 10);
        $this->shardRow(2, ServerShard::STATUS_SERVING, 1);
        $mover = $this->userRow(['plan_id' => 3, 'expired_at' => $this->now + 86400,
            'shard_id' => 1, 'shard_kind' => ShardAttributionService::KIND_FORMAL]);
        ShardMove::forceCreate([
            'user_id' => $mover->id, 'from_shard_id' => 1, 'to_shard_id' => 2,
            'state' => ShardMove::STATE_PREPARED, 'prepared_at' => $this->now,
            'actor' => 'admin:1',
        ]);

        app(ShardAttributionService::class)->switchFormalAttribution(
            $mover, 2, 'admin:1', [ServerShard::STATUS_SERVING], true);

        $this->assertSame(2, (int) User::find($mover->id)->shard_id,
            'the prepared pre-occupation converts into the attribution; it is not double-counted');
    }

    // ---------------------------------------------------------------
    // F-P-30-32: an array-form user cannot forge attribution fields;
    // the guard resolves attribution from the stored user row.
    // ---------------------------------------------------------------

    public function test_delivery_guard_array_user_cannot_forge_attribution(): void
    {
        DB::table('v2_settings')->where('name', 'shard_boundary_enabled')->update(['value' => '1']);
        $this->shardRow(1, ServerShard::STATUS_SERVING, 100);
        $this->shardRow(2, ServerShard::STATUS_SERVING, 100);
        $mine = $this->serverRow(7201, 1, [1]);
        $foreign = $this->serverRow(7202, 2, [1]);

        $real = $this->userRow(['plan_id' => 3, 'group_id' => 1, 'transfer_enable' => 1099511627776,
            'expired_at' => $this->now + 86400,
            'shard_id' => 1, 'shard_kind' => ShardAttributionService::KIND_FORMAL]);
        $other = $this->userRow(['plan_id' => 3, 'group_id' => 1, 'transfer_enable' => 1099511627776,
            'expired_at' => $this->now + 86400,
            'shard_id' => 2, 'shard_kind' => ShardAttributionService::KIND_FORMAL]);

        $foreignSet = ServerService::getAvailableServers($other);
        $this->assertNotEmpty($foreignSet);

        // Forged array: claims the OTHER user's shard attribution.
        $forged = [
            'id' => $real->id, 'plan_id' => 3, 'group_id' => 1,
            'shard_id' => 2, 'shard_kind' => ShardAttributionService::KIND_FORMAL,
            'transfer_enable' => 1099511627776, 'expired_at' => $this->now + 86400,
            'banned' => 0, 'uuid' => (string) $real->uuid,
        ];
        $out = ShardDeliveryGuard::constrain($forged, $foreignSet);
        $this->assertSame([], $out,
            'array-forged attribution must not widen the authorised set to shard 2');

        // The same stored user, honestly identified, keeps its own set.
        $ownSet = ServerService::getAvailableServers($real);
        $out = ShardDeliveryGuard::constrain(['id' => $real->id], $ownSet);
        $this->assertSame([$mine->id], array_map(fn ($e) => (int) $e['id'], $out));

        // An array that resolves to no stored user fails closed.
        $out = ShardDeliveryGuard::constrain(['id' => 999999, 'shard_id' => 2], $foreignSet);
        $this->assertSame([], $out);
        unset($foreign);
    }

    // ---------------------------------------------------------------
    // F-P-30-13 R-1: the production entry point (ShardController)
    // must forward the acting admin into every ShardAdminService
    // write, so the audit row carries 'admin:{id}' — not 'unknown'.
    // Exercises all six controller call sites, incl. createServer's
    // closure-captured assign.
    // ---------------------------------------------------------------

    private function adminRequest(array $params, User $admin): Request
    {
        $request = Request::create('/', 'POST', $params);
        $request->setUserResolver(fn () => $admin);
        return $request;
    }

    // R4 (adbf234 disposition): the fail-closed counterpart — a
    // controller write whose request carries NO user must be refused
    // with ShardException actor_required, never silently signed
    // 'admin:0' as the merge-train fixup allowed.
    public function test_controller_write_without_actor_is_refused(): void
    {
        $this->shardRow(1, ServerShard::STATUS_SERVING, 10);
        $ctl = app(ShardController::class);
        try {
            $ctl->update(Request::create('/', 'POST', ['name' => '无主改名']), 1);
            $this->fail('a user-less shard write must be refused, not signed admin:0');
        } catch (\App\Services\Shard\ShardException $e) {
            $this->assertSame('actor_required', $e->reason);
        }
        $this->assertSame(0, \App\Models\AdminAuditLog::count(), 'a refused write leaves no audit row');
    }

    public function test_controller_writes_record_real_admin_actor_in_audit_log(): void
    {
        $admin = $this->userRow(['id' => 4242]);
        $this->shardRow(1, ServerShard::STATUS_SERVING, 10);
        $this->serverRow(7701, null, [1]);
        ServerMachine::forceCreate([
            'id' => 7502, 'name' => 'p30-m-7502', 'role' => 'landing',
            'is_active' => 1, 'shard_id' => null, 'carries_enterprise' => 0,
            'token' => Str::random(32),
        ]);
        $ctl = app(ShardController::class);

        $ctl->create($this->adminRequest(['name' => '控制器建片'], $admin));
        $shard = ServerShard::where('name', '控制器建片')->firstOrFail();
        $ctl->update($this->adminRequest(['name' => '控制器改名'], $admin), $shard->id);
        $ctl->assignServer($this->adminRequest(['shard_id' => 1], $admin), 7701);
        $ctl->assignMachine($this->adminRequest(['shard_id' => 1], $admin), 7502);
        $ctl->machineCarries($this->adminRequest(['value' => true], $admin), 7502);
        $resp = $ctl->createServer($this->adminRequest([
            'shard_id' => 1,
            'type' => 'vless', 'name' => 'p30-cs-1', 'group_ids' => [1],
            'host' => 'cs1.example.invalid', 'port' => '443', 'server_port' => 443,
            'rate' => 1, 'protocol_settings' => ['tls' => 0, 'network' => 'tcp'],
        ], $admin));
        $body = method_exists($resp, 'getData') ? $resp->getData(true) : null;
        $this->assertSame('success', $body['status'] ?? null,
            'createServer must succeed so its in-closure assign runs: ' . json_encode($body));

        $rows = AdminAuditLog::query()->orderBy('id')->get();
        $this->assertCount(6, $rows, 'one audit row per controller write (createServer assign included)');
        foreach ($rows as $row) {
            $data = json_decode((string) $row->request_data, true);
            $this->assertSame('admin:4242', $data['actor'] ?? null,
                "controller path must forward the real actor ({$row->action})");
            $this->assertSame(0, (int) $row->admin_id,
                "'admin:{id}' is a non-numeric label: admin_id stays 0, label preserved verbatim");
        }
        $this->assertSame(2, $rows->where('action', 'shard.assign_server_shard')->count(),
            'assignServer endpoint + createServer closure both audited');
    }
}

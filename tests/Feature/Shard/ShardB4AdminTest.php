<?php

namespace Tests\Feature\Shard;

use App\Models\Order;
use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\ServerShard;
use App\Models\ShardFulfillmentException;
use App\Models\ShardMove;
use App\Models\User;
use App\Models\UserShardLog;
use App\Services\OrderService;
use App\Services\Shard\EnterpriseDependencyException;
use App\Services\Shard\ShardAdminService;
use App\Services\Shard\ShardAttributionService;
use App\Services\Shard\ShardEnterpriseGuard;
use App\Services\Shard\ShardException;
use App\Services\Shard\ShardLifecycleException;
use App\Services\Shard\ShardLifecycleService;
use App\Services\Shard\ShardMoveService;
use App\Services\Shard\ShardPhaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Shard B4: admin shard management — lifecycle preflight (§10.3
 * full set), enterprise dual-layer interception (§8.2), assignment
 * rules (§8.1), move initiation gates (§7), exception-queue
 * dispositions incl. the repair closure (§8.3 / C18), the §2.2
 * metrics read model, the admin plan-change walkthrough, and the
 * F/G refusal classes on the queue API.
 */
class ShardB4AdminTest extends TestCase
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

        foreach ([
            ['id' => 3, 'group_id' => 1, 'name' => 'b4-personal', 'prices' => [Plan::PERIOD_MONTHLY => 29]],
            ['id' => 4, 'group_id' => 1, 'name' => 'b4-trial', 'prices' => [Plan::PERIOD_MONTHLY => 0]],
            ['id' => 5, 'group_id' => 2, 'name' => 'b4-svip', 'prices' => [Plan::PERIOD_MONTHLY => 59]],
            ['id' => 6, 'group_id' => 5, 'name' => 'b4-ent-port', 'prices' => [Plan::PERIOD_MONTHLY => 99]],
            ['id' => 7, 'group_id' => 31, 'name' => 'b4-ent-machine', 'prices' => [Plan::PERIOD_MONTHLY => 299]],
        ] as $p) {
            Plan::forceCreate($p + [
                'transfer_enable' => 200, 'show' => 1, 'sort' => 0, 'renew' => 1, 'sell' => 1,
                'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY, 'capacity_limit' => null,
            ]);
        }
        DB::table('v2_server_group')->insert([
            ['id' => 1, 'name' => '基础', 'created_at' => $this->now, 'updated_at' => $this->now],
            ['id' => 2, 'name' => '高级', 'created_at' => $this->now, 'updated_at' => $this->now],
            ['id' => 5, 'name' => '企业专用', 'created_at' => $this->now, 'updated_at' => $this->now],
            ['id' => 31, 'name' => '[ENT] 整机', 'created_at' => $this->now, 'updated_at' => $this->now],
        ]);
    }

    // ---------------------------------------------------------------
    // Fixtures
    // ---------------------------------------------------------------

    private function shardRow(int $id, int $status = 0, ?int $capacity = null, ?array $hosts = null): void
    {
        // The B1 migration seeds row 1 (status=1, capacity=NULL);
        // tests replace rows wholesale to pin their own state.
        DB::table('v2_server_shard')->where('id', $id)->delete();
        DB::table('v2_server_shard')->insert([
            'id' => $id, 'name' => '组别 ' . $id, 'code' => 'g' . $id,
            'status' => $status, 'capacity' => $capacity,
            'subscribe_hosts' => $hosts === null ? null : json_encode($hosts),
            'remark' => 'b4 test', 'created_at' => $this->now, 'updated_at' => $this->now,
        ]);
    }

    private function line(int $id, ?int $shardId, array $groups, ?int $machineId = null, int $enabled = 1): void
    {
        DB::table('v2_server')->insert([
            'id' => $id, 'type' => 'vless', 'name' => 'b4-s-' . $id,
            'host' => 'example.invalid', 'port' => '443', 'server_port' => 443,
            'group_ids' => json_encode(array_map('strval', $groups)),
            'rate' => 1, 'show' => 1, 'enabled' => $enabled, 'machine_id' => $machineId,
            'shard_id' => $shardId, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function machineRow(int $id, ?int $shardId = null, int $carries = 0, int $active = 1): ServerMachine
    {
        return ServerMachine::forceCreate([
            'id' => $id, 'name' => 'b4-m-' . $id, 'role' => 'landing',
            'is_active' => $active, 'shard_id' => $shardId, 'carries_enterprise' => $carries,
            'token' => Str::random(32),
        ]);
    }

    private function userRow(array $attrs = []): User
    {
        return User::forceCreate($attrs + [
            'email' => 'b4-' . Str::uuid() . '@example.invalid',
            'password' => bcrypt('password'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0, 'transfer_enable' => 0, 'banned' => 0,
            'plan_id' => null, 'group_id' => 1, 'expired_at' => 0,
            'shard_id' => null, 'shard_kind' => 0,
        ]);
    }

    private function adminActing(): User
    {
        $admin = $this->userRow(['is_admin' => 1, 'email' => 'b4-admin@example.invalid']);
        Sanctum::actingAs($admin);
        return $admin;
    }

    private function uriBySuffix(string $suffix): string
    {
        foreach (Route::getRoutes() as $route) {
            if (str_ends_with($route->uri(), $suffix)) {
                return '/' . $route->uri();
            }
        }
        $this->fail("route *{$suffix} is not registered");
    }

    private function adminUriBySuffix(string $suffix): string
    {
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/v2/') && str_ends_with($route->uri(), $suffix)) {
                return '/' . $route->uri();
            }
        }
        $this->fail("admin route *{$suffix} is not registered");
    }

    private function shardApiBase(): string
    {
        return dirname(route('suzu.shard.list', absolute: false));
    }

    private function checkByKey(array $checks, string $key): array
    {
        foreach ($checks as $check) {
            if ($check['key'] === $key) {
                return $check;
            }
        }
        $this->fail("preflight check {$key} missing");
    }

    // ---------------------------------------------------------------
    // Move switch (migration 000007 + phase read)
    // ---------------------------------------------------------------

    public function test_move_switch_defaults_off_and_phase_reads_db_directly(): void
    {
        $phase = app(ShardPhaseService::class);
        $this->assertSame('0', (string) DB::table('v2_settings')
            ->where('name', 'shard_move_enabled')->value('value'));
        $this->assertFalse($phase->moveEnabled());

        DB::table('v2_settings')->where('name', 'shard_move_enabled')->update(['value' => '1']);
        $this->assertTrue($phase->moveEnabled());
    }

    // ---------------------------------------------------------------
    // Lifecycle layer: §10.3 full preflight
    // ---------------------------------------------------------------

    public function test_disable_preflight_clean_shard_passes_and_status_writes(): void
    {
        $this->shardRow(1, ServerShard::STATUS_PREPARING);
        $lifecycle = app(ShardLifecycleService::class);
        $checks = $lifecycle->disablePreflight(1, $this->now);
        foreach ($checks as $check) {
            $this->assertTrue($check['ok'], "check {$check['key']} should pass on a clean shard");
        }
        $this->assertTrue($lifecycle->canDisable(1, $this->now));
        $lifecycle->changeStatus(1, ServerShard::STATUS_DISABLED, 'admin:1');
        $this->assertSame(ServerShard::STATUS_DISABLED, (int) ServerShard::find(1)->status);
    }

    public function test_disable_preflight_blocks_on_subscribe_hosts(): void
    {
        $this->shardRow(1, 0, null, ['s9.example.invalid']);
        $lifecycle = app(ShardLifecycleService::class);
        $check = $this->checkByKey($lifecycle->disablePreflight(1, $this->now), 'subscribe_hosts_detached');
        $this->assertFalse($check['ok']);
        $this->assertSame(1, $check['count']);
        try {
            $lifecycle->changeStatus(1, ServerShard::STATUS_DISABLED, 'admin:1');
            $this->fail('expected ShardLifecycleException');
        } catch (ShardLifecycleException $e) {
            $failing = array_values(array_map(fn ($c) => $c['key'],
                array_filter($e->checks, fn ($c) => !$c['ok'])));
            $this->assertSame(['subscribe_hosts_detached'], $failing,
                'the refusal must be caused by the subscribe_hosts check specifically');
        }
        $this->assertSame(0, (int) ServerShard::find(1)->status);
    }

    public function test_disable_preflight_blocks_on_attributed_user_and_open_exception_and_pending_order(): void
    {
        $this->shardRow(1, 1, 10);
        $user = $this->userRow([
            'plan_id' => 3, 'expired_at' => $this->now + 86400,
            'shard_id' => 1, 'shard_kind' => ShardAttributionService::KIND_FORMAL,
        ]);
        $order = Order::forceCreate([
            'user_id' => $user->id, 'plan_id' => 3, 'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY, 'trade_no' => 'b4-block-1',
            'total_amount' => 2900, 'status' => Order::STATUS_PROCESSING,
            'paid_at' => $this->now, 'created_at' => $this->now, 'updated_at' => $this->now,
        ]);
        DB::table('v2_shard_fulfillment_exception')->insert([
            'order_id' => $order->id, 'user_id' => $user->id, 'reason' => 'no_candidate',
            'state' => 'open', 'handler' => null, 'created_at' => $this->now, 'resolved_at' => null,
        ]);
        $lifecycle = app(ShardLifecycleService::class);
        $checks = $lifecycle->disablePreflight(1, $this->now);
        $this->assertFalse($this->checkByKey($checks, 'active_users')['ok']);
        $this->assertFalse($this->checkByKey($checks, 'attributed_users')['ok']);
        $this->assertFalse($this->checkByKey($checks, 'unfulfilled_orders')['ok']);
        $this->assertFalse($this->checkByKey($checks, 'open_exceptions')['ok']);
        $this->assertTrue($this->checkByKey($checks, 'audit_retention_decided')['ok']);
        $this->assertFalse($lifecycle->canDisable(1, $this->now));
    }

    public function test_disable_preflight_blocks_on_enterprise_machine_and_prepared_move(): void
    {
        $this->shardRow(1, 1, 10);
        $this->shardRow(2, 0);
        $this->machineRow(501, 1, carries: 1);
        $user = $this->userRow(['plan_id' => 3, 'shard_id' => 2, 'shard_kind' => 1, 'expired_at' => $this->now + 100]);
        DB::table('v2_shard_move')->insert([
            'user_id' => $user->id, 'from_shard_id' => 2, 'to_shard_id' => 1,
            'state' => 'prepared', 'prepared_at' => $this->now, 'actor' => 'admin:1',
        ]);
        $lifecycle = app(ShardLifecycleService::class);
        $checks = $lifecycle->disablePreflight(1, $this->now);
        $this->assertFalse($this->checkByKey($checks, 'machine_enterprise_free')['ok']);
        $this->assertFalse($this->checkByKey($checks, 'in_flight_moves')['ok']);
    }

    public function test_lifecycle_delegates_other_transitions_to_coordination_service(): void
    {
        $this->shardRow(1, 0, null);
        $lifecycle = app(ShardLifecycleService::class);
        $this->assertNull(ServerShard::find(1)->capacity);
        $lifecycle->changeStatus(1, ServerShard::STATUS_SERVING, 'admin:1');
        $this->assertSame(1, (int) ServerShard::find(1)->status);
        $lifecycle->changeStatus(1, ServerShard::STATUS_EXIT_ONLY, 'admin:1');
        $this->assertSame(2, (int) ServerShard::find(1)->status);
    }

    // ---------------------------------------------------------------
    // Enterprise guard determination
    // ---------------------------------------------------------------

    public function test_enterprise_guard_determination_matches_backfill_sources(): void
    {
        $guard = app(ShardEnterpriseGuard::class);
        $this->assertSame([5, 31], $guard->enterpriseGroupIds());

        $this->line(601, null, [5]);
        $entServer = Server::find(601);
        $this->assertTrue($guard->serverCarriesEnterprise($entServer));
        $this->assertNotEmpty($guard->serverDependencies($entServer));

        $this->line(602, null, [1]);
        $plainServer = Server::find(602);
        $this->assertFalse($guard->serverCarriesEnterprise($plainServer));

        DB::table('suzu_enterprise_inventory_nodes')->insert([
            'kit_id' => 900, 'server_id' => 602, 'node_role' => 'primary', 'port' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertTrue($guard->serverCarriesEnterprise($plainServer->refresh()));

        $flagMachine = $this->machineRow(501, null, carries: 1);
        $this->assertTrue($guard->machineCarriesEnterprise($flagMachine));

        $hostMachine = $this->machineRow(502);
        $this->line(603, null, [31], machineId: 502);
        $this->assertTrue($guard->machineCarriesEnterprise($hostMachine));
        $deps = $guard->machineDependencies($hostMachine);
        $this->assertSame('enterprise_server', $deps[0]['type']);
        $this->assertSame(603, $deps[0]['id']);

        // A machine designated as an enterprise purpose landing
        // machine carries enterprise even with no hosted servers
        // (suzu_enterprise_purpose.machine_id designates the landing
        // machine; the kits table has no machine_id column - the
        // production snapshot schema is the ground truth, caught by
        // the B4 replica acceptance).
        $landingMachine = $this->machineRow(503);
        DB::table('suzu_enterprise_purpose')->insert([
            'id' => 77, 'code' => 'ent-b4', 'name' => '企业蓝图', 'machine_id' => 503,
            'created_at' => '2026-12-18 00:00:00', 'updated_at' => '2026-12-18 00:00:00',
        ]);
        $this->assertTrue($guard->machineCarriesEnterprise($landingMachine));
        $purposeDeps = array_values(array_filter(
            $guard->machineDependencies($landingMachine),
            static fn ($d) => $d['type'] === 'enterprise_purpose_landing'));
        $this->assertCount(1, $purposeDeps);
        $this->assertSame(77, $purposeDeps[0]['id']);
    }

    // ---------------------------------------------------------------
    // Dual-layer interception through the real controllers
    // ---------------------------------------------------------------

    public function test_machine_disable_drop_and_role_change_are_intercepted_for_enterprise_machine(): void
    {
        $this->adminActing();
        $machine = $this->machineRow(501, null, carries: 1);
        $save = $this->uriBySuffix('server/machine/save');

        $resp = $this->postJson($save, ['id' => 501, 'name' => 'b4-m-501', 'is_active' => false]);
        $resp->assertStatus(422);
        $this->assertNotEmpty($resp->json('data.dependencies'));
        $this->assertSame(1, (int) ServerMachine::find(501)->is_active);

        $resp = $this->postJson($this->uriBySuffix('server/machine/drop'), ['id' => 501]);
        $resp->assertStatus(422);
        $this->assertNotNull(ServerMachine::find(501));

        $resp = $this->postJson($this->uriBySuffix('server/machine/setRole'), ['id' => 501, 'role' => 'relay']);
        $resp->assertStatus(422);
        $this->assertSame('landing', ServerMachine::find(501)->role);

        $plain = $this->machineRow(502);
        $resp = $this->postJson($save, ['id' => 502, 'name' => 'b4-m-502', 'is_active' => false]);
        $resp->assertOk()->assertJsonPath('status', 'success');
        $this->assertSame(0, (int) ServerMachine::find(502)->is_active);
    }

    public function test_server_disable_delete_and_batch_paths_are_intercepted_for_enterprise_node(): void
    {
        $this->adminActing();
        $this->line(601, null, [5]);
        $this->line(602, null, [1]);
        $manage = fn (string $action) => $this->uriBySuffix('server/manage/' . $action);

        $resp = $this->postJson($manage('update'), ['id' => 601, 'enabled' => false]);
        $resp->assertStatus(422);
        $this->assertNotEmpty($resp->json('data.dependencies'));
        $this->assertSame(1, (int) Server::find(601)->enabled);

        $resp = $this->postJson($manage('drop'), ['id' => 601]);
        $resp->assertStatus(422);
        $this->assertNotNull(Server::find(601));

        $resp = $this->postJson($manage('batchDelete'), ['ids' => [601, 602]]);
        $resp->assertStatus(422);
        $this->assertNotNull(Server::find(601));
        $this->assertNotNull(Server::find(602));

        $resp = $this->postJson($manage('batchUpdate'), ['ids' => [601], 'enabled' => false]);
        $resp->assertStatus(422);
        $this->assertSame(1, (int) Server::find(601)->enabled);

        $resp = $this->postJson($manage('update'), ['id' => 602, 'enabled' => false]);
        $resp->assertOk()->assertJsonPath('status', 'success');
        $this->assertSame(0, (int) Server::find(602)->enabled);
    }

    // ---------------------------------------------------------------
    // Assignment rules (§8.1)
    // ---------------------------------------------------------------

    public function test_assignment_rules_for_servers_and_machines(): void
    {
        $admin = app(ShardAdminService::class);
        $this->shardRow(1, 1, 10);
        $this->line(601, null, [5]);
        $this->line(602, null, [1]);
        $this->line(52, null, [1]);
        $this->line(118, null, []);

        try {
            $admin->assignServerShard(601, 1);
            $this->fail('expected EnterpriseDependencyException');
        } catch (EnterpriseDependencyException $e) {
            $this->assertNotEmpty($e->dependencies);
        }
        $this->assertNull(Server::find(601)->shard_id);

        try {
            $admin->assignServerShard(52, 1);
            $this->fail('expected DomainException for agent infra');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('agent 基础设施节点', $e->getMessage());
        }
        $this->assertNull(Server::find(52)->shard_id);
        try {
            $admin->assignServerShard(118, 1);
            $this->fail('expected DomainException for staging');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('演练节点', $e->getMessage());
        }
        $this->assertNull(Server::find(118)->shard_id);

        $server = $admin->assignServerShard(602, 1);
        $this->assertSame(1, (int) $server->shard_id);
        $server = $admin->assignServerShard(602, null);
        $this->assertNull($server->shard_id);

        $entMachine = $this->machineRow(501, null, carries: 1);
        try {
            $admin->assignMachineShard(501, 1);
            $this->fail('expected EnterpriseDependencyException for machine reassign');
        } catch (EnterpriseDependencyException) {
        }

        $hostMachine = $this->machineRow(502);
        $this->line(603, null, [31], machineId: 502);
        try {
            $admin->setMachineCarriesEnterprise(502, false);
            $this->fail('expected EnterpriseDependencyException when clearing flag over live nodes');
        } catch (EnterpriseDependencyException $e) {
            $this->assertSame('enterprise_server', $e->dependencies[0]['type']);
        }
        Server::find(603)->delete();
        $machine = $admin->setMachineCarriesEnterprise(502, false);
        $this->assertSame(0, (int) $machine->carries_enterprise);
    }

    // ---------------------------------------------------------------
    // Move initiation (§7): switch + preconditions + withdraw
    // ---------------------------------------------------------------

    public function test_move_initiation_gates_and_withdraw(): void
    {
        $moves = app(ShardMoveService::class);
        $this->shardRow(1, 1, 10);
        $this->shardRow(2, 1, 10);
        $this->shardRow(3, 0, null);
        $user = $this->userRow([
            'plan_id' => 3, 'expired_at' => $this->now + 86400,
            'shard_id' => 1, 'shard_kind' => 1,
        ]);

        try {
            $moves->initiate($user->id, 2, 'admin:1');
            $this->fail('expected move_disabled');
        } catch (ShardException $e) {
            $this->assertSame('move_disabled', $e->reason);
        }

        DB::table('v2_settings')->where('name', 'shard_move_enabled')->update(['value' => '1']);

        try {
            $moves->initiate($user->id, 1, 'admin:1');
            $this->fail('expected move_target_same');
        } catch (ShardException $e) {
            $this->assertSame('move_target_same', $e->reason);
        }
        try {
            $moves->initiate($user->id, 3, 'admin:1');
            $this->fail('expected move_target_not_serving');
        } catch (ShardException $e) {
            $this->assertSame('move_target_not_serving', $e->reason);
        }

        $trial = $this->userRow(['plan_id' => 4, 'shard_id' => 1, 'shard_kind' => 2, 'expired_at' => $this->now + 100]);
        try {
            $moves->initiate($trial->id, 2, 'admin:1');
            $this->fail('expected move_source_not_formal');
        } catch (ShardException $e) {
            $this->assertSame('move_source_not_formal', $e->reason);
        }

        $move = $moves->initiate($user->id, 2, 'admin:1');
        $this->assertSame(ShardMove::STATE_PREPARED, $move->state);
        $this->assertSame(1, (int) $move->from_shard_id);

        try {
            $moves->initiate($user->id, 2, 'admin:1');
            $this->fail('expected move_already_in_flight');
        } catch (ShardException $e) {
            $this->assertSame('move_already_in_flight', $e->reason);
        }

        $withdrawn = $moves->withdraw($move->id, 'admin:1');
        $this->assertSame(ShardMove::STATE_FAILED, $withdrawn->state);
        $this->assertStringStartsWith('withdrawn_by_admin', (string) $withdrawn->failure_reason);
        try {
            $moves->withdraw($move->id, 'admin:1');
            $this->fail('expected move_not_withdrawable');
        } catch (ShardException $e) {
            $this->assertSame('move_not_withdrawable', $e->reason);
        }
    }

    // ---------------------------------------------------------------
    // Exception dispositions (service level)
    // ---------------------------------------------------------------

    public function test_exception_manual_resolve_and_refund_close(): void
    {
        $service = app(ShardAttributionService::class);
        $user = $this->userRow(['plan_id' => 3]);
        $order = Order::forceCreate([
            'user_id' => $user->id, 'plan_id' => 3, 'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY, 'trade_no' => 'b4-exc-1',
            'total_amount' => 2900, 'status' => Order::STATUS_PROCESSING,
            'paid_at' => $this->now, 'created_at' => $this->now, 'updated_at' => $this->now,
        ]);
        $row = $service->recordException($order->id, $user->id, ShardAttributionService::EXC_NO_CANDIDATE);
        $this->assertSame(ShardFulfillmentException::STATE_OPEN, $row->state);

        $resolved = $service->resolveException($row->id, 'admin:9');
        $this->assertSame(ShardFulfillmentException::STATE_RESOLVED, $resolved->state);
        $this->assertSame('admin:9', $resolved->handler);
        try {
            $service->resolveException($row->id, 'admin:9');
            $this->fail('expected exception_not_open');
        } catch (ShardException $e) {
            $this->assertSame('exception_not_open', $e->reason);
        }

        $order2 = Order::forceCreate([
            'user_id' => $user->id, 'plan_id' => 3, 'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY, 'trade_no' => 'b4-exc-2',
            'total_amount' => 2900, 'status' => Order::STATUS_PROCESSING,
            'paid_at' => $this->now, 'created_at' => $this->now, 'updated_at' => $this->now,
        ]);
        $row2 = $service->recordException($order2->id, $user->id, ShardAttributionService::EXC_AUTOSIGN_SUSPENDED);
        $refunded = $service->markExceptionRefunded($row2->id, 'admin:9');
        $this->assertSame(ShardFulfillmentException::STATE_REFUNDED, $refunded->state);
    }

    // ---------------------------------------------------------------
    // Metrics read model (§2.2 two numbers)
    // ---------------------------------------------------------------

    public function test_shard_metrics_match_capacity_layer_definitions(): void
    {
        $this->shardRow(1, 1, 100);
        $this->shardRow(2, 1, 100);
        $mk = fn (array $attrs) => $this->userRow($attrs + ['shard_id' => 1, 'shard_kind' => 1]);
        $mk(['plan_id' => 3, 'expired_at' => $this->now + 1000]);            // effective + occupancy
        $mk(['plan_id' => 5, 'expired_at' => $this->now + 1000]);            // effective + occupancy
        $mk(['plan_id' => 3, 'expired_at' => $this->now - 1000]);            // neither (expired)
        $this->userRow(['plan_id' => 4, 'expired_at' => $this->now + 1000,   // temporary: neither
            'shard_id' => 1, 'shard_kind' => 2]);
        $opening = $mk(['plan_id' => 3, 'expired_at' => $this->now - 1000]); // occupancy via PROCESSING order
        Order::forceCreate([
            'user_id' => $opening->id, 'plan_id' => 3, 'type' => Order::TYPE_RENEWAL,
            'period' => Plan::PERIOD_MONTHLY, 'trade_no' => 'b4-metric-1',
            'total_amount' => 2900, 'status' => Order::STATUS_PROCESSING,
            'paid_at' => $this->now, 'created_at' => $this->now, 'updated_at' => $this->now,
        ]);
        $mover = $this->userRow(['plan_id' => 3, 'expired_at' => $this->now + 1000, 'shard_id' => 2, 'shard_kind' => 1]);
        DB::table('v2_shard_move')->insert([
            'user_id' => $mover->id, 'from_shard_id' => 2, 'to_shard_id' => 1,
            'state' => 'prepared', 'prepared_at' => $this->now, 'actor' => 'admin:1',
        ]);

        $metrics = app(ShardAttributionService::class)->shardMetrics(1, $this->now);
        $this->assertSame(2, $metrics['effective_paid']);
        $this->assertSame(4, $metrics['occupancy']); // 2 effective + 1 opening + 1 prepared move-in
    }

    // ---------------------------------------------------------------
    // Admin API surface + plan-change walkthrough + repair closure
    // ---------------------------------------------------------------

    public function test_admin_api_list_detail_create_capacity_status_and_move_gate(): void
    {
        $this->adminActing();
        $this->shardRow(1, 1, 10);
        $base = $this->shardApiBase();

        $resp = $this->getJson($base . '/list');
        $resp->assertOk()->assertJsonPath('status', 'success')
            ->assertJsonPath('data.phase.move_enabled', false);
        $listed = collect($resp->json('data.shards'))->firstWhere('id', 1);
        $this->assertNotNull($listed, 'the shard must appear in the list (any position)');
        $this->assertSame(0, $listed['effective_paid']);

        $resp = $this->getJson($base . '/1');
        $resp->assertOk();
        $this->assertIsArray($resp->json('data.disable_preflight'));
        $preflightKeys = array_map(fn ($c) => $c['key'], $resp->json('data.disable_preflight'));
        $this->assertContains('active_users', $preflightKeys);

        $resp = $this->postJson($base . '/create', ['name' => '组别 9']);
        $resp->assertOk()->assertJsonPath('data.shard.status', 0);
        $newId = $resp->json('data.shard.id');

        $resp = $this->postJson($base . '/' . $newId . '/status', ['status' => 1]);
        $resp->assertOk()->assertJsonPath('data.shard.status', 1);
        $resp = $this->postJson($base . '/' . $newId . '/capacity', ['capacity' => 7]);
        $resp->assertOk()->assertJsonPath('data.shard.capacity', 7);

        $user = $this->userRow(['plan_id' => 3, 'expired_at' => $this->now + 1000, 'shard_id' => 1, 'shard_kind' => 1]);
        $resp = $this->postJson($base . '/users/' . $user->id . '/move', ['to_shard_id' => (int) $newId]);
        $resp->assertStatus(422)->assertJsonPath('data.reason', 'move_disabled');
    }

    public function test_admin_plan_change_walkthrough_creates_attribution(): void
    {
        $this->adminActing();
        // Calibrated serving shard with a deliverable personal line.
        $this->shardRow(1, 1, 10);
        $this->line(601, 1, [1, 2]);
        $user = $this->userRow(['plan_id' => null, 'expired_at' => 0]);

        $resp = $this->postJson($this->adminUriBySuffix('user/update'), [
            'id' => $user->id,
            'plan_id' => 3,
            'expired_at' => $this->now + 30 * 86400,
        ]);
        $resp->assertOk()->assertJsonPath('status', 'success');

        $fresh = $user->refresh();
        $this->assertSame(3, (int) $fresh->plan_id);
        $this->assertSame(1, (int) $fresh->shard_id);
        $this->assertSame(ShardAttributionService::KIND_FORMAL, (int) $fresh->shard_kind);
        $this->assertSame(1, UserShardLog::where('user_id', $user->id)
            ->where('reason', ShardAttributionService::REASON_AUTO_ASSIGN)->count());
    }

    public function test_exception_repair_closure_through_api(): void
    {
        $this->adminActing();
        // Paid order created pre-activation; activation strands it
        // (no qualifying shard), open() records the exception.
        $user = $this->userRow([
            'plan_id' => 4, 'group_id' => 1, 'transfer_enable' => 1,
            'expired_at' => $this->now + 7200, 'shard_id' => null, 'shard_kind' => 2,
        ]);
        $order = OrderService::createFromRequest($user->fresh(), Plan::find(3), Plan::PERIOD_MONTHLY)->refresh();
        $order->status = Order::STATUS_PROCESSING;
        $order->paid_at = $this->now;
        $order->save();

        DB::table('v2_settings')->where('name', 'shard_activation_state')->update(['value' => 'activated']);
        DB::table('v2_settings')->where('name', 'shard_autosign_enabled')->update(['value' => '1']);
        try {
            (new OrderService($order))->open();
            $this->fail('expected no_candidate ShardException');
        } catch (ShardException $e) {
            $this->assertSame(ShardAttributionService::EXC_NO_CANDIDATE, $e->reason);
        }
        $exception = ShardFulfillmentException::where('order_id', $order->id)
            ->where('state', ShardFulfillmentException::STATE_OPEN)->first();
        $this->assertNotNull($exception);

        $this->shardRow(2, 1, 10);
        $this->line(601, 2, [1, 2]);

        $resp = $this->postJson($this->shardApiBase() . '/exceptions/' . $exception->id . '/repair', [
            'target_shard_id' => 2,
        ]);
        $resp->assertOk()->assertJsonPath('status', 'success')
            ->assertJsonPath('data.closed', true)
            ->assertJsonPath('data.order.status', Order::STATUS_COMPLETED)
            ->assertJsonPath('data.attribution.shard_id', 2)
            ->assertJsonPath('data.attribution.shard_kind', ShardAttributionService::KIND_FORMAL)
            ->assertJsonPath('data.exception.state', ShardFulfillmentException::STATE_RESOLVED);
        $this->assertSame(3, (int) $user->refresh()->plan_id);
        $this->assertGreaterThan($this->now, (int) $user->expired_at);
        $this->assertSame(1, UserShardLog::where('user_id', $user->id)
            ->where('reason', ShardAttributionService::REASON_REPAIR)->count());
    }

    public function test_exceptions_api_merges_fg_refusal_classes_per_user(): void
    {
        $this->adminActing();
        $this->shardRow(1, 0, null); // preparing -> class F source
        $fOnly = $this->userRow(['plan_id' => null, 'shard_id' => 1, 'shard_kind' => 0]);
        $gOnly = $this->userRow(['plan_id' => 3, 'shard_id' => null, 'shard_kind' => 2, 'expired_at' => $this->now + 100]);
        $both = $this->userRow(['plan_id' => 3, 'shard_id' => 1, 'shard_kind' => 2, 'expired_at' => $this->now + 100]);

        $order = Order::forceCreate([
            'user_id' => $fOnly->id, 'plan_id' => 3, 'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY, 'trade_no' => 'b4-fg-1',
            'total_amount' => 2900, 'status' => Order::STATUS_PROCESSING,
            'paid_at' => $this->now, 'created_at' => $this->now, 'updated_at' => $this->now,
        ]);
        DB::table('v2_shard_fulfillment_exception')->insert([
            'order_id' => $order->id, 'user_id' => $fOnly->id, 'reason' => 'no_candidate',
            'state' => 'open', 'handler' => null, 'created_at' => $this->now, 'resolved_at' => null,
        ]);

        $resp = $this->getJson($this->shardApiBase() . '/exceptions?state=open');
        $resp->assertOk();
        $refusals = collect($resp->json('data.refusals'))->keyBy('user_id');
        $this->assertSame(['F'], $refusals[$fOnly->id]['classes']);
        $this->assertSame(['G'], $refusals[$gOnly->id]['classes']);
        $this->assertSame(['F', 'G'], $refusals[$both->id]['classes']);
        $this->assertEquals(
            ['no_candidate' => 1, 'attribution_missing' => 0,
             'group_unavailable' => 0, 'autosign_suspended' => 0],
            $resp->json('data.open_by_reason'),
            'open_by_reason must carry the actual per-reason counts, not only the key set'
        );
    }

    public function test_admin_api_rejects_non_admin_and_guest_callers(): void
    {
        $this->shardRow(1, 1, 10);
        $base = $this->shardApiBase();

        // Guest (no credentials at all): every shard admin endpoint refuses
        // (the admin gate answers 403 even without credentials).
        $this->getJson($base . '/list')->assertForbidden();
        $this->getJson($base . '/1')->assertForbidden();
        $this->postJson($base . '/create', ['name' => 'guest-x'])->assertForbidden();
        $this->postJson($base . '/1/capacity', ['capacity' => 7])->assertForbidden();
        $this->postJson($base . '/1/status', ['status' => 1])->assertForbidden();
        $this->getJson($base . '/exceptions?state=open')->assertForbidden();

        // Authenticated non-admin: the same surface is forbidden, and
        // the high-privilege write endpoints (move / repair) refuse too.
        $user = $this->userRow(['plan_id' => 3, 'expired_at' => $this->now + 1000,
            'shard_id' => 1, 'shard_kind' => 1]);
        Sanctum::actingAs($user);
        $this->getJson($base . '/list')->assertForbidden();
        $this->getJson($base . '/1')->assertForbidden();
        $this->postJson($base . '/create', ['name' => 'user-x'])->assertForbidden();
        $this->postJson($base . '/1/capacity', ['capacity' => 7])->assertForbidden();
        $this->postJson($base . '/1/status', ['status' => 1])->assertForbidden();
        $this->getJson($base . '/exceptions?state=open')->assertForbidden();
        $this->postJson($base . '/users/' . $user->id . '/move', ['to_shard_id' => 1])->assertForbidden();
        $this->postJson($base . '/exceptions/1/repair', ['target_shard_id' => 1])->assertForbidden();

        // None of the rejected calls wrote anything.
        $this->assertSame(10, (int) ServerShard::find(1)->capacity);
        $this->assertSame(1, (int) ServerShard::find(1)->status);
        $this->assertSame(1, (int) DB::table('v2_server_shard')->count());
    }
}

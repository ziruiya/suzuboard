<?php

namespace Tests\Feature\Shard;

use App\Models\Plan;
use App\Models\ShardMove;
use App\Models\User;
use App\Models\UserShardLog;
use App\Services\Shard\ShardAttributionService;
use App\Services\Shard\ShardEnterpriseGuard;
use App\Services\Shard\ShardException;
use App\Services\Shard\ShardMoveExecutor;
use App\Services\Shard\ShardMoveService;
use App\Services\Shard\ShardPhaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * R2-P2-069 (audit P-31, P2 singles): shard-side fixes
 * F-P-31-01 / 10 / 15 / 17.
 */
class R2P2069ShardFixTest extends TestCase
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
            ['id' => 3, 'group_id' => 1, 'name' => 'p31-personal', 'prices' => [Plan::PERIOD_MONTHLY => 29]],
            ['id' => 5, 'group_id' => 2, 'name' => 'p31-svip', 'prices' => [Plan::PERIOD_MONTHLY => 59]],
        ] as $p) {
            Plan::forceCreate($p + [
                'transfer_enable' => 200, 'show' => 1, 'sort' => 0, 'renew' => 1, 'sell' => 1,
                'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY, 'capacity_limit' => null,
            ]);
        }
        DB::table('v2_server_group')->insert([
            ['id' => 1, 'name' => 'g1', 'created_at' => $this->now, 'updated_at' => $this->now],
            ['id' => 2, 'name' => 'g2', 'created_at' => $this->now, 'updated_at' => $this->now],
        ]);
    }

    private function shardRow(int $id, int $status = 1, ?int $capacity = 10): void
    {
        DB::table('v2_server_shard')->where('id', $id)->delete();
        DB::table('v2_server_shard')->insert([
            'id' => $id, 'name' => 'shard ' . $id, 'code' => 'g' . $id,
            'status' => $status, 'capacity' => $capacity,
            'subscribe_hosts' => json_encode(['s' . $id . '.example.invalid']),
            'remark' => 'p31 test', 'created_at' => $this->now, 'updated_at' => $this->now,
        ]);
    }

    private function line(int $id, ?int $shardId, array $groups): void
    {
        DB::table('v2_server')->insert([
            'id' => $id, 'type' => 'vless', 'name' => 'p31-s-' . $id,
            'host' => 'example.invalid', 'port' => '443', 'server_port' => 443,
            'group_ids' => json_encode(array_map('strval', $groups)),
            'rate' => 1, 'show' => 1, 'enabled' => 1, 'machine_id' => null,
            'shard_id' => $shardId, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function userRow(array $attrs = []): User
    {
        return User::forceCreate($attrs + [
            'email' => 'p31-' . Str::uuid() . '@example.invalid',
            'password' => 'password',
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0, 'transfer_enable' => 0, 'banned' => 0,
            'plan_id' => null, 'group_id' => 1, 'expired_at' => 0,
            'shard_id' => null, 'shard_kind' => 0,
        ]);
    }

    private function twoGroupsWithUser(): User
    {
        $this->shardRow(1, 1, 10);
        $this->shardRow(2, 1, 10);
        $this->line(101, 1, [1]);
        $this->line(201, 2, [1]);
        return $this->userRow([
            'plan_id' => 3, 'expired_at' => $this->now + 86400,
            'shard_id' => 1, 'shard_kind' => ShardAttributionService::KIND_FORMAL,
        ]);
    }

    private function setSwitch(string $name, string $value): void
    {
        DB::table('v2_settings')->where('name', $name)->update(['value' => $value]);
    }

    // F-P-31-01: missing enterprise source table must fail CLOSED.
    public function test_enterprise_guard_fails_closed_when_source_table_missing(): void
    {
        Schema::drop('suzu_enterprise_inventory_kits');
        try {
            app(ShardEnterpriseGuard::class)->enterpriseGroupIds();
            $this->fail('missing enterprise source table must refuse, not return an empty set');
        } catch (ShardException $e) {
            $this->assertSame('enterprise_source_missing', $e->reason);
        }
    }

    public function test_enterprise_guard_fails_closed_when_nodes_table_missing(): void
    {
        Schema::drop('suzu_enterprise_inventory_nodes');
        try {
            app(ShardEnterpriseGuard::class)->enterpriseInventoryServerIds();
            $this->fail('missing nodes table must refuse, not return an empty set');
        } catch (ShardException $e) {
            $this->assertSame('enterprise_source_missing', $e->reason);
        }
    }

    public function test_enterprise_guard_works_when_tables_present(): void
    {
        $this->assertSame([], app(ShardEnterpriseGuard::class)->enterpriseGroupIds());
    }

    // F-P-31-15: a committed move is still in flight; no second initiation.
    public function test_initiate_refused_while_committed_move_in_flight(): void
    {
        $user = $this->twoGroupsWithUser();
        $this->shardRow(3, 1, 10);
        ShardMove::forceCreate([
            'user_id' => $user->id, 'from_shard_id' => 1, 'to_shard_id' => 2,
            'state' => ShardMove::STATE_COMMITTED, 'prepared_at' => $this->now,
            'committed_at' => $this->now, 'actor' => 'admin:1',
        ]);
        $this->setSwitch('shard_move_enabled', '1');
        try {
            app(ShardMoveService::class)->initiate((int) $user->id, 3, 'admin:1');
            $this->fail('a committed in-flight move must bar a second initiation');
        } catch (ShardException $e) {
            $this->assertSame('move_already_in_flight', $e->reason);
        }
        $this->assertSame(1, ShardMove::where('user_id', $user->id)->count());
    }

    // F-P-31-10: commit is serialized on the move row lock taken BEFORE
    // the attribution switch; sequential double commit stays idempotent
    // with exactly one admin_move audit row.
    public function test_commit_double_call_single_switch_and_audit(): void
    {
        $user = $this->twoGroupsWithUser();
        $this->setSwitch('shard_move_enabled', '1');
        $move = app(ShardMoveService::class)->initiate((int) $user->id, 2, 'admin:1');

        $done = app(ShardMoveExecutor::class)->commit((int) $move->id, 'admin:1');
        $again = app(ShardMoveExecutor::class)->commit((int) $move->id, 'admin:1');

        $this->assertSame(ShardMove::STATE_COMMITTED, $done->state);
        $this->assertSame(ShardMove::STATE_COMMITTED, $again->state);
        $this->assertSame(2, (int) User::find($user->id)->shard_id);
        $this->assertSame(1, UserShardLog::where('user_id', $user->id)
            ->where('reason', ShardAttributionService::REASON_ADMIN_MOVE)->count());
    }

    public function test_commit_takes_move_lock_before_attribution_switch(): void
    {
        $src = file_get_contents(app_path('Services/Shard/ShardMoveExecutor.php'));
        $commitBody = substr($src, strpos($src, 'function commit('));
        $commitBody = substr($commitBody, 0, strpos($commitBody, 'function verifyConvergence'));
        $lockPos = strpos($commitBody, 'lockForUpdate');
        $switchPos = strpos($commitBody, 'switchFormalAttribution');
        $this->assertNotFalse($lockPos, 'commit must lock the move row');
        $this->assertNotFalse($switchPos);
        $this->assertLessThan($switchPos, $lockPos,
            'the move row lock must be taken before the attribution switch (F-P-31-10)');
    }

    // F-P-31-17: boundary disable guard + write are one locked transaction.
    public function test_boundary_disable_barred_by_in_flight_move(): void
    {
        $this->twoGroupsWithUser();
        $user = User::first();
        ShardMove::forceCreate([
            'user_id' => $user->id, 'from_shard_id' => 1, 'to_shard_id' => 2,
            'state' => ShardMove::STATE_PREPARED, 'prepared_at' => $this->now, 'actor' => 'admin:1',
        ]);
        $this->setSwitch('shard_boundary_enabled', '1');
        try {
            app(ShardPhaseService::class)->setBoundaryEnabled(false, 'admin:1');
            $this->fail('boundary disable must be barred while a move is in flight');
        } catch (ShardException $e) {
            $this->assertSame('boundary_disable_barred', $e->reason);
        }
        $this->assertTrue(app(ShardPhaseService::class)->boundaryEnabled());
    }

    public function test_boundary_disable_allowed_when_no_other_shard_and_no_move(): void
    {
        $this->shardRow(1, 1, 10);
        $this->setSwitch('shard_boundary_enabled', '1');
        app(ShardPhaseService::class)->setBoundaryEnabled(false, 'admin:1');
        $this->assertFalse(app(ShardPhaseService::class)->boundaryEnabled());
    }

    public function test_boundary_guard_and_write_share_one_locked_transaction(): void
    {
        $src = file_get_contents(app_path('Services/Shard/ShardPhaseService.php'));
        $body = substr($src, strpos($src, 'function setBoundaryEnabled'));
        $body = substr($body, 0, strpos($body, 'private function writeSwitch'));
        $this->assertStringContainsString('DB::transaction', $body);
        $this->assertStringContainsString('lockForUpdate', $body);
        $txPos = strpos($body, 'DB::transaction');
        $writePos = strpos($body, 'writeSwitch');
        $this->assertLessThan($writePos, $txPos === false ? PHP_INT_MAX : $txPos + 1,
            'the switch write must be inside the guard transaction (F-P-31-17)');
    }
}

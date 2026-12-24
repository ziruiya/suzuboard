<?php

namespace Tests\Feature\Shard;

use App\Models\Plan;
use App\Models\ShardMove;
use App\Models\User;
use App\Models\UserShardLog;
use App\Services\Shard\ShardAttributionService;
use App\Services\Shard\ShardException;
use App\Services\Shard\ShardMoveExecutor;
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
 * Shard B5: the move executor (design 7.1/7.2, contract 5.4 / C02 /
 * C20 / C26, INV-13) - commit, convergence verification, failure
 * dispositions, the timeout sweep, switch gating, and the admin API
 * surface for all of it.
 */
class ShardB5MoveExecutorTest extends TestCase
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
            ['id' => 3, 'group_id' => 1, 'name' => 'b5-personal', 'prices' => [Plan::PERIOD_MONTHLY => 29]],
            ['id' => 5, 'group_id' => 2, 'name' => 'b5-svip', 'prices' => [Plan::PERIOD_MONTHLY => 59]],
        ] as $p) {
            Plan::forceCreate($p + [
                'transfer_enable' => 200, 'show' => 1, 'sort' => 0, 'renew' => 1, 'sell' => 1,
                'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY, 'capacity_limit' => null,
            ]);
        }
        DB::table('v2_server_group')->insert([
            ['id' => 1, 'name' => '基础', 'created_at' => $this->now, 'updated_at' => $this->now],
            ['id' => 2, 'name' => '高级', 'created_at' => $this->now, 'updated_at' => $this->now],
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
            'subscribe_hosts' => json_encode(['s' . $id . '.example.invalid']),
            'remark' => 'b5 test', 'created_at' => $this->now, 'updated_at' => $this->now,
        ]);
    }

    private function line(int $id, ?int $shardId, array $groups): void
    {
        DB::table('v2_server')->insert([
            'id' => $id, 'type' => 'vless', 'name' => 'b5-s-' . $id,
            'host' => 'example.invalid', 'port' => '443', 'server_port' => 443,
            'group_ids' => json_encode(array_map('strval', $groups)),
            'rate' => 1, 'show' => 1, 'enabled' => 1, 'machine_id' => null,
            'shard_id' => $shardId, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function userRow(array $attrs = []): User
    {
        return User::forceCreate($attrs + [
            'email' => 'b5-' . Str::uuid() . '@example.invalid',
            'password' => bcrypt('password'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0, 'transfer_enable' => 0, 'banned' => 0,
            'plan_id' => null, 'group_id' => 1, 'expired_at' => 0,
            'shard_id' => null, 'shard_kind' => 0,
        ]);
    }

    /** Two serving groups with lines; a paid user formally in group 1. */
    private function twoGroupsWithUser(): User
    {
        $this->shardRow(1, 1, 10);
        $this->shardRow(2, 1, 10);
        $this->line(101, 1, [1]);
        $this->line(102, 1, [1]);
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

    private function prepareMove(User $user): ShardMove
    {
        $this->setSwitch('shard_move_enabled', '1');
        return app(ShardMoveService::class)->initiate((int) $user->id, 2, 'admin:1');
    }

    private function executor(): ShardMoveExecutor
    {
        return app(ShardMoveExecutor::class);
    }

    private function moveAudits(int $userId): int
    {
        return UserShardLog::where('user_id', $userId)
            ->where('reason', ShardAttributionService::REASON_ADMIN_MOVE)->count();
    }

    // ---------------------------------------------------------------
    // Commit
    // ---------------------------------------------------------------

    public function test_commit_is_refused_while_move_switch_is_off(): void
    {
        $user = $this->twoGroupsWithUser();
        $move = $this->prepareMove($user);
        $this->setSwitch('shard_move_enabled', '0');

        try {
            $this->executor()->commit((int) $move->id, 'admin:1');
            $this->fail('commit must be gated by the move switch');
        } catch (ShardException $e) {
            $this->assertSame('move_disabled', $e->reason);
        }
        $this->assertSame(ShardMove::STATE_PREPARED, ShardMove::find($move->id)->state);
        $this->assertSame(1, (int) User::find($user->id)->shard_id);
    }

    public function test_commit_switches_attribution_stamps_and_audits(): void
    {
        $user = $this->twoGroupsWithUser();
        $move = $this->prepareMove($user);

        $done = $this->executor()->commit((int) $move->id, 'admin:1');

        $this->assertSame(ShardMove::STATE_COMMITTED, $done->state);
        $this->assertNotNull($done->committed_at);
        $fresh = User::find($user->id);
        $this->assertSame(2, (int) $fresh->shard_id);
        $this->assertSame(ShardAttributionService::KIND_FORMAL, (int) $fresh->shard_kind);
        $this->assertSame(1, $this->moveAudits((int) $user->id));
        $audit = UserShardLog::where('user_id', $user->id)
            ->where('reason', ShardAttributionService::REASON_ADMIN_MOVE)->first();
        $this->assertSame(1, (int) $audit->from_shard_id);
        $this->assertSame(2, (int) $audit->to_shard_id);
        $this->assertNull($audit->order_id);

        // Idempotent: a second commit changes nothing.
        $again = $this->executor()->commit((int) $move->id, 'admin:1');
        $this->assertSame(ShardMove::STATE_COMMITTED, $again->state);
        $this->assertSame(1, $this->moveAudits((int) $user->id));
    }

    public function test_commit_recovers_when_attribution_already_at_target(): void
    {
        $user = $this->twoGroupsWithUser();
        $move = $this->prepareMove($user);
        // Simulate the lost state write: attribution switched through
        // the service, move still prepared.
        app(ShardAttributionService::class)->switchFormalAttribution(
            $user, 2, 'admin:1', [1], true);
        $auditsBefore = $this->moveAudits((int) $user->id);

        $done = $this->executor()->commit((int) $move->id, 'admin:1');
        $this->assertSame(ShardMove::STATE_COMMITTED, $done->state);
        $this->assertSame($auditsBefore, $this->moveAudits((int) $user->id));
    }

    public function test_commit_fails_move_when_target_stops_serving(): void
    {
        $user = $this->twoGroupsWithUser();
        $move = $this->prepareMove($user);
        DB::table('v2_server_shard')->where('id', 2)->update(['status' => 2]);

        $done = $this->executor()->commit((int) $move->id, 'admin:1');
        $this->assertSame(ShardMove::STATE_FAILED, $done->state);
        $this->assertStringContainsString('commit_refused', (string) $done->failure_reason);
        $this->assertSame(1, (int) User::find($user->id)->shard_id);
        $this->assertSame(0, $this->moveAudits((int) $user->id));
    }

    public function test_commit_fails_move_when_target_uncalibrated_or_full(): void
    {
        $user = $this->twoGroupsWithUser();
        $move = $this->prepareMove($user);
        DB::table('v2_server_shard')->where('id', 2)->update(['capacity' => null]);

        $done = $this->executor()->commit((int) $move->id, 'admin:1');
        $this->assertSame(ShardMove::STATE_FAILED, $done->state);
        $this->assertStringContainsString('no_candidate', (string) $done->failure_reason);
        $this->assertSame(1, (int) User::find($user->id)->shard_id);
    }

    // ---------------------------------------------------------------
    // Convergence verification (design 7.2)
    // ---------------------------------------------------------------

    public function test_convergence_full_cycle(): void
    {
        $user = $this->twoGroupsWithUser();
        $move = $this->prepareMove($user);
        $this->setSwitch('shard_boundary_enabled', '1');
        $this->executor()->commit((int) $move->id, 'admin:1');

        $t0 = $this->now;
        $r1 = $this->executor()->verifyConvergence((int) $move->id, $t0);
        $this->assertFalse($r1['converged']);
        $this->assertTrue($r1['checks']['db_attribution']);
        $this->assertSame('target_set', $r1['checks']['pull']);
        $this->assertSame('first_match_recorded', $r1['checks']['refresh_cycle']);
        $this->assertSame($t0, (int) $r1['move']->verify_first_at);

        $r2 = $this->executor()->verifyConvergence((int) $move->id, $t0 + 3599);
        $this->assertFalse($r2['converged']);
        $this->assertSame('waiting', $r2['checks']['refresh_cycle']);

        $r3 = $this->executor()->verifyConvergence((int) $move->id, $t0 + 3600);
        $this->assertTrue($r3['converged']);
        $this->assertSame(ShardMove::STATE_CONVERGED, $r3['move']->state);
        $this->assertSame($t0 + 3600, (int) $r3['move']->converged_at);
    }

    public function test_convergence_not_evaluable_with_boundary_off(): void
    {
        $user = $this->twoGroupsWithUser();
        $move = $this->prepareMove($user);
        $this->executor()->commit((int) $move->id, 'admin:1');

        $r = $this->executor()->verifyConvergence((int) $move->id, $this->now);
        $this->assertFalse($r['converged']);
        $this->assertSame('not_evaluable_boundary_off', $r['checks']['pull']);
        $this->assertSame(ShardMove::STATE_COMMITTED, ShardMove::find($move->id)->state);
    }

    public function test_convergence_detects_attribution_drift(): void
    {
        $user = $this->twoGroupsWithUser();
        $this->setSwitch('shard_boundary_enabled', '1');
        // A committed record whose user never actually moved.
        $move = ShardMove::forceCreate([
            'user_id' => $user->id, 'from_shard_id' => 1, 'to_shard_id' => 2,
            'state' => ShardMove::STATE_COMMITTED, 'prepared_at' => $this->now,
            'committed_at' => $this->now, 'actor' => 'admin:1',
        ]);
        $r = $this->executor()->verifyConvergence((int) $move->id, $this->now);
        $this->assertFalse($r['converged']);
        $this->assertFalse($r['checks']['db_attribution']);
        $this->assertSame('foreign_servers', $r['checks']['pull']);
    }

    public function test_verify_still_runs_while_move_switch_is_off(): void
    {
        // Contract 5.4: closing the entry never strands in-flight moves.
        $user = $this->twoGroupsWithUser();
        $move = $this->prepareMove($user);
        $this->setSwitch('shard_boundary_enabled', '1');
        $this->executor()->commit((int) $move->id, 'admin:1');
        $this->setSwitch('shard_move_enabled', '0');

        $r = $this->executor()->verifyConvergence((int) $move->id, $this->now);
        $this->assertSame('target_set', $r['checks']['pull']);
        $this->assertFalse($r['converged'],
            'verify with the move switch off must not converge the move as a side effect');
        $this->assertSame(ShardMove::STATE_COMMITTED, ShardMove::find($move->id)->state,
            'verify with the move switch off must not change the move state');
    }

    // ---------------------------------------------------------------
    // Failure dispositions
    // ---------------------------------------------------------------

    public function test_fail_prepared_releases_preoccupation(): void
    {
        $user = $this->twoGroupsWithUser();
        $move = $this->prepareMove($user);
        $svc = app(ShardAttributionService::class);
        $this->assertSame(1, $svc->shardMetrics(2, $this->now)['occupancy']);

        $done = $this->executor()->fail((int) $move->id, 'operator_cancelled', 'admin:1');
        $this->assertSame(ShardMove::STATE_FAILED, $done->state);
        $this->assertStringContainsString('pre-occupation released', (string) $done->failure_reason);
        $this->assertSame(0, $svc->shardMetrics(2, $this->now)['occupancy']);
        $this->assertSame(1, (int) User::find($user->id)->shard_id);
    }

    public function test_fail_committed_with_rollback_returns_attribution(): void
    {
        $user = $this->twoGroupsWithUser();
        $move = $this->prepareMove($user);
        $this->executor()->commit((int) $move->id, 'admin:1');

        $done = $this->executor()->fail((int) $move->id, 'generation_broken', 'admin:1', true);
        $this->assertSame(ShardMove::STATE_FAILED, $done->state);
        $this->assertStringContainsString('rolled back to origin', (string) $done->failure_reason);
        $this->assertSame(1, (int) User::find($user->id)->shard_id);
        $this->assertSame(2, $this->moveAudits((int) $user->id));
    }

    public function test_fail_committed_without_rollback_keeps_attribution(): void
    {
        $user = $this->twoGroupsWithUser();
        $move = $this->prepareMove($user);
        $this->executor()->commit((int) $move->id, 'admin:1');

        $done = $this->executor()->fail((int) $move->id, 'convergence_timeout', 'admin:1', false);
        $this->assertSame(ShardMove::STATE_FAILED, $done->state);
        $this->assertStringContainsString('pending manual disposition', (string) $done->failure_reason);
        $this->assertSame(2, (int) User::find($user->id)->shard_id);
    }

    public function test_rollback_refused_when_origin_no_longer_servable(): void
    {
        $user = $this->twoGroupsWithUser();
        $move = $this->prepareMove($user);
        $this->executor()->commit((int) $move->id, 'admin:1');
        DB::table('v2_server_shard')->where('id', 1)->update(['status' => 3]);

        try {
            $this->executor()->fail((int) $move->id, 'generation_broken', 'admin:1', true);
            $this->fail('rollback to a disabled origin must be refused');
        } catch (ShardException $e) {
            $this->assertSame('group_unavailable', $e->reason);
        }
        $this->assertSame(ShardMove::STATE_COMMITTED, ShardMove::find($move->id)->state);
        $this->assertSame(2, (int) User::find($user->id)->shard_id);
    }

    // ---------------------------------------------------------------
    // Timeout sweep (C20)
    // ---------------------------------------------------------------

    public function test_timeout_sweep_fails_stale_committed_without_rollback(): void
    {
        $user = $this->twoGroupsWithUser();
        $move = $this->prepareMove($user);
        $this->executor()->commit((int) $move->id, 'admin:1');
        ShardMove::where('id', $move->id)->update(['committed_at' => $this->now - 7201]);

        $fresh = $this->prepareMove($this->userRow([
            'plan_id' => 3, 'expired_at' => $this->now + 86400,
            'shard_id' => 1, 'shard_kind' => ShardAttributionService::KIND_FORMAL,
            'email' => 'b5-fresh@example.invalid',
        ]));
        $this->executor()->commit((int) $fresh->id, 'admin:1');

        $evaluated = $this->executor()->evaluateTimeouts($this->now);
        $this->assertSame([(int) $move->id], $evaluated);
        $done = ShardMove::find($move->id);
        $this->assertSame(ShardMove::STATE_FAILED, $done->state);
        $this->assertStringContainsString('convergence_timeout', (string) $done->failure_reason);
        // C20: the timeout never rolls the attribution back by itself.
        $this->assertSame(2, (int) User::find($user->id)->shard_id);
        $this->assertSame(ShardMove::STATE_COMMITTED, ShardMove::find($fresh->id)->state);
    }

    public function test_timeout_sweep_gives_last_chance_convergence(): void
    {
        $user = $this->twoGroupsWithUser();
        $move = $this->prepareMove($user);
        $this->setSwitch('shard_boundary_enabled', '1');
        $this->executor()->commit((int) $move->id, 'admin:1');
        $r = $this->executor()->verifyConvergence((int) $move->id, $this->now - 4000);
        $this->assertSame('first_match_recorded', $r['checks']['refresh_cycle']);
        ShardMove::where('id', $move->id)->update(['committed_at' => $this->now - 7201]);

        $evaluated = $this->executor()->evaluateTimeouts($this->now);
        $this->assertSame([(int) $move->id], $evaluated);
        $this->assertSame(ShardMove::STATE_CONVERGED, ShardMove::find($move->id)->state);
    }

    // ---------------------------------------------------------------
    // Admin API surface
    // ---------------------------------------------------------------

    private function shardApiBase(): string
    {
        return dirname(route('suzu.shard.list', absolute: false));
    }

    public function test_admin_api_commit_verify_fail_and_switch_flip(): void
    {
        $user = $this->twoGroupsWithUser();
        $admin = $this->userRow(['is_admin' => 1, 'email' => 'b5-admin@example.invalid']);
        Sanctum::actingAs($admin);
        $base = $this->shardApiBase();

        $move = $this->prepareMove($user);
        $this->setSwitch('shard_boundary_enabled', '1');

        $r = $this->postJson($base . '/moves/' . $move->id . '/commit', []);
        $r->assertOk()->assertJsonPath('data.move.state', 'committed');

        $r = $this->postJson($base . '/moves/' . $move->id . '/verify', []);
        $r->assertOk()->assertJsonPath('data.converged', false)
            ->assertJsonPath('data.checks.pull', 'target_set');

        $r = $this->postJson($base . '/moves/' . $move->id . '/fail', ['reason' => 'api_drill']);
        $r->assertOk()->assertJsonPath('data.move.state', 'failed');

        $r = $this->postJson($base . '/switches', ['key' => 'move', 'value' => false]);
        $r->assertOk()->assertJsonPath('data.phase.move', false);
        $this->assertFalse(app(ShardPhaseService::class)->moveEnabled());

        $r = $this->getJson($base . '/moves');
        $r->assertOk();
        $this->assertCount(1, $r->json('data.moves'));
    }

    public function test_admin_api_boundary_disable_guard(): void
    {
        $this->twoGroupsWithUser();
        $admin = $this->userRow(['is_admin' => 1, 'email' => 'b5-admin2@example.invalid']);
        Sanctum::actingAs($admin);
        $this->setSwitch('shard_boundary_enabled', '1');

        // Shard 2 is serving: the 5.2 guard must refuse the disable.
        $r = $this->postJson($this->shardApiBase() . '/switches', ['key' => 'boundary', 'value' => false]);
        $r->assertStatus(422);
        $this->assertTrue(app(ShardPhaseService::class)->boundaryEnabled());
    }

    public function test_admin_api_rejects_non_admin_and_guest_callers(): void
    {
        $user = $this->twoGroupsWithUser();
        $base = $this->shardApiBase();
        $move = $this->prepareMove($user);
        $this->setSwitch('shard_boundary_enabled', '1');

        // Guest: move write endpoints and the switch flip refuse
        // (the admin gate answers 403 even without credentials).
        $this->postJson($base . '/moves/' . $move->id . '/commit', [])->assertForbidden();
        $this->postJson($base . '/moves/' . $move->id . '/verify', [])->assertForbidden();
        $this->postJson($base . '/moves/' . $move->id . '/fail', ['reason' => 'x'])->assertForbidden();
        $this->postJson($base . '/switches', ['key' => 'move', 'value' => false])->assertForbidden();
        $this->getJson($base . '/moves')->assertForbidden();

        // Authenticated non-admin: same surface is forbidden.
        $plain = $this->userRow(['email' => 'b5-plain@example.invalid']);
        Sanctum::actingAs($plain);
        $this->postJson($base . '/moves/' . $move->id . '/commit', [])->assertForbidden();
        $this->postJson($base . '/moves/' . $move->id . '/verify', [])->assertForbidden();
        $this->postJson($base . '/moves/' . $move->id . '/fail', ['reason' => 'x'])->assertForbidden();
        $this->postJson($base . '/switches', ['key' => 'move', 'value' => false])->assertForbidden();
        $this->getJson($base . '/moves')->assertForbidden();

        // Nothing moved and no switch flipped under the rejected calls.
        $this->assertSame(ShardMove::STATE_PREPARED, ShardMove::find($move->id)->state);
        $this->assertTrue(app(ShardPhaseService::class)->moveEnabled());
    }
}

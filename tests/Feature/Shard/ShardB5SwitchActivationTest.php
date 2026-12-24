<?php

namespace Tests\Feature\Shard;

use App\Models\Plan;
use App\Models\ShardMove;
use App\Models\User;
use App\Services\ServerService;
use App\Services\Shard\ShardActivationService;
use App\Services\Shard\ShardAttributionService;
use App\Services\Shard\ShardException;
use App\Services\Shard\ShardPhaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Shard B5: switch write paths, the boundary-disable guard
 * (contract 5.2), the activation-state writer (INV-14 / design
 * 3.6 one-way), the shard:activate runbook command, and the
 * contract section 5 stage-semantics spot checks.
 */
class ShardB5SwitchActivationTest extends TestCase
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
            ['id' => 4, 'group_id' => 1, 'name' => 'b5-trial', 'prices' => [Plan::PERIOD_MONTHLY => 0]],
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
            'email' => 'b5sa-' . Str::uuid() . '@example.invalid',
            'password' => bcrypt('password'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0, 'transfer_enable' => 0, 'banned' => 0,
            'plan_id' => null, 'group_id' => 1, 'expired_at' => 0,
            'shard_id' => null, 'shard_kind' => 0,
        ]);
    }

    private function setSwitch(string $name, string $value): void
    {
        DB::table('v2_settings')->where('name', $name)->update(['value' => $value]);
    }

    private function phase(): ShardPhaseService
    {
        return app(ShardPhaseService::class);
    }

    // ---------------------------------------------------------------
    // Switch write paths
    // ---------------------------------------------------------------

    public function test_switch_flips_write_through_and_read_back(): void
    {
        $phase = $this->phase();
        $this->assertFalse($phase->autosignEnabled());
        $phase->setAutosignEnabled(true, 'admin:1');
        $this->assertTrue($phase->autosignEnabled());
        $this->assertSame('1', (string) DB::table('v2_settings')
            ->where('name', 'shard_autosign_enabled')->value('value'));
        $phase->setAutosignEnabled(false, 'admin:1');
        $this->assertFalse($phase->autosignEnabled());

        $phase->setMoveEnabled(true, 'admin:1');
        $this->assertTrue($phase->moveEnabled());
        $phase->setBoundaryEnabled(true, 'admin:1');
        $this->assertTrue($phase->boundaryEnabled());
    }

    public function test_boundary_disable_allowed_when_only_group_one_serves(): void
    {
        $this->shardRow(1, 1, 10);
        $this->setSwitch('shard_boundary_enabled', '1');
        $this->phase()->setBoundaryEnabled(false, 'admin:1');
        $this->assertFalse($this->phase()->boundaryEnabled());
    }

    public function test_boundary_disable_barred_while_another_group_serves(): void
    {
        $this->shardRow(1, 1, 10);
        $this->shardRow(2, 1, 10);
        $this->setSwitch('shard_boundary_enabled', '1');
        try {
            $this->phase()->setBoundaryEnabled(false, 'admin:1');
            $this->fail('disable must be barred while group 2 serves');
        } catch (ShardException $e) {
            $this->assertSame('boundary_disable_barred', $e->reason);
        }
        $this->assertTrue($this->phase()->boundaryEnabled());
    }

    public function test_boundary_disable_barred_while_a_move_is_in_flight(): void
    {
        $this->shardRow(1, 1, 10);
        $this->shardRow(2, 0, 10); // not serving: isolates the in-flight guard
        $user = $this->userRow([
            'plan_id' => 3, 'expired_at' => $this->now + 86400,
            'shard_id' => 1, 'shard_kind' => ShardAttributionService::KIND_FORMAL,
        ]);
        ShardMove::forceCreate([
            'user_id' => $user->id, 'from_shard_id' => 1, 'to_shard_id' => 2,
            'state' => ShardMove::STATE_PREPARED, 'prepared_at' => $this->now, 'actor' => 'admin:1',
        ]);
        $this->setSwitch('shard_boundary_enabled', '1');
        try {
            $this->phase()->setBoundaryEnabled(false, 'admin:1');
            $this->fail('disable must be barred with a move in flight');
        } catch (ShardException $e) {
            $this->assertSame('boundary_disable_barred', $e->reason);
            $this->assertStringContainsString('in flight', $e->getMessage());
        }
    }

    // ---------------------------------------------------------------
    // Activation (INV-14 / design 3.6)
    // ---------------------------------------------------------------

    public function test_activation_is_one_way_and_gate_counts_zero_on_clean_state(): void
    {
        $this->shardRow(1, 1, null);
        $svc = app(ShardActivationService::class);
        $this->assertSame(['A' => 0, 'C' => 0, 'F' => 0, 'G' => 0], $svc->illegalAttributionCounts());
        $this->assertFalse($svc->isActivated());

        $svc->markActivated('admin:1');
        $this->assertTrue($this->phase()->isActivated());
        $this->assertSame('activated', $this->phase()->activationState());

        try {
            $svc->markActivated('admin:1');
            $this->fail('second activation must be refused');
        } catch (ShardException $e) {
            $this->assertSame('already_activated', $e->reason);
        }
    }

    public function test_activation_gate_counts_illegal_states(): void
    {
        $this->shardRow(1, 1, null);
        // A: paid plan, no attribution. G: same row is legal kind-wise
        // for A counting only; add a plan-4 user with formal kind for G.
        $this->userRow(['plan_id' => 3, 'expired_at' => $this->now + 86400]);
        $this->userRow(['plan_id' => 4, 'shard_id' => 1, 'shard_kind' => 1]);
        $counts = app(ShardActivationService::class)->illegalAttributionCounts();
        $this->assertSame(1, $counts['A']);
        $this->assertSame(1, $counts['G']);
        $this->assertSame(0, $counts['C'], 'no user may be double-counted into C');
        $this->assertSame(0, $counts['F'], 'no user may be double-counted into F');
    }

    public function test_activate_command_full_sequence(): void
    {
        $this->shardRow(1, 1, null);
        $this->line(101, null, [1]);
        $this->line(102, null, [1]);
        // Compatibility-phase change: a paid user the old code never
        // attributed (kind 0 / NULL) - the catch-up must assign them.
        $user = $this->userRow(['plan_id' => 3, 'expired_at' => $this->now + 86400]);

        $file = tempnam(sys_get_temp_dir(), 'b5-lines-');
        file_put_contents($file, "101\n102\n");

        // Without the writes-paused attestation the command refuses.
        $this->artisan('shard:activate', ['--line-ids-file' => $file, '--actor' => 'admin:1'])
            ->assertExitCode(1);
        $this->assertFalse($this->phase()->isActivated());

        $this->artisan('shard:activate', [
            '--line-ids-file' => $file, '--actor' => 'admin:1', '--confirm-writes-paused' => true,
        ])->assertExitCode(0);

        $phase = $this->phase();
        $this->assertTrue($phase->isActivated());
        $this->assertTrue($phase->autosignEnabled());
        $this->assertTrue($phase->boundaryEnabled());
        $this->assertTrue($phase->moveEnabled());
        $fresh = User::find($user->id);
        $this->assertSame(1, (int) $fresh->shard_id);
        $this->assertSame(ShardAttributionService::KIND_FORMAL, (int) $fresh->shard_kind);

        // One-way: a second run refuses.
        $this->artisan('shard:activate', [
            '--line-ids-file' => $file, '--actor' => 'admin:1', '--confirm-writes-paused' => true,
        ])->assertExitCode(1);
        unlink($file);
    }

    // ---------------------------------------------------------------
    // Contract section 5 stage semantics (spot checks)
    // ---------------------------------------------------------------

    public function test_autosign_off_in_activated_phase_yields_autosign_suspended_exception(): void
    {
        $this->shardRow(1, 1, 10);
        $this->setSwitch('shard_activation_state', 'activated');
        // autosign stays 0 (factory state): a first paid purchase
        // cannot auto-allocate; the open path surfaces the fourth
        // exception reason (design 2.3 as revised, repair-8).
        $user = $this->userRow(['plan_id' => null]);
        $order = \App\Models\Order::forceCreate([
            'user_id' => $user->id, 'plan_id' => 3, 'type' => \App\Models\Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY, 'trade_no' => 'b5sa-autosign',
            'total_amount' => 2900, 'status' => \App\Models\Order::STATUS_PROCESSING,
            'paid_at' => $this->now, 'created_at' => $this->now, 'updated_at' => $this->now,
        ]);
        try {
            app(ShardAttributionService::class)->ensureAttributionForOpen(
                $user, Plan::find(3), $order, $this->now);
            $this->fail('autosign off must refuse the allocation');
        } catch (ShardException $e) {
            $this->assertSame('autosign_suspended', $e->reason);
        }
        // DB-06: the queue-side record must be produced by the real
        // production compensation path — OrderService::open() catching
        // the ShardException and recording it — not by the test calling
        // recordException() itself and reading its own input back.
        $this->assertSame(0, \App\Models\ShardFulfillmentException::where('order_id', $order->id)->count());
        try {
            (new \App\Services\OrderService($order->fresh()))->open();
            $this->fail('open() must surface the autosign refusal');
        } catch (ShardException $e) {
            $this->assertSame('autosign_suspended', $e->reason);
        }
        $row = \App\Models\ShardFulfillmentException::where('order_id', $order->id)->first();
        $this->assertNotNull($row, 'open() compensation must queue the exception');
        $this->assertSame('autosign_suspended', $row->reason);
    }

    public function test_boundary_off_pull_is_the_legacy_cross_group_set(): void
    {
        $this->shardRow(1, 1, 10);
        $this->shardRow(2, 1, 10);
        $this->line(101, 1, [1]);
        $this->line(201, 2, [1]);
        $user = $this->userRow([
            'plan_id' => 3, 'expired_at' => $this->now + 86400,
            'shard_id' => 1, 'shard_kind' => ShardAttributionService::KIND_FORMAL,
        ]);
        $ids = array_map(fn ($s) => (int) $s['id'], ServerService::getAvailableServers($user));
        sort($ids);
        $this->assertSame([101, 201], $ids);
    }

    public function test_move_off_refuses_initiation_but_not_verification(): void
    {
        $this->shardRow(1, 1, 10);
        $this->shardRow(2, 1, 10);
        $this->line(101, 1, [1]);
        $this->line(201, 2, [1]);
        $user = $this->userRow([
            'plan_id' => 3, 'expired_at' => $this->now + 86400,
            'shard_id' => 1, 'shard_kind' => ShardAttributionService::KIND_FORMAL,
        ]);
        // move switch is 0 by default: initiation refuses.
        try {
            app(\App\Services\Shard\ShardMoveService::class)->initiate((int) $user->id, 2, 'admin:1');
            $this->fail('initiation must refuse while the switch is off');
        } catch (ShardException $e) {
            $this->assertSame('move_disabled', $e->reason);
        }
        // An in-flight committed move still verifies (5.4).
        $move = ShardMove::forceCreate([
            'user_id' => $user->id, 'from_shard_id' => 1, 'to_shard_id' => 2,
            'state' => ShardMove::STATE_COMMITTED, 'prepared_at' => $this->now,
            'committed_at' => $this->now, 'actor' => 'admin:1',
        ]);
        DB::table('v2_user')->where('id', $user->id)->update(['shard_id' => 2]);
        $this->setSwitch('shard_boundary_enabled', '1');
        $r = app(\App\Services\Shard\ShardMoveExecutor::class)
            ->verifyConvergence((int) $move->id, $this->now);
        $this->assertSame('target_set', $r['checks']['pull']);
    }
}

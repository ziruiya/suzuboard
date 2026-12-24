<?php

namespace Tests\Feature\Shard;

use App\Models\Order;
use App\Models\Plan;
use App\Models\ServerMachine;
use App\Models\ShardFulfillmentException;
use App\Models\User;
use App\Services\Shard\ShardAttributionService;
use App\Services\Shard\ShardCapacityCalibrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Shard B5: F27 capacity calibration (recommendation formula, apply
 * discipline, F-B2-03 controlled clear) and the F-B4-01 refund-close
 * note persistence.
 */
class ShardB5CapacityNoteTest extends TestCase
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
            'id' => 3, 'group_id' => 1, 'name' => 'b5-personal',
            'prices' => [Plan::PERIOD_MONTHLY => 29],
            'transfer_enable' => 200, 'show' => 1, 'sort' => 0, 'renew' => 1, 'sell' => 1,
            'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY, 'capacity_limit' => null,
        ]);
        DB::table('v2_server_group')->insert([
            ['id' => 1, 'name' => '基础', 'created_at' => $this->now, 'updated_at' => $this->now],
        ]);
    }

    private function shardRow(int $id, int $status = 1, ?int $capacity = null): void
    {
        DB::table('v2_server_shard')->where('id', $id)->delete();
        DB::table('v2_server_shard')->insert([
            'id' => $id, 'name' => '组别 ' . $id, 'code' => 'g' . $id,
            'status' => $status, 'capacity' => $capacity,
            'subscribe_hosts' => json_encode(['s' . $id . '.example.invalid']),
            'remark' => 'b5 test', 'created_at' => $this->now, 'updated_at' => $this->now,
        ]);
    }

    private function machineRow(int $id, ?int $shardId): void
    {
        ServerMachine::forceCreate([
            'id' => $id, 'name' => 'b5-m-' . $id, 'role' => 'landing',
            'is_active' => 1, 'shard_id' => $shardId, 'carries_enterprise' => 0,
            'token' => Str::random(32),
        ]);
    }

    private function userRow(array $attrs = []): User
    {
        return User::forceCreate($attrs + [
            'email' => 'b5cn-' . Str::uuid() . '@example.invalid',
            'password' => bcrypt('password'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0, 'transfer_enable' => 0, 'banned' => 0,
            'plan_id' => null, 'group_id' => 1, 'expired_at' => 0,
            'shard_id' => null, 'shard_kind' => 0,
        ]);
    }

    // ---------------------------------------------------------------
    // Calibration (F27)
    // ---------------------------------------------------------------

    public function test_recommendation_scales_with_the_f27_baseline(): void
    {
        $cal = app(ShardCapacityCalibrator::class);

        $this->shardRow(2, 0, null);
        for ($i = 1; $i <= 9; $i++) {
            $this->machineRow(100 + $i, 2);
        }
        $basis = $cal->recommend(2, $this->now);
        $this->assertSame(9, $basis['machines']);
        $this->assertSame(134, $basis['recommended_capacity']);

        $this->shardRow(3, 0, null);
        $this->machineRow(201, 3);
        $this->machineRow(202, 3);
        $basis = $cal->recommend(3, $this->now);
        $this->assertSame(29, $basis['recommended_capacity']); // floor(134*2/9)

        $this->shardRow(4, 0, null);
        $basis = $cal->recommend(4, $this->now);
        $this->assertSame(0, $basis['recommended_capacity']);
    }

    public function test_apply_writes_through_the_coordination_entry(): void
    {
        $this->shardRow(2, 0, null);
        for ($i = 1; $i <= 9; $i++) {
            $this->machineRow(100 + $i, 2);
        }
        $basis = app(ShardCapacityCalibrator::class)->apply(2, null, 'admin:1');
        $this->assertSame(134, $basis['applied_capacity']);
        $this->assertSame(134, (int) DB::table('v2_server_shard')->where('id', 2)->value('capacity'));
    }

    public function test_apply_below_occupancy_needs_the_force_flag(): void
    {
        $this->shardRow(1, 1, 10);
        $this->userRow([
            'plan_id' => 3, 'expired_at' => $this->now + 86400,
            'shard_id' => 1, 'shard_kind' => ShardAttributionService::KIND_FORMAL,
        ]);
        $cal = app(ShardCapacityCalibrator::class);
        try {
            $cal->apply(1, 0, 'admin:1');
            $this->fail('applying below occupancy must require force');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('below current occupancy', $e->getMessage());
        }
        $basis = $cal->apply(1, 0, 'admin:1', true);
        $this->assertTrue($basis['forced_below_occupancy']);
        $this->assertSame(0, (int) DB::table('v2_server_shard')->where('id', 1)->value('capacity'));
    }

    public function test_clearing_a_serving_shards_capacity_is_controlled(): void
    {
        $this->shardRow(1, 1, 10);
        $svc = app(ShardAttributionService::class);
        try {
            $svc->setShardCapacity(1, null, 'admin:1');
            $this->fail('plain clear of a serving shard must be refused (F-B2-03)');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('controlled operation', $e->getMessage());
        }
        $this->assertSame(10, (int) DB::table('v2_server_shard')->where('id', 1)->value('capacity'));

        $svc->setShardCapacity(1, null, 'admin:1', true);
        $this->assertNull(DB::table('v2_server_shard')->where('id', 1)->value('capacity'));

        // A non-serving shard clears without the opt-in.
        $this->shardRow(2, 0, 7);
        $svc->setShardCapacity(2, null, 'admin:1');
        $this->assertNull(DB::table('v2_server_shard')->where('id', 2)->value('capacity'));
    }

    public function test_calibrate_command_reports_and_applies(): void
    {
        $this->shardRow(2, 0, null);
        for ($i = 1; $i <= 9; $i++) {
            $this->machineRow(100 + $i, 2);
        }
        $this->artisan('shard:calibrate-capacity', ['shard' => 2])
            ->expectsOutputToContain('recommended_capacity')
            ->expectsOutputToContain('134')
            ->expectsOutputToContain('report only')
            ->assertExitCode(0);
        $this->assertNull(DB::table('v2_server_shard')->where('id', 2)->value('capacity'));
        $this->artisan('shard:calibrate-capacity', ['shard' => 2, '--apply' => true, '--actor' => 'admin:1'])
            ->assertExitCode(0);
        $this->assertSame(134, (int) DB::table('v2_server_shard')->where('id', 2)->value('capacity'));
    }

    // ---------------------------------------------------------------
    // F-B4-01: refund-close note persistence
    // ---------------------------------------------------------------

    private function openException(User $user): array
    {
        $order = Order::forceCreate([
            'user_id' => $user->id, 'plan_id' => 3, 'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY, 'trade_no' => 'b5cn-' . Str::random(8),
            'total_amount' => 2900, 'status' => Order::STATUS_PROCESSING,
            'paid_at' => $this->now, 'created_at' => $this->now, 'updated_at' => $this->now,
        ]);
        $id = DB::table('v2_shard_fulfillment_exception')->insertGetId([
            'order_id' => $order->id, 'user_id' => $user->id, 'reason' => 'no_candidate',
            'state' => 'open', 'handler' => null, 'created_at' => $this->now, 'resolved_at' => null,
        ]);
        return [$order, (int) $id];
    }

    public function test_refund_close_persists_the_note_on_the_row(): void
    {
        $user = $this->userRow(['plan_id' => 3, 'expired_at' => $this->now + 86400]);
        [, $exceptionId] = $this->openException($user);

        $row = app(ShardAttributionService::class)
            ->markExceptionRefunded($exceptionId, 'admin:1', 'manual refund TEST-0001');
        $this->assertSame(ShardFulfillmentException::STATE_REFUNDED, $row->state);
        $fresh = ShardFulfillmentException::find($exceptionId);
        $this->assertSame('manual refund TEST-0001', $fresh->resolution_note);
    }

    public function test_refund_close_api_requires_note_and_reads_it_back(): void
    {
        $this->shardRow(1, 1, 10);
        $user = $this->userRow([
            'plan_id' => 3, 'expired_at' => $this->now + 86400,
            'shard_id' => 1, 'shard_kind' => ShardAttributionService::KIND_FORMAL,
        ]);
        [, $exceptionId] = $this->openException($user);
        $admin = $this->userRow(['is_admin' => 1, 'email' => 'b5cn-admin@example.invalid']);
        Sanctum::actingAs($admin);
        $base = dirname(route('suzu.shard.list', absolute: false));

        $r = $this->postJson($base . '/exceptions/' . $exceptionId . '/refund-close', []);
        $r->assertStatus(422);
        $this->assertSame('open', ShardFulfillmentException::find($exceptionId)->state);

        $r = $this->postJson($base . '/exceptions/' . $exceptionId . '/refund-close',
            ['note' => 'offline transfer TEST-0002']);
        $r->assertOk()
            ->assertJsonPath('data.refund_note', 'offline transfer TEST-0002')
            ->assertJsonPath('data.exception.resolution_note', 'offline transfer TEST-0002')
            ->assertJsonPath('data.exception.state', 'refunded');
        $this->assertSame('offline transfer TEST-0002',
            ShardFulfillmentException::find($exceptionId)->resolution_note);
    }
}

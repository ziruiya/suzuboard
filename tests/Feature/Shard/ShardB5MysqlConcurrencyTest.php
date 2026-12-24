<?php

namespace Tests\Feature\Shard;

use App\Models\Order;
use App\Models\Plan;
use App\Models\ShardMove;
use App\Models\User;
use App\Services\Shard\ShardMoveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Shard B5 — real-concurrency verification of the move executor on
 * MySQL (C02 in its complete form + C15 discipline), against a
 * throwaway replica database. Formal entry point:
 *
 *   SHARD_B5_MYSQL_CONCURRENCY=1 DB_CONNECTION=mysql DB_HOST=127.0.0.1 \
 *   DB_PORT=<port> DB_DATABASE=<test_db_name> DB_USERNAME=... DB_PASSWORD=<redacted> \
 *   APP_ENV=testing php vendor/bin/phpunit --no-configuration \
 *   --bootstrap vendor/autoload.php \
 *   tests/Feature/Shard/ShardB5MysqlConcurrencyTest.php
 *
 * (The password travels via the process environment only.)
 *
 * DB-09 gate: in the default suite this file is skipped with an
 * explicit reason (DatabaseIsolation::requireMysqlVersion); in CI /
 * dedicated runs (ci/run-dedicated-concurrency.sh, MySQL 5.7 suite)
 * the gate is a hard failure when the environment is not provisioned,
 * so a green dedicated run is proof these cases executed.
 */
class ShardB5MysqlConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUpTraits()
    {
        \Tests\DatabaseIsolation::requireMysql('SHARD_B5_MYSQL_CONCURRENCY');
        return parent::setUpTraits();
    }

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
        $this->resetWorld();
    }

    // ---------------------------------------------------------------
    // C02: only the move enforces target capacity.
    // ---------------------------------------------------------------

    public function test_move_commit_races_purchase_ignoring_capacity(): void
    {
        $this->calibratedShard(1, 0);
        $this->calibratedShard(2, 1);
        $mover = $this->formalUser(1);
        $move = app(ShardMoveService::class)->initiate((int) $mover->id, 2, 'race-setup');
        $buyer = $this->trialUser();
        $order = $this->processingOrder($buyer, 3);
        DB::commit();

        [$commit, $open] = $this->race([
            ['commit', ['move_id' => $move->id]],
            ['open', ['user_id' => $buyer->id, 'plan_id' => 3, 'order_id' => $order->id]],
        ]);

        $this->assertSame('success', $commit['outcome'], json_encode($commit));
        $this->assertSame('success', $open['outcome'], json_encode($open));
        $buyerRow = DB::table('v2_user')->find($buyer->id);
        $this->assertSame(1, (int) $buyerRow->shard_kind);

        // Move first: the buyer picks empty shard 1 despite capacity zero.
        // Purchase first: the buyer picks shard 2 and the move must fail.
        $moved = (int) $buyerRow->shard_id === 1;
        $this->assertSame($moved ? 1 : 2, (int) $buyerRow->shard_id);
        $this->assertSame($moved ? ShardMove::STATE_COMMITTED : ShardMove::STATE_FAILED, $commit['state']);
        if (!$moved) {
            $this->assertStringContainsString('no_candidate', (string) $move->fresh()->failure_reason);
        }
        $this->assertSame($moved ? 2 : 1, (int) DB::table('v2_user')->find($mover->id)->shard_id);
        $this->assertSame($moved ? 1 : 0, DB::table('v2_user_shard_log')
            ->where('user_id', $mover->id)->where('reason', 'admin_move')->count());
        $metrics = app(\App\Services\Shard\ShardAttributionService::class)->shardMetrics(2, time());
        $this->assertSame(1, $metrics['occupancy']);
    }

    public function test_commit_races_withdraw_exactly_one_wins(): void
    {
        $this->calibratedShard(1, 10);
        $this->calibratedShard(2, 10);
        $mover = $this->formalUser(1);
        $move = app(ShardMoveService::class)->initiate((int) $mover->id, 2, 'race-setup');
        DB::commit();

        [$commit, $withdraw] = $this->race([
            ['commit', ['move_id' => $move->id]],
            ['withdraw', ['move_id' => $move->id]],
        ]);

        $final = ShardMove::find($move->id);
        $userShard = (int) DB::table('v2_user')->find($mover->id)->shard_id;
        if ($final->state === ShardMove::STATE_COMMITTED) {
            $this->assertSame('success', $commit['outcome'], json_encode($commit));
            $this->assertNotSame('success', $withdraw['outcome'],
                'exactly one winner: the losing withdraw must not report success: ' . json_encode($withdraw));
            $this->assertSame(2, $userShard, 'committed means the attribution moved');
        } else {
            $this->assertSame(ShardMove::STATE_FAILED, $final->state);
            $this->assertSame('success', $withdraw['outcome'], json_encode($withdraw));
            $this->assertNotSame('success', $commit['outcome'],
                'exactly one winner: the losing commit must not report success: ' . json_encode($commit));
            $this->assertSame(1, $userShard, 'withdrawn means the attribution never moved');
        }
        $this->assertSame(
            $final->state === ShardMove::STATE_COMMITTED ? 1 : 0,
            DB::table('v2_user_shard_log')->where('user_id', $mover->id)
                ->where('reason', 'admin_move')->count(),
            'the audit count matches the process outcome exactly');
    }

    public function test_commit_races_target_exit_only_transition(): void
    {
        $this->calibratedShard(1, 10);
        $this->calibratedShard(2, 10);
        $mover = $this->formalUser(1);
        $move = app(ShardMoveService::class)->initiate((int) $mover->id, 2, 'race-setup');
        DB::commit();

        [$commit, $status] = $this->race([
            ['commit', ['move_id' => $move->id]],
            ['status', ['shard_id' => 2, 'to' => 2]],
        ]);

        $this->assertSame('success', $status['outcome'], json_encode($status));
        $final = ShardMove::find($move->id);
        $userShard = (int) DB::table('v2_user')->find($mover->id)->shard_id;
        if ($final->state === ShardMove::STATE_COMMITTED) {
            // Commit won the lock order: the user landed, then the
            // group went exit-only (legal: existing subscribers keep
            // service, design 3.5).
            $this->assertSame(2, $userShard);
        } else {
            // The transition won: commit refused and failed the move.
            $this->assertSame(ShardMove::STATE_FAILED, $final->state);
            $this->assertStringContainsString('commit_refused', (string) $final->failure_reason);
            $this->assertSame(1, $userShard);
        }
    }

    // ---------------------------------------------------------------
    // Process plumbing (proc_open + barrier, same form as B2/C15)
    // ---------------------------------------------------------------

    private function race(array $ops): array
    {
        $dir = $this->raceDir();
        $results = [];
        $procs = [];
        foreach ($ops as $i => [$op, $params]) {
            $results[$i] = $dir . '/result-' . $i . '.json';
            $procs[$i] = $this->spawn($results[$i], $op, $params, $dir . '/barrier');
        }
        file_put_contents($dir . '/barrier', 'go');
        foreach ($procs as $proc) {
            $this->reap($proc);
        }
        $out = [];
        foreach ($results as $i => $file) {
            $this->assertFileExists($file, "worker {$i} wrote a result");
            $out[$i] = json_decode((string) file_get_contents($file), true);
        }
        $this->cleanupDir($dir);
        return $out;
    }

    private function spawn(string $resultFile, string $op, array $params, string $barrier)
    {
        $fixture = __DIR__ . '/fixtures/move_race.php';
        $env = '';
        foreach (['APP_ENV', 'DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE',
                     'DB_USERNAME', 'DB_PASSWORD', 'SHARD_B5_MYSQL_CONCURRENCY'] as $key) {
            $value = getenv($key);
            if ($value !== false) {
                $env .= $key . '=' . escapeshellarg($value) . ' ';
            }
        }
        $command = $env . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture)
            . ' ' . escapeshellarg($barrier)
            . ' ' . escapeshellarg($op)
            . ' ' . escapeshellarg((string) json_encode($params))
            . ' ' . escapeshellarg($resultFile);
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($command, $descriptors, $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($proc, 'worker spawned');
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        return $proc;
    }

    private function reap($proc): void
    {
        $deadline = microtime(true) + 60;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                $exit = (int) $status['exitcode'];
                proc_close($proc);
                $this->assertSame(0, $exit, 'race worker must exit cleanly');
                return;
            }
            usleep(50000);
        }
        // Never block in proc_close on a wedged worker: force-terminate
        // and fail loudly so the race evidence is not lost to a CI hang.
        proc_terminate($proc, 9);
        proc_close($proc);
        $this->fail('race worker did not exit within 60s and was force-terminated');
    }

    private function raceDir(): string
    {
        $dir = sys_get_temp_dir() . '/shard-b5-race-' . Str::random(10);
        mkdir($dir, 0700, true);
        return $dir;
    }

    private function cleanupDir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($dir);
    }

    // ---------------------------------------------------------------
    // World fixtures (throwaway replica DB; reset per test)
    // ---------------------------------------------------------------

    private function resetWorld(): void
    {
        foreach (['v2_user_shard_log', 'v2_shard_fulfillment_exception', 'v2_shard_move',
                     'v2_order', 'v2_user', 'v2_server'] as $table) {
            DB::table($table)->delete();
        }
        DB::table('v2_server_shard')->where('id', '>', 1)->delete();
        DB::table('v2_server_shard')->where('id', 1)
            ->update(['status' => 1, 'capacity' => null]);
        foreach (['shard_activation_state' => 'activated', 'shard_autosign_enabled' => '1',
                     'shard_boundary_enabled' => '1', 'shard_move_enabled' => '1'] as $k => $v) {
            DB::table('v2_settings')->where('name', $k)->update(['value' => $v]);
        }
        foreach ([3 => 1, 5 => 2, 4 => 1] as $id => $group) {
            Plan::forceCreate([
                'id' => $id, 'group_id' => $group, 'transfer_enable' => 200,
                'name' => 'b5-race-plan-' . $id, 'show' => 1, 'sort' => 0,
                'renew' => 1, 'sell' => 1,
                'prices' => [Plan::PERIOD_MONTHLY => 29],
                'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
                'capacity_limit' => null,
            ]);
        }
    }

    private function calibratedShard(int $id, int $capacity): void
    {
        if ($id === 1) {
            DB::table('v2_server_shard')->where('id', 1)
                ->update(['status' => 1, 'capacity' => $capacity]);
        } else {
            DB::table('v2_server_shard')->insert([
                'id' => $id, 'name' => '组别 ' . $id, 'code' => 'g' . $id,
                'status' => 1, 'capacity' => $capacity, 'subscribe_hosts' => null,
                'remark' => 'b5 race', 'created_at' => time(), 'updated_at' => time(),
            ]);
        }
        static $seq = 4000;
        $seq++;
        DB::table('v2_server')->insert([
            'id' => $seq, 'type' => 'vless', 'name' => 'b5-race-' . $seq,
            'host' => 'example.invalid', 'port' => '443', 'server_port' => 443,
            'group_ids' => json_encode(['1']),
            'rate' => 1, 'show' => 1, 'enabled' => 1, 'machine_id' => null,
            'shard_id' => $id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function formalUser(int $shardId): User
    {
        return User::forceCreate([
            'email' => 'b5race-' . Str::uuid() . '@example.invalid',
            'password' => bcrypt('password'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0, 'transfer_enable' => 0, 'banned' => 0,
            'plan_id' => 3, 'group_id' => 1, 'expired_at' => time() + 86400,
            'shard_id' => $shardId, 'shard_kind' => 1,
        ]);
    }

    private function trialUser(): User
    {
        return User::forceCreate([
            'email' => 'b5race-' . Str::uuid() . '@example.invalid',
            'password' => bcrypt('password'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0, 'transfer_enable' => 0, 'banned' => 0,
            'plan_id' => 4, 'group_id' => 1, 'expired_at' => time() + 7200,
            'shard_id' => 1, 'shard_kind' => 2,
        ]);
    }

    private function processingOrder(User $user, int $planId): Order
    {
        return Order::forceCreate([
            'user_id' => $user->id, 'plan_id' => $planId,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'b5race' . Str::random(12),
            'total_amount' => 2900, 'status' => Order::STATUS_PROCESSING,
            'paid_at' => time(), 'created_at' => time(), 'updated_at' => time(),
        ]);
    }
}

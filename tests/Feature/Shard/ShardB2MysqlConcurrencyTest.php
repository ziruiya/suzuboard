<?php

namespace Tests\Feature\Shard;

use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Shard B2 — C15 real-concurrency verification on MySQL.
 *
 * Formal entry point (coordinator-run, throwaway replica database;
 * the password travels via the process environment only, never the
 * command line of THIS file's invocations — see BUILD-RECORD):
 *
 *   SHARD_B2_MYSQL_CONCURRENCY=1 DB_CONNECTION=mysql DB_HOST=127.0.0.1 \
 *   DB_PORT=<port> DB_DATABASE=<test_db_name> DB_USERNAME=... DB_PASSWORD=... \
 *   APP_ENV=testing php vendor/bin/phpunit --no-configuration \
 *   --bootstrap vendor/autoload.php \
 *   tests/Feature/Shard/ShardB2MysqlConcurrencyTest.php
 *
 * Five C15 elements: same MySQL major version and REPEATABLE-READ
 * isolation as production, independent processes/sessions, reproducible barrier
 * synchronisation, per-transaction final-state assertions, and
 * lock-timeout failure + recovery.
 *
 * DB-09 gate: in the default suite this file is skipped with an
 * explicit reason (DatabaseIsolation::requireMysqlVersion); in CI /
 * dedicated runs (ci/run-dedicated-concurrency.sh, MySQL 5.7 suite)
 * the gate is a hard failure when the environment is not provisioned,
 * so a green dedicated run is proof these cases executed.
 */
class ShardB2MysqlConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUpTraits()
    {
        \Tests\DatabaseIsolation::requireMysql('SHARD_B2_MYSQL_CONCURRENCY');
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
    // C15 cases
    // ---------------------------------------------------------------

    public function test_two_buyers_both_succeed_despite_capacity_one(): void
    {
        $this->calibratedShard(2, 1);
        $a = $this->trialUser();
        $b = $this->trialUser();
        $orderA = $this->processingOrder($a, 3);
        $orderB = $this->processingOrder($b, 3);
        DB::commit();

        [$resA, $resB] = $this->race([
            ['open', ['user_id' => $a->id, 'plan_id' => 3, 'order_id' => $orderA->id]],
            ['open', ['user_id' => $b->id, 'plan_id' => 3, 'order_id' => $orderB->id]],
        ]);

        foreach ([$resA, $resB] as $result) {
            $this->assertSame('success', $result['outcome'], json_encode($result));
        }
        $this->assertSame(2, DB::table('v2_user')->whereIn('id', [$a->id, $b->id])
            ->where('shard_id', 2)->where('shard_kind', 1)->count());
        $this->assertSame(2, DB::table('v2_user_shard_log')->where('reason', 'auto_assign')
            ->whereIn('user_id', [$a->id, $b->id])->distinct()->count('user_id'));
    }

    public function test_same_user_two_orders_converge_to_a_single_attribution(): void
    {
        $this->calibratedShard(2, 10);
        $u = $this->trialUser();
        $orderA = $this->processingOrder($u, 3);
        $orderB = $this->processingOrder($u, 3);
        DB::commit();

        [$resA, $resB] = $this->race([
            ['open', ['user_id' => $u->id, 'plan_id' => 3, 'order_id' => $orderA->id]],
            ['open', ['user_id' => $u->id, 'plan_id' => 3, 'order_id' => $orderB->id]],
        ]);

        $this->assertSame(['success', 'success'],
            collect([$resA, $resB])->pluck('outcome')->sort()->values()->all());
        $created = collect([$resA, $resB])->where('created', true)->count();
        $this->assertSame(1, $created, 'exactly one of the two opens creates the attribution');
        $this->assertSame(1, DB::table('v2_user_shard_log')
            ->where('user_id', $u->id)->where('reason', 'auto_assign')->count(),
            'C14 unique index + service convergence: one audit row');
        $row = DB::table('v2_user')->find($u->id);
        $this->assertSame(2, (int) $row->shard_id);
        $this->assertSame(1, (int) $row->shard_kind);
    }

    public function test_allocation_racing_disable_never_lands_on_a_disabled_shard(): void
    {
        $this->calibratedShard(2, 10);
        $u = $this->trialUser();
        $order = $this->processingOrder($u, 3);
        DB::commit();

        [$resOpen, $resStatus] = $this->race([
            ['open', ['user_id' => $u->id, 'plan_id' => 3, 'order_id' => $order->id]],
            ['status', ['shard_id' => 2, 'to' => 3]],
        ]);

        $userRow = DB::table('v2_user')->find($u->id);
        $shardRow = DB::table('v2_server_shard')->find(2);
        $this->assertFalse(
            (int) $userRow->shard_id === 2 && (int) $shardRow->status === 3,
            'invariant: never attributed to a disabled shard'
        );
        $openWon = $resOpen['outcome'] === 'success';
        $statusWon = $resStatus['outcome'] === 'success';
        $this->assertTrue($openWon xor $statusWon,
            'exactly one side wins: ' . json_encode([$resOpen, $resStatus]));
        if ($statusWon) {
            $this->assertSame('shard_exception', $resOpen['outcome']);
            $this->assertSame(2, (int) $userRow->shard_kind, 'loser keeps trial attribution');
        } else {
            $this->assertSame('domain_exception', $resStatus['outcome']);
            $this->assertSame(1, (int) $userRow->shard_kind);
        }
    }

    public function test_repair_racing_open_writes_attribution_exactly_once(): void
    {
        $this->calibratedShard(2, 10);
        $u = $this->unassignedUser();
        $order = $this->processingOrder($u, 3);
        DB::commit();

        [$resRepair, $resOpen] = $this->race([
            ['repair', ['user_id' => $u->id]],
            ['open', ['user_id' => $u->id, 'plan_id' => 3, 'order_id' => $order->id]],
        ]);

        $this->assertSame('success', $resRepair['outcome'], json_encode($resRepair));
        $this->assertSame('success', $resOpen['outcome'], json_encode($resOpen));
        $this->assertSame(1, DB::table('v2_user_shard_log')->where('user_id', $u->id)->count(),
            'repair and open converge: exactly one attribution write');
        $row = DB::table('v2_user')->find($u->id);
        $this->assertSame(2, (int) $row->shard_id);
        $this->assertSame(1, (int) $row->shard_kind);
    }

    public function test_lock_wait_timeout_fails_clean_and_retry_recovers(): void
    {
        $this->calibratedShard(2, 10);
        $u = $this->trialUser();
        $order = $this->processingOrder($u, 3);
        DB::commit();

        $dir = $this->raceDir();
        $ready = $dir . '/ready';
        $holder = $this->spawn($dir . '/hold.json', 'hold_user', [
            'user_id' => $u->id, 'hold_seconds' => 4, 'ready_file' => $ready,
        ], $dir . '/barrier');
        file_put_contents($dir . '/barrier', 'go');
        $deadline = microtime(true) + 10;
        while (!file_exists($ready) && microtime(true) < $deadline) {
            usleep(20000);
        }
        $this->assertFileExists($ready, 'holder acquired the user row lock');

        $resTimeout = $this->runOne('open_timeout', [
            'user_id' => $u->id, 'plan_id' => 3, 'order_id' => $order->id, 'lock_wait' => 2,
        ], $dir);
        $this->assertSame('lock_timeout', $resTimeout['outcome'],
            'contending open fails clean on lock wait timeout: ' . json_encode($resTimeout));
        $this->assertSame(1205, $resTimeout['driver_code'] ?? null,
            'the lock_timeout classification is backed by the MySQL driver code (1205), '
            . 'not only by the fixture matching the exception message text');
        $this->assertSame(2, (int) DB::table('v2_user')->find($u->id)->shard_kind,
            'the timed-out attempt wrote nothing');

        $this->assertWorkerClean($this->reap($holder), 'lock holder');
        $resRetry = $this->runOne('open', [
            'user_id' => $u->id, 'plan_id' => 3, 'order_id' => $order->id,
        ], $dir);
        $this->assertSame('success', $resRetry['outcome'], 'retry after release recovers');
        $this->assertSame(1, DB::table('v2_user_shard_log')
            ->where('user_id', $u->id)->where('reason', 'auto_assign')->count());
        $this->cleanupDir($dir);
    }

    // ---------------------------------------------------------------
    // Process plumbing (proc_open + barrier, per Machine race tests)
    // ---------------------------------------------------------------

    private function race(array $ops): array
    {
        $dir = $this->raceDir();
        $procs = [];
        $results = [];
        foreach ($ops as $i => [$op, $params]) {
            $results[$i] = $dir . "/r{$i}.json";
            $procs[$i] = $this->spawn($results[$i], $op, $params, $dir . '/barrier');
        }
        file_put_contents($dir . '/barrier', 'go');
        foreach ($procs as $i => $proc) {
            $this->assertWorkerClean($this->reap($proc), "race worker {$i}");
            $this->assertFileExists($results[$i], "worker {$i} produced a result");
            $out[$i] = json_decode((string) file_get_contents($results[$i]), true);
            $this->assertKnownOutcome($out[$i], "race worker {$i}");
        }
        $this->cleanupDir($dir);
        return $out;
    }

    private function runOne(string $op, array $params, string $dir): array
    {
        $result = $dir . '/single-' . Str::random(6) . '.json';
        $proc = $this->spawn($result, $op, $params, $dir . '/barrier');
        $this->assertWorkerClean($this->reap($proc), "worker {$op}");
        $this->assertFileExists($result);
        $decoded = json_decode((string) file_get_contents($result), true);
        $this->assertKnownOutcome($decoded, "worker {$op}");
        return $decoded;
    }

    private function spawn(string $resultFile, string $op, array $params, string $barrier)
    {
        $fixture = __DIR__ . '/fixtures/attribution_race.php';
        $env = '';
        foreach (['APP_ENV', 'DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE',
                     'DB_USERNAME', 'DB_PASSWORD', 'SHARD_B2_MYSQL_CONCURRENCY'] as $key) {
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
        // Only stdin is closed up front: stdout/stderr stay open so a
        // worker's diagnostics survive until reap() has drained them.
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        return ['proc' => $proc, 'pipes' => $pipes];
    }

    /**
     * Wait for a worker with a HARD deadline: a worker still running
     * at the deadline is terminated, never waited on indefinitely.
     *
     * @return array{exit: int, stderr: string, timed_out: bool}
     */
    private function reap(array $worker): array
    {
        $proc = $worker['proc'];
        $stderr = '';
        $exit = -1;
        $timedOut = false;
        $deadline = microtime(true) + 60;
        while (true) {
            $stderr .= (string) stream_get_contents($worker['pipes'][2]);
            $status = proc_get_status($proc);
            if (!$status['running']) {
                $exit = (int) $status['exitcode'];
                break;
            }
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                proc_terminate($proc, 9);
                $exit = (int) proc_get_status($proc)['exitcode'];
                break;
            }
            usleep(50000);
        }
        $stderr .= (string) stream_get_contents($worker['pipes'][2]);
        fclose($worker['pipes'][1]);
        fclose($worker['pipes'][2]);
        proc_close($proc);
        return ['exit' => $exit, 'stderr' => $stderr, 'timed_out' => $timedOut];
    }

    private function assertWorkerClean(array $reaped, string $context): void
    {
        $this->assertFalse($reaped['timed_out'], $context . ': worker exceeded the 60s deadline and was terminated');
        $this->assertSame(0, $reaped['exit'],
            $context . ': worker must exit cleanly; stderr: ' . $reaped['stderr']);
    }

    private function assertKnownOutcome(array $result, string $context): void
    {
        $this->assertContains($result['outcome'] ?? null,
            ['success', 'shard_exception', 'domain_exception', 'lock_timeout'],
            $context . ': outcome must come from the closed vocabulary '
            . '(error/query_error classifications are failures, not outcomes): '
            . json_encode($result));
    }

    private function raceDir(): string
    {
        $dir = sys_get_temp_dir() . '/shard-b2-race-' . Str::random(10);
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
        DB::table('v2_settings')->where('name', 'shard_activation_state')->update(['value' => 'activated']);
        DB::table('v2_settings')->where('name', 'shard_autosign_enabled')->update(['value' => '1']);
        foreach ([3 => 1, 5 => 2, 4 => 1] as $id => $group) {
            Plan::forceCreate([
                'id' => $id, 'group_id' => $group, 'transfer_enable' => 200,
                'name' => 'b2-race-plan-' . $id, 'show' => 1, 'sort' => 0,
                'renew' => 1, 'sell' => 1,
                'prices' => [Plan::PERIOD_MONTHLY => 29],
                'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
                'capacity_limit' => null,
            ]);
        }
    }

    private function calibratedShard(int $id, int $capacity): void
    {
        DB::table('v2_server_shard')->insert([
            'id' => $id, 'name' => '组别 ' . $id, 'code' => 'g' . $id,
            'status' => 1, 'capacity' => $capacity, 'subscribe_hosts' => null,
            'remark' => 'b2 race', 'created_at' => time(), 'updated_at' => time(),
        ]);
        static $seq = 3000;
        foreach ([[1, 2], [2]] as $groups) {
            $seq++;
            DB::table('v2_server')->insert([
                'id' => $seq, 'type' => 'vless', 'name' => 'b2-race-' . $seq,
                'host' => 'example.invalid', 'port' => '443', 'server_port' => 443,
                'group_ids' => json_encode(array_map('strval', $groups)),
                'rate' => 1, 'show' => 1, 'enabled' => 1, 'machine_id' => null,
                'shard_id' => $id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function trialUser(): User
    {
        return User::forceCreate([
            'email' => 'b2race-' . Str::uuid() . '@example.invalid',
            'password' => bcrypt('password'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 0, 'transfer_enable' => 1, 'banned' => 0,
            'plan_id' => 4, 'group_id' => 1,
            'expired_at' => time() + 7200,
            'shard_id' => 1, 'shard_kind' => 2,
        ]);
    }

    private function unassignedUser(): User
    {
        $u = $this->trialUser();
        $u->forceFill(['plan_id' => 3, 'shard_id' => null, 'shard_kind' => 0])->save();
        return $u->fresh();
    }

    private function processingOrder(User $user, int $planId): Order
    {
        return Order::forceCreate([
            'user_id' => $user->id,
            'plan_id' => $planId,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => 'b2race' . Str::random(14),
            'total_amount' => 2900,
            'status' => Order::STATUS_PROCESSING,
            'type' => Order::TYPE_NEW_PURCHASE,
            'paid_at' => time(),
        ]);
    }
}

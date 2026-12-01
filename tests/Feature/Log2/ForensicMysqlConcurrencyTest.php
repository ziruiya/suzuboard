<?php

namespace Tests\Feature\Log2;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Formal MySQL entry point:
 * LOG2_MYSQL_CONCURRENCY=1 DB_CONNECTION=mysql DB_HOST=... DB_DATABASE=... DB_USERNAME=... DB_PASSWORD=... \
 * vendor/bin/phpunit --filter ForensicMysqlConcurrencyTest
 */
class ForensicMysqlConcurrencyTest extends TestCase
{
    public function test_mysql_concurrent_drain_and_retention_keep_pending_count_exact(): void
    {
        if (getenv('LOG2_MYSQL_CONCURRENCY') !== '1') {
            $this->markTestSkipped('Set LOG2_MYSQL_CONCURRENCY=1 with a configured MySQL test connection.');
        }
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('The MySQL test connection is not configured.');
        }
        $version = (string) DB::selectOne('SELECT VERSION() AS version')->version;
        if (!str_starts_with($version, '5.7.')) {
            $this->markTestSkipped("MySQL 5.7 is required; got $version.");
        }

        $now = CarbonImmutable::now('UTC');
        $start = $now->subDays(4)->startOfMinute()->subMinutes($now->minute % 5)->toDateTimeString();
        $end = CarbonImmutable::parse($start, 'UTC')->addMinutes(5)->toDateTimeString();
        $node = random_int(2000000000, 2147483000);
        $generation = random_int(1000000000, 2000000000);
        $identity = ['node_id' => $node, 'window_start_utc' => $start, 'agent_generation' => $generation];

        DB::transaction(function () use ($identity, $node, $generation, $start, $end) {
            DB::table('log_forensic_windows')->insert([
                ...$identity, 'window_end_utc' => $end, 'machine_id' => 1,
                'header_digest' => str_repeat('a', 64), 'declared_shard_total' => 1,
                'received_shard_count' => 1, 'applied_shard_count' => 0,
                'coverage_ratio' => '0.000000', 'coverage_state' => 'measured',
                'observed_connections' => 0, 'dropped_total' => 0,
                'sketch_overflow_users' => 0, 'mapping_confidence' => 'AMBIGUOUS',
            ]);
            DB::table('log_forensic_inbox')->insert($identity + [
                'machine_id' => 1, 'shard_index' => 1, 'received_at' => $start,
                'digest' => str_repeat('b', 64), 'report_rows' => '{"forensic_rows":[]}', 'status' => 'pending',
            ]);
            DB::table('log_forensic_generations')->insert([
                'node_id' => $node, 'agent_generation' => $generation, 'first_window_utc' => $start,
            ]);
            DB::table('log_forensic_state')->where('id', 1)->update([
                'pending_count' => DB::table('log_forensic_inbox')->where('status', 'pending')->count(),
            ]);
        });

        $barrier = sys_get_temp_dir() . '/forensic-race-' . bin2hex(random_bytes(8));
        $worker = __DIR__ . '/concurrency-worker.php';
        $go = $barrier . '.go';
        $processes = [];
        try {
            foreach (['drain', 'retention'] as $work) {
                $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($worker) . ' '
                    . escapeshellarg($work) . ' ' . escapeshellarg($now->toIso8601String()) . ' '
                    . escapeshellarg($go) . ' >/dev/null 2>&1 & echo $!';
                $pid = (int) trim((string) shell_exec($cmd));
                $this->assertGreaterThan(0, $pid);
                $processes[] = $pid;
            }
            touch($go);
            foreach ($processes as $pid) {
                for ($i = 0; $i < 200; $i++) {
                    $running = trim((string) shell_exec("ps -p " . (int) $pid . " -o stat="));
                    if ($running === '') {
                        break;
                    }
                    usleep(10000);
                }
            }

            $this->assertSame(
                (int) DB::table('log_forensic_inbox')->where('status', 'pending')->count(),
                (int) DB::table('log_forensic_state')->where('id', 1)->value('pending_count'),
            );
            $this->assertDatabaseMissing('log_forensic_inbox', $identity);
            $this->assertDatabaseMissing('log_forensic_windows', $identity);
            $this->assertDatabaseMissing('log_forensic_generations', [
                'node_id' => $node, 'agent_generation' => $generation,
            ]);
        } finally {
            @unlink($go);
            DB::table('log_forensic_inbox')->where($identity)->delete();
            DB::table('log_forensic_windows')->where($identity)->delete();
            DB::table('log_forensic_generations')->where([
                'node_id' => $node, 'agent_generation' => $generation,
            ])->delete();
            DB::table('log_forensic_state')->where('id', 1)->update([
                'pending_count' => DB::table('log_forensic_inbox')->where('status', 'pending')->count(),
            ]);
        }
    }
}

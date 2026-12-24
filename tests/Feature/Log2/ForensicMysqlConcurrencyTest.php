<?php

namespace Tests\Feature\Log2;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\AssertionFailedError;
use Throwable;
use Tests\TestCase;

/**
 * Formal MySQL entry point:
 * LOG2_MYSQL_CONCURRENCY=1 DB_CONNECTION=mysql DB_HOST=... DB_DATABASE=<test_db_name> DB_USERNAME=... DB_PASSWORD=... \
 * vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php tests/Feature/Log2/ForensicMysqlConcurrencyTest.php --filter ForensicMysqlConcurrencyTest
 */
class ForensicMysqlConcurrencyTest extends TestCase
{
    public function test_mysql_concurrent_drain_and_retention_keep_pending_count_exact(): void
    {
        $this->requireMysql();
        $now = CarbonImmutable::now('UTC');
        $artifacts = $this->createArtifactDirectory();

        $this->withFixture($now, $artifacts, function (array $identity) use ($now, $artifacts): void {
            $commands = [];
            foreach (['drain', 'retention'] as $work) {
                $commands[$work] = [
                    PHP_BINARY, __DIR__ . '/concurrency-worker.php', $work,
                    $now->toIso8601String(), "$artifacts/workers.go",
                ];
            }
            $this->supervise($commands, $artifacts);

            // Both workers rendezvous after the barrier: each records that it
            // observed the peer inside the work section, so the race is proven
            // to have happened rather than merely being consistent with one.
            $drainOutcome = json_decode(file_get_contents("$artifacts/drain.outcome.json"), true, flags: JSON_THROW_ON_ERROR);
            $retentionOutcome = json_decode(file_get_contents("$artifacts/retention.outcome.json"), true, flags: JSON_THROW_ON_ERROR);
            $this->assertTrue($drainOutcome['peer_seen']);
            $this->assertTrue($retentionOutcome['peer_seen']);
            // Exactly one disposition path can have consumed the single
            // pending receipt: drain either counted it once, or retention
            // removed it before drain could see it (final rows are missing
            // either way, as asserted below).
            $drainTotal = array_sum($drainOutcome['counts']);
            $this->assertContains($drainTotal, [0, 1]);
            if ($drainTotal === 1) {
                $this->assertSame(1, array_sum(array_intersect_key($drainOutcome['counts'], array_flip(['applied', 'expired', 'conflict', 'superseded']))));
            }

            $this->assertSame(
                (int) DB::table('log_forensic_inbox')->where('status', 'pending')->count(),
                (int) DB::table('log_forensic_state')->where('id', 1)->value('pending_count'),
            );
            $this->assertDatabaseMissing('log_forensic_inbox', $identity);
            $this->assertDatabaseMissing('log_forensic_windows', $identity);
            $this->assertDatabaseMissing('log_forensic_generations', [
                'node_id' => $identity['node_id'], 'agent_generation' => $identity['agent_generation'],
            ]);
        });
        $this->removeArtifacts($artifacts);
    }

    public function test_supervision_reports_abnormal_worker_exit(): void
    {
        $this->assertWorkerFailure('exit(23);', 120, 'worker exited with code 23', 23, 0);
    }

    public function test_supervision_times_out_and_reaps_worker_before_cleanup(): void
    {
        $this->assertWorkerFailure('while (true) { usleep(10000); }', 1, 'timed out after 1 seconds', -1, 9);
    }

    private function assertWorkerFailure(
        string $worker,
        float $timeout,
        string $reason,
        int $exitCode,
        int $signal,
    ): void {
        $this->requireMysql();
        $artifacts = $this->createArtifactDirectory();
        $code = <<<'WORKER'
            while (!is_file($argv[1])) {
                usleep(1000);
            }
            fwrite(STDOUT, "worker stdout\n");
            fwrite(STDERR, "worker stderr\n");
            WORKER;
        $commands = ['worker' => [PHP_BINARY, '-r', "$code\n$worker", "$artifacts/workers.go"]];

        try {
            $this->withFixture(CarbonImmutable::now('UTC'), $artifacts, function () use ($commands, $artifacts, $timeout): void {
                try {
                    $this->supervise($commands, $artifacts, $timeout);
                } catch (AssertionFailedError $failure) {
                    // Verify the child has been reaped while the fixture still exists.
                    $status = json_decode(file_get_contents("$artifacts/worker.status.json"), true, flags: JSON_THROW_ON_ERROR);
                    $this->assertFalse($status['running']);
                    $this->assertDirectoryDoesNotExist('/proc/' . $status['pid']);
                    throw $failure;
                }
            });
        } catch (AssertionFailedError $failure) {
            $this->assertStringContainsString($reason, $failure->getMessage());
            $this->assertStringContainsString($artifacts, $failure->getMessage());
            $this->assertSame("worker stdout\n", file_get_contents("$artifacts/worker.stdout"));
            $this->assertSame("worker stderr\n", file_get_contents("$artifacts/worker.stderr"));
            $status = json_decode(file_get_contents("$artifacts/worker.status.json"), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($exitCode, $status['exitcode']);
            $this->assertSame($signal !== 0, $status['signaled']);
            $this->assertSame($signal, $status['termsig']);

            $scene = json_decode(file_get_contents("$artifacts/database.json"), true, flags: JSON_THROW_ON_ERROR);
            foreach (['log_forensic_inbox', 'log_forensic_windows', 'log_forensic_generations'] as $table) {
                $this->assertCount(1, $scene[$table]);
                $this->assertDatabaseMissing($table, $scene['fixture_keys'][$table]);
            }
            $this->removeArtifacts($artifacts);

            return;
        }

        $this->fail("Worker supervision unexpectedly succeeded. Artifacts: $artifacts");
    }

    private function supervise(array $commands, string $artifacts, float $timeout = 120): void
    {
        $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);
        $processes = [];
        $statuses = [];
        try {
            foreach ($commands as $name => $command) {
                $process = proc_open($command, [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['file', "$artifacts/$name.stdout", 'w'],
                    2 => ['file', "$artifacts/$name.stderr", 'w'],
                ], $pipes, base_path());
                $this->assertIsResource($process, "Could not start $name. Artifacts: $artifacts");
                $processes[$name] = $process;
            }

            $this->assertTrue(touch("$artifacts/workers.go"));
            do {
                foreach (array_diff_key($processes, $statuses) as $name => $process) {
                    $status = proc_get_status($process);
                    if (!$status['running']) {
                        $statuses[$name] = $status;
                    }
                }
                if (count($statuses) === count($processes)) {
                    break;
                }
                if (hrtime(true) >= $deadline) {
                    $pending = implode(', ', array_keys(array_diff_key($processes, $statuses)));
                    $this->fail("Workers timed out after $timeout seconds ($pending). Artifacts: $artifacts");
                }
                usleep(10000);
            } while (true);
        } finally {
            foreach (array_diff_key($processes, $statuses) as $process) {
                proc_terminate($process, 9);
            }
            foreach ($processes as $name => $process) {
                $reapDeadline = hrtime(true) + 10_000_000_000;
                while (!isset($statuses[$name])) {
                    $status = proc_get_status($process);
                    if (!$status['running']) {
                        $statuses[$name] = $status;
                        break;
                    }
                    if (hrtime(true) >= $reapDeadline) {
                        $this->fail("Worker $name did not exit within 10 seconds of SIGKILL. Artifacts: $artifacts");
                    }
                    usleep(10000);
                }
                proc_close($process);
            }
            foreach ($statuses as $name => $status) {
                $this->assertNotFalse(file_put_contents(
                    "$artifacts/$name.status.json",
                    json_encode($status, JSON_THROW_ON_ERROR),
                ));
            }
        }

        foreach ($statuses as $name => $status) {
            $code = $status['exitcode'];
            $this->assertSame(0, $code, "$name exited with code $code. Artifacts: $artifacts");
        }
    }

    private function createArtifactDirectory(): string
    {
        $artifacts = sys_get_temp_dir() . '/forensic-race-' . bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($artifacts, 0700));

        return $artifacts;
    }

    private function removeArtifacts(string $artifacts): void
    {
        foreach (glob("$artifacts/*") as $file) {
            unlink($file);
        }
        rmdir($artifacts);
    }

    private function requireMysql(): void
    {
        \Tests\DatabaseIsolation::requireMysql('LOG2_MYSQL_CONCURRENCY');
    }

    private function withFixture(CarbonImmutable $now, string $artifacts, callable $run): void
    {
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

        $generations = ['node_id' => $node, 'agent_generation' => $generation];
        $fixture = [
            'log_forensic_inbox' => $identity,
            'log_forensic_windows' => $identity,
            'log_forensic_generations' => $generations,
        ];
        $cleanup = false;
        try {
            $run($identity);
            $cleanup = true;
        } catch (Throwable $failure) {
            $scene = ['fixture_keys' => $fixture];
            foreach ($fixture as $table => $key) {
                $scene[$table] = DB::table($table)->where($key)->get()->all();
            }
            $scene['log_forensic_state'] = DB::table('log_forensic_state')->where('id', 1)->first();
            $scene['actual_pending_count'] = DB::table('log_forensic_inbox')->where('status', 'pending')->count();
            $this->assertNotFalse(file_put_contents(
                "$artifacts/database.json",
                json_encode($scene, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            ));
            $cleanup = true;
            throw $failure;
        } finally {
            if ($cleanup) {
                foreach ($fixture as $table => $key) {
                    DB::table($table)->where($key)->delete();
                }
                DB::table('log_forensic_state')->where('id', 1)->update([
                    'pending_count' => DB::table('log_forensic_inbox')->where('status', 'pending')->count(),
                ]);
            }
        }
    }
}

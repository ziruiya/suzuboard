<?php

namespace Tests\Feature\User;

use App\Models\BalanceLog;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\DatabaseIsolation;
use Tests\TestCase;

class A015BalanceConcurrencyTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = sys_get_temp_dir() . '/panel_test_' . bin2hex(random_bytes(12)) . '.sqlite';
        fclose(fopen($this->file, 'x'));
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $this->file,
            'database.connections.sqlite.transaction_mode' => 'IMMEDIATE',
            'database.connections.sqlite.busy_timeout' => 5000,
            'cache.stores.redis' => ['driver' => 'array'],
        ]);
        DB::purge('sqlite');
        DatabaseIsolation::verify(DB::connection());
        $this->artisan('migrate')->assertSuccessful();
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');
        if (isset($this->file)) {
            $this->removeTempDbFiles();
        }
        parent::tearDown();
    }

    /**
     * F-TP-24-14: cleanup must cover every file a run can leave
     * behind - the main sqlite file, the barrier sidecars
     * (.parent/.child) and the sqlite journals (-wal/-shm) - and
     * must live in tearDown, not only on the success path after
     * waitpid, so a mid-test failure leaves nothing in the temp
     * directory.
     */
    private function removeTempDbFiles(): void
    {
        foreach (['', '.parent', '.child', '-wal', '-shm'] as $suffix) {
            $path = $this->file . $suffix;
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_teardown_removes_barrier_sidecars_and_sqlite_journals(): void
    {
        $base = sys_get_temp_dir() . '/panel_test_' . bin2hex(random_bytes(12)) . '.sqlite';
        $paths = [$base, $base . '.parent', $base . '.child', $base . '-wal', $base . '-shm'];
        foreach ($paths as $path) {
            file_put_contents($path, 'leftover');
        }
        $original = $this->file;
        $this->file = $base;
        try {
            $this->removeTempDbFiles();
        } finally {
            $this->file = $original;
        }
        foreach ($paths as $path) {
            $this->assertFileDoesNotExist($path);
        }
    }

    private function makeRaceUser(array $overrides = []): User
    {
        // DB-09 gate: explicit skip locally, hard failure in CI / dedicated runs.
        DatabaseIsolation::requirePcntl('A015BalanceConcurrencyTest');

        return User::forceCreate(array_merge([
            'email' => 'race-bal-' . Str::random(8) . '@example.test',
            'password' => bcrypt('password'),
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'balance' => 100,
            'commission_balance' => 0,
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
            'is_admin' => 0,
            'is_staff' => 0,
            'expired_at' => 0,
            'remind_expire' => 1,
            'remind_traffic' => 1,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));
    }

    /**
     * Run $operation in two OS processes (this process and a forked
     * child) against the shared file database, on separate
     * connections. Each side's first transaction is held at a
     * filesystem barrier until both sides have arrived, so the two
     * operations genuinely overlap instead of merely interleaving.
     * $operation receives $isParent and returns a result string.
     * Returns [parentResult, childResult].
     */
    private function runDualProcess(callable $operation): array
    {
        DB::purge('sqlite');
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid);

        $mine = $this->file . ($pid ? '.parent' : '.child');
        $peer = $this->file . ($pid ? '.child' : '.parent');
        $ready = false;

        try {
            DB::connection()->beforeStartingTransaction(function () use ($mine, $peer, &$ready): void {
                if (!$ready) {
                    touch($mine);
                    $deadline = microtime(true) + 10;
                    while (!is_file($peer) && microtime(true) < $deadline) {
                        usleep(1000);
                    }
                    if (!is_file($peer)) {
                        throw new \RuntimeException('Barrier failed');
                    }
                    $ready = true;
                }
            });

            $result = $operation((bool) $pid);
        } catch (\Throwable $e) {
            $result = 'err:' . $e->getMessage();
        }

        if (!$pid) {
            file_put_contents($mine, json_encode(['ready' => $ready, 'result' => $result]));
            exit(0);
        }

        pcntl_waitpid($pid, $status);
        $childPayload = json_decode((string) file_get_contents($peer), true);
        @unlink($mine);
        @unlink($peer);

        $this->assertTrue(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0);
        $this->assertTrue($ready);
        $this->assertTrue((bool) ($childPayload['ready'] ?? false));

        return [$result, $childPayload['result'] ?? null];
    }

    public function test_dual_process_concurrent_add_balance_is_atomic_and_chain_consistent(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires pcntl');
        }

        $user = $this->makeRaceUser(['balance' => 100]);

        [$parentResult, $childResult] = $this->runDualProcess(function (bool $isParent) use ($user): string {
            $delta = $isParent ? 350 : 150;
            $key = $isParent ? 'concurrent-parent-1' : 'concurrent-child-1';
            $ok = (new UserService())->addBalance($user->id, $delta, 'concurrent_test', $key, $key);
            return $ok ? 'ok' : 'fail';
        });

        $this->assertSame('ok', $parentResult);
        $this->assertSame('ok', $childResult);

        $user->refresh();
        $this->assertSame(600, (int) $user->balance);

        $logs = BalanceLog::where('user_id', $user->id)->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertEqualsCanonicalizing([350, 150], [(int) $logs[0]->delta, (int) $logs[1]->delta]);
        $this->assertSame(100 + (int) $logs[0]->delta, (int) $logs[0]->balance_after);
        $this->assertSame((int) $logs[0]->balance_after + (int) $logs[1]->delta, (int) $logs[1]->balance_after);
        $this->assertSame(600, (int) $logs[1]->balance_after);
    }

    public function test_dual_process_concurrent_deduct_cannot_overdraw(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires pcntl');
        }

        // F-TP-24-11: the overdraw race. Balance 100, two processes
        // each try to deduct 80 with DISTINCT idempotency keys.
        // Sequentially each deduction looks affordable; under real
        // concurrency exactly one may land — the loser must observe
        // the winner's committed balance and refuse, leaving
        // balance 20 and exactly one ledger row. (The sequential
        // insufficient-balance case in A015BalanceLedgerTest cannot
        // prove the lock/chain holds here.)
        $user = $this->makeRaceUser(['balance' => 100]);

        [$parentResult, $childResult] = $this->runDualProcess(function (bool $isParent) use ($user): string {
            $key = $isParent ? 'deduct-parent-1' : 'deduct-child-1';
            $ok = (new UserService())->addBalance($user->id, -80, 'concurrent_test', $key, $key);
            return $ok ? 'ok' : 'fail';
        });

        $this->assertEqualsCanonicalizing(['ok', 'fail'], [$parentResult, $childResult]);

        $user->refresh();
        $this->assertSame(20, (int) $user->balance);

        $logs = BalanceLog::where('user_id', $user->id)->orderBy('id')->get();
        $this->assertCount(1, $logs);
        $this->assertSame(-80, (int) $logs[0]->delta);
        $this->assertSame(20, (int) $logs[0]->balance_after);
    }

    public function test_dual_process_same_idempotency_key_replay_credits_once(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('Requires pcntl');
        }

        // F-TP-24-11: the same-key replay race. Two processes submit
        // the SAME idempotency key and delta at the same time (a
        // retried payment callback racing itself). Both callers may
        // be told "ok" (replay semantics), but the credit must land
        // exactly once: one ledger row, balance 100 + 100 = 200.
        $user = $this->makeRaceUser(['balance' => 100]);

        [$parentResult, $childResult] = $this->runDualProcess(function (bool $isParent) use ($user): string {
            $ok = (new UserService())->addBalance($user->id, 100, 'concurrent_test', 'replay-race-1', 'replay-race-1');
            return $ok ? 'ok' : 'fail';
        });

        $this->assertSame('ok', $parentResult);
        $this->assertSame('ok', $childResult);

        $user->refresh();
        $this->assertSame(200, (int) $user->balance);

        $logs = BalanceLog::where('user_id', $user->id)->orderBy('id')->get();
        $this->assertCount(1, $logs);
        $this->assertSame(100, (int) $logs[0]->delta);
        $this->assertSame(200, (int) $logs[0]->balance_after);
        $this->assertSame('replay-race-1', $logs[0]->idempotency_key);
    }
}

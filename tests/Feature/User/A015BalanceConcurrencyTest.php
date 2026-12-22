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
        if (isset($this->file) && is_file($this->file)) {
            unlink($this->file);
        }
        parent::tearDown();
    }

    public function test_dual_process_concurrent_add_balance_is_atomic_and_chain_consistent(): void
    {
        // DB-09 gate: explicit skip locally, hard failure in CI / dedicated runs.
        DatabaseIsolation::requirePcntl('A015BalanceConcurrencyTest');

        $user = User::forceCreate([
            'email' => 'race-bal-' . Str::random(8) . '@example.test',
            'password' => 'password',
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
        ]);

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

            $delta = $pid ? 350 : 150;
            $key = $pid ? 'concurrent-parent-1' : 'concurrent-child-1';
            $ok = (new UserService())->addBalance($user->id, $delta, 'concurrent_test', $key, $key);
            $result = $ok ? 'ok' : 'fail';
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
        $this->assertSame('ok', $result);
        $this->assertSame('ok', $childPayload['result'] ?? null);

        $user->refresh();
        $this->assertSame(600, (int) $user->balance);

        $logs = BalanceLog::where('user_id', $user->id)->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertEqualsCanonicalizing([350, 150], [(int) $logs[0]->delta, (int) $logs[1]->delta]);
        $this->assertSame(100 + (int) $logs[0]->delta, (int) $logs[0]->balance_after);
        $this->assertSame((int) $logs[0]->balance_after + (int) $logs[1]->delta, (int) $logs[1]->balance_after);
        $this->assertSame(600, (int) $logs[1]->balance_after);
    }
}

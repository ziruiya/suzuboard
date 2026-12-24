<?php

namespace Tests\Feature\User;

use App\Http\Controllers\V1\User\InviteController;
use App\Models\InviteCode;
use App\Models\User;
use App\Support\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class InviteGenerationMysqlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // DB-09 gate: explicit skip locally, hard failure in CI /
        // dedicated runs. Requires an isolated, migrated MySQL 5.7
        // database with PROCESS privilege and pcntl; the dedicated
        // entry point is ci/run-dedicated-concurrency.sh.
        \Tests\DatabaseIsolation::requireMysqlVersion('PANEL_D_MYSQL', '5.7.');
        \Tests\DatabaseIsolation::requirePcntl('InviteGenerationMysqlTest');
    }

    public function test_only_one_concurrent_request_can_claim_the_last_slot(): void
    {
        $this->mock(Setting::class)->shouldReceive('get')->with('invite_gen_limit')->andReturn(2);
        $user = User::forceCreate([
            'email' => 'panel-d-' . Str::uuid() . '@example.test',
            'password' => bcrypt('unused-test-password'),
            'uuid' => (string) Str::uuid(),
            'token' => Str::random(32),
        ]);

        try {
            $user->codes()->forceCreate(['code' => Str::random(8), 'status' => InviteCode::STATUS_UNUSED]);
            $user->codes()->forceCreate(['code' => Str::random(8), 'status' => InviteCode::STATUS_USED]);
            $this->raceForLastSlot($user);
            $this->assertSame(2, $user->codes()->where('status', InviteCode::STATUS_UNUSED)->count());
            $this->assertSame(3, $user->codes()->count());
        } finally {
            $user->codes()->delete();
            $user->delete();
        }
    }

    private function raceForLastSlot(User $user): void
    {
        // Reconnect after the fork so the two requests use independent MySQL sessions.
        DB::disconnect();
        [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_timeout($parent, 15);
        stream_set_timeout($child, 15);
        $pid = pcntl_fork();
        $this->assertGreaterThanOrEqual(0, $pid);

        if ($pid === 0) {
            fclose($parent);
            try {
                DB::statement('SET SESSION innodb_lock_wait_timeout = 10');
                fwrite($child, DB::selectOne('SELECT CONNECTION_ID() AS id')->id . "\n");
                if (fgets($child) !== "go\n") {
                    throw new \RuntimeException('Missing request barrier.');
                }
                $response = $this->generateInvite($user);
                fwrite($child, $response->getStatusCode() . ' ' . $response->getContent() . "\n");
                exit(0);
            } catch (\Throwable $exception) {
                fwrite($child, $exception->getMessage() . "\n");
                exit(1);
            }
        }

        fclose($child);
        try {
            $workerId = (int) fgets($parent);
            $parentId = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
            $this->assertGreaterThan(0, $workerId);
            $this->assertNotSame($parentId, $workerId);

            DB::transaction(function () use ($user, $parent, $workerId, $parentId) {
                $response = $this->generateInvite($user);
                $this->assertSame(200, $response->getStatusCode());
                $this->assertTrue($response->getData()->data);

                // Keep the first request's write uncommitted until the second is
                // demonstrably blocked on its user row.
                fwrite($parent, "go\n");
                $this->waitForUserRowLock($workerId, $parentId);
            });

            $result = fgets($parent);
            $this->assertIsString($result);
            [$status, $body] = explode(' ', trim($result), 2);
            $this->assertSame('400', $status, $result);
            $this->assertSame(__('The maximum number of creations has been reached'), json_decode($body)->message);
        } finally {
            fclose($parent);
            pcntl_waitpid($pid, $status);
        }

        $this->assertTrue(pcntl_wifexited($status));
        $this->assertSame(0, pcntl_wexitstatus($status));
    }

    private function generateInvite(User $user): \Illuminate\Testing\TestResponse
    {
        // DB-08: through the real /api/v1/user route + 'user'
        // middleware with Sanctum auth. (The race test itself only
        // runs under PANEL_D_MYSQL=1; the anonymous-rejection test
        // below runs in the default suite.)
        \Laravel\Sanctum\Sanctum::actingAs($user);

        return $this->getJson('/api/v1/user/invite/save');
    }

    public function test_invite_save_route_rejects_anonymous_callers(): void
    {
        // This class deliberately avoids RefreshDatabase (the MySQL
        // race test forks real connections), so migrate the default
        // in-memory database here to let the request reach the
        // middleware chain at all.
        \Illuminate\Support\Facades\Artisan::call('migrate:fresh', ['--force' => true]);
        $this->getJson('/api/v1/user/invite/save')->assertForbidden();
    }

    private function waitForUserRowLock(int $workerId, int $parentId): void
    {
        $deadline = hrtime(true) + 5_000_000_000;
        do {
            $waiting = DB::selectOne(
                'SELECT 1 FROM information_schema.INNODB_LOCK_WAITS AS waits
                 JOIN information_schema.INNODB_TRX AS requester ON requester.trx_id = waits.requesting_trx_id
                 JOIN information_schema.INNODB_TRX AS blocker ON blocker.trx_id = waits.blocking_trx_id
                 JOIN information_schema.INNODB_LOCKS AS locks ON locks.lock_id = waits.requested_lock_id
                 WHERE requester.trx_mysql_thread_id = ? AND blocker.trx_mysql_thread_id = ?
                   AND locks.lock_table = CONCAT(CHAR(96), DATABASE(), CHAR(96), ".`v2_user`")
                 LIMIT 1',
                [$workerId, $parentId]
            );
            if ($waiting !== null) {
                return;
            }
            usleep(100_000);
        } while (hrtime(true) < $deadline);

        $this->fail('The second invite request did not wait on the user row.');
    }
}

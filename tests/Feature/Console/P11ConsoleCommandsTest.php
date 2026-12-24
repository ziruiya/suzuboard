<?php

namespace Tests\Feature\Console;

use App\Services\Shard\ShardPhaseService;
use App\Support\AdminSecurePath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * FIX-P11 console-command regressions:
 *  - F-P-02-27/02X-30 shard:activate step 3 is atomic.
 *  - F-P-02-5/02X-5    migrateFromV2b reports failure via exit code.
 *  - F-P-03-8         install persists a high-entropy secure path.
 */
class P11ConsoleCommandsTest extends TestCase
{
    use RefreshDatabase;

    public function test_shard_activate_step3_failure_rolls_back_all_writes(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'p11-lines-');
        // Step 1 (catch-up backfill) refuses an empty or unknown line
        // set, so seed one real server row and feed its id: the test
        // only exercises the step-3 rollback contract if steps 1-2
        // genuinely pass first.
        $lineServer = \App\Models\Server::query()->create([
            'name' => 'p11-line', 'type' => 'vless', 'host' => 'p11.example.test',
            'port' => '443', 'server_port' => 443, 'rate' => 1,
            'group_ids' => ['1'], 'show' => true, 'enabled' => true,
        ]);
        file_put_contents($file, $lineServer->id . "\n");

        // Saboteur: the fourth step-3 write (move switch) blows up after
        // the activation state and two switches have already been written.
        // The switch key travels as a query binding, not as SQL text, so
        // the listener must match bindings as well as the SQL string.
        // The switch rows are updated by id, so the key name only ever
        // appears as a binding on the read-before-write inside the
        // switch write path; match SQL text and bindings alike. The
        // saboteur is armed only while the command runs — disarmed
        // before the read-back assertions below (moveEnabled() itself
        // queries by the key name).
        $armed = new \stdClass;
        $armed->on = true;
        DB::listen(function ($query) use ($armed) {
            if ($armed->on && (str_contains($query->sql, 'shard_move_enabled')
                || in_array('shard_move_enabled', $query->bindings, true))) {
                throw new \RuntimeException('sabotaged move switch write');
            }
        });

        $exit = null;
        $thrown = null;
        try {
            $exit = \Illuminate\Support\Facades\Artisan::call('shard:activate', [
                '--line-ids-file' => $file, '--actor' => 'admin:1', '--confirm-writes-paused' => true,
            ]);
        } catch (\Throwable $e) {
            $thrown = $e;
        } finally {
            unlink($file);
        }
        $armed->on = false;

        // Exit-code contract, pinned exactly: a step-3 write failure is
        // NOT a graceful non-zero return. The sabotage exception escapes
        // Artisan::call uncaught, so no exit code is ever produced; the
        // old assertNotSame(0, $exit) could not tell that crash apart
        // from a clean FAILURE return (and, with the original empty
        // line file, the command never even reached step 3).
        $this->assertNull($exit, 'a step-3 crash must not be mistaken for a graceful failure return');
        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertSame('sabotaged move switch write', $thrown->getMessage());
        $phase = app(ShardPhaseService::class);
        $this->assertFalse($phase->isActivated(), 'activation state must roll back with the failed step 3');
        $this->assertFalse($phase->autosignEnabled(), 'autosign switch must roll back with the failed step 3');
        $this->assertFalse($phase->boundaryEnabled(), 'boundary switch must roll back with the failed step 3');
        $this->assertFalse($phase->moveEnabled(), 'move switch must roll back with the failed step 3');
    }

    public function test_migrate_from_v2b_failure_returns_failure_exit_code(): void
    {
        // R2-P3-044 (F-P-02-02) contract sync: DDL application is now
        // idempotent, so on the fully migrated schema the dev231027
        // statements are already applied and no longer fail. A genuine
        // failure needs a statement whose effect is neither present
        // nor producible: drop v2_order so the first ADD COLUMN has
        // no table to land on. The pinned contract is unchanged - a
        // DDL failure surfaces FAILURE plus the no-rollback warning
        // instead of being swallowed.
        \Illuminate\Support\Facades\Schema::drop('v2_order');
        $exit = \Illuminate\Support\Facades\Artisan::call('migrateFromV2b', ['version' => 'dev231027']);
        $this->assertSame(1, $exit);
        $output = \Illuminate\Support\Facades\Artisan::output();
        $this->assertStringContainsString('无法自动回滚', $output);
    }

    public function test_migrate_from_v2b_unknown_version_returns_failure(): void
    {
        $exit = \Illuminate\Support\Facades\Artisan::call('migrateFromV2b', ['version' => 'no-such-version']);
        $this->assertSame(1, $exit);
    }

    public function test_admin_secure_path_is_random_persisted_and_stable(): void
    {
        $path = AdminSecurePath::ensurePersisted();
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $path);
        $this->assertSame($path, admin_setting('secure_path'));
        $this->assertSame($path, AdminSecurePath::ensurePersisted(), 'second call must reuse the persisted path');
    }
}

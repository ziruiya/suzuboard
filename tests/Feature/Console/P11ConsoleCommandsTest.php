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
        // App\Support\Setting hardcodes Cache::store('redis'); the test
        // environment has no phpredis (same shim as ShardB5SwitchActivationTest).
        config()->set('cache.stores.redis', ['driver' => 'array']);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);

        // Fixture: step 1 (catch-up backfill) ABORTS on an empty line-id
        // file, so with the original empty file this test never reached
        // step 3 at all: the old substring sabotage could never fire and
        // every assertion passed vacuously on the step-1 abort exit
        // code (verified by probe: exit 1 at step 1, zero settings
        // writes). Seed the minimal real shape — one shard, one
        // in-service line listed in the file — so the sequence genuinely
        // reaches the step-3 writes (same recipe as
        // ShardB5SwitchActivationTest::test_activate_command_full_sequence).
        $now = time();
        DB::table('v2_server_group')->where('id', 1)->delete();
        DB::table('v2_server_group')->insert([
            ['id' => 1, 'name' => 'p11-g1', 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('v2_server_shard')->where('id', 1)->delete();
        DB::table('v2_server_shard')->insert([
            'id' => 1, 'name' => 'p11 shard 1', 'code' => 'g1', 'status' => 1, 'capacity' => null,
            'subscribe_hosts' => json_encode(['s1.example.invalid']), 'remark' => 'p11 test',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('v2_server')->insert([
            'id' => 101, 'type' => 'vless', 'name' => 'p11-s-101',
            'host' => 'example.invalid', 'port' => '443', 'server_port' => 443,
            'group_ids' => json_encode(['1']),
            'rate' => 1, 'show' => 1, 'enabled' => 1, 'machine_id' => null,
            'shard_id' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $file = tempnam(sys_get_temp_dir(), 'p11-lines-');
        file_put_contents($file, "101\n");

        // Saboteur: the fourth step-3 write (the move switch) blows up
        // after the activation state and two switches have already been
        // written. Ground truth (probe-verified): step 3 performs
        // exactly four UPDATEs on v2_settings, addressed by row id — the
        // key name appears in neither the SQL text nor the bindings, so
        // the old str_contains(sql, 'shard_move_enabled') trigger could
        // never match a write (it could only match reads, which step 3
        // does not interleave). The trigger therefore resolves the four
        // setting rows by key name up front and fires on the WRITE that
        // targets the move switch's row (or carries its key name, for
        // the insert form). $sabotaged is asserted below, so a trigger
        // that never fires fails loudly instead of passing vacuously.
        $rowIds = [];
        foreach ([ShardPhaseService::ACTIVATION_KEY, ShardPhaseService::AUTOSIGN_KEY, ShardPhaseService::BOUNDARY_KEY, ShardPhaseService::MOVE_KEY] as $key) {
            $rowIds[$key] = (int) \App\Models\Setting::where('name', $key)->value('id');
        }
        $writtenKeys = [];
        $sabotaged = false;
        DB::listen(function ($query) use (&$writtenKeys, &$sabotaged, $rowIds) {
            if (!preg_match('/^\s*(insert\s+into|update)\s+.*v2_settings/i', $query->sql)) {
                return;
            }
            foreach ($rowIds as $key => $rowId) {
                if (in_array($key, $query->bindings, true) || in_array($rowId, $query->bindings, true)) {
                    $writtenKeys[] = $key;
                    if ($key === ShardPhaseService::MOVE_KEY) {
                        $sabotaged = true;
                        throw new \RuntimeException('sabotaged move switch write');
                    }
                }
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

        // Exit-code contract, pinned exactly (DB-05 form, 088 review
        // verdict 2): a step-3 write failure is NOT a graceful
        // non-zero return. The sabotage exception escapes
        // Artisan::call uncaught, so no exit code is ever produced;
        // the -1 sentinel + assertNotSame form could not tell that
        // crash apart from a clean FAILURE return.
        $this->assertNull($exit, 'a step-3 crash must not be mistaken for a graceful failure return');
        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertSame('sabotaged move switch write', $thrown->getMessage());
        $this->assertTrue($sabotaged, 'the sabotage must actually have fired on the move switch write');
        $this->assertSame(
            [ShardPhaseService::ACTIVATION_KEY, ShardPhaseService::AUTOSIGN_KEY, ShardPhaseService::BOUNDARY_KEY, ShardPhaseService::MOVE_KEY],
            $writtenKeys,
            'the interrupted write must be the fourth step-3 write (the move switch)'
        );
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
        // R4: the command now gates destructive DDL behind an
        // interactive confirmation (or --force for scripted runs, as
        // its own abort message instructs); a scripted test that
        // wants to reach the DDL must opt in explicitly.
        $exit = \Illuminate\Support\Facades\Artisan::call('migrateFromV2b', ['version' => 'dev231027', '--force' => true]);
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
        // App\Support\Setting hardcodes Cache::store('redis'); the test
        // environment has no phpredis (same shim as AgentNodeVisibilityTest),
        // so back that store with array for this test.
        config()->set('cache.stores.redis', ['driver' => 'array']);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);

        $path = AdminSecurePath::ensurePersisted();
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $path);
        $this->assertSame($path, admin_setting('secure_path'));
        $this->assertSame($path, AdminSecurePath::ensurePersisted(), 'second call must reuse the persisted path');

        // Randomness / cross-install uniqueness: a fixed constant (the
        // same on every install) would pass the three assertions above.
        // Clearing the persisted value must produce a DIFFERENT path,
        // and the generated path must not be the deterministic
        // app.key-derived fallback.
        $this->assertNotSame(AdminSecurePath::fallback(), $path, 'persisted path must be random, not the deterministic fallback');
        admin_setting(['secure_path' => '']);
        $regenerated = AdminSecurePath::ensurePersisted();
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $regenerated);
        $this->assertNotSame($path, $regenerated, 'a fresh generation must not reproduce the previous path');
        $this->assertSame($regenerated, admin_setting('secure_path'));
    }
}

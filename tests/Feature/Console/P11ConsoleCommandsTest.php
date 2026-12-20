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
        file_put_contents($file, '');

        // Saboteur: the fourth step-3 write (move switch) blows up after
        // the activation state and two switches have already been written.
        DB::listen(function ($query) {
            if (str_contains($query->sql, 'shard_move_enabled')) {
                throw new \RuntimeException('sabotaged move switch write');
            }
        });

        $exit = null;
        try {
            $exit = \Illuminate\Support\Facades\Artisan::call('shard:activate', [
                '--line-ids-file' => $file, '--actor' => 'admin:1', '--confirm-writes-paused' => true,
            ]);
        } catch (\Throwable) {
            $exit = -1;
        } finally {
            unlink($file);
        }

        $this->assertNotSame(0, $exit);
        $phase = app(ShardPhaseService::class);
        $this->assertFalse($phase->isActivated(), 'activation state must roll back with the failed step 3');
        $this->assertFalse($phase->autosignEnabled(), 'autosign switch must roll back with the failed step 3');
        $this->assertFalse($phase->boundaryEnabled(), 'boundary switch must roll back with the failed step 3');
    }

    public function test_migrate_from_v2b_failure_returns_failure_exit_code(): void
    {
        // On an empty schema the first dev231027 DDL cannot apply; the
        // command must surface FAILURE instead of swallowing the error.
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

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P3-007 / F-D-04-25..32: forward compensation for the four
 * shard setting migrations 2026_12_18_000004 / 000005 / 000006 /
 * 000007 (executed migrations, never edited).
 *
 * Defect: each of the four swallows every Throwable from its
 * Redis admin_settings cache invalidation with an empty or
 * comment-only catch and no log record, in up() and (fully empty)
 * in down(). A failed invalidation at deploy time left no trace.
 *
 * Compensation: the invalidation for the shared key is re-run
 * here, once, with the failure mode fixed - a failure is logged
 * at warning level with the exception class and message instead
 * of being swallowed. This both remediates any stale snapshot the
 * original silent failures may have left behind and puts the
 * logged pattern on record for the settings family. (Settings are
 * keyed by a single 'admin_settings' snapshot, so one re-flush
 * covers all four setting rows.)
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: none - no rows or schema touched.
 * 2. Assertions before drop: nothing is dropped.
 * 3. down() backfill: down() repeats the same logged invalidation;
 *    there is no state to restore.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->forgetAdminSettings('up');
    }

    public function down(): void
    {
        $this->forgetAdminSettings('down');
    }

    private function forgetAdminSettings(string $direction): void
    {
        if (!Schema::hasTable('v2_settings')) {
            return;
        }
        try {
            Cache::store('redis')->forget('admin_settings');
        } catch (Throwable $e) {
            Log::warning('shard settings cache invalidation failed during migration', [
                'migration' => '2026_12_23_000405_reflush_shard_settings_cache_with_logging',
                'direction' => $direction,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }
};

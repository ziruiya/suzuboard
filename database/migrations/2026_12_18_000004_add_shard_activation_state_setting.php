<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Shard B1 (contract §3 阶段识别合同, C01): persistent phase-state record.
 *
 * Store: v2_settings (same store as payment_verification_release_state and
 * the other admin settings), row name = 'shard_activation_state'.
 * Allowed values: not_activated | activated. Initial value: not_activated.
 *
 * Idempotent and never overwriting: when the row already exists (whatever its
 * value - in particular 'activated') it is left untouched. This batch only
 * creates the record; the read point and any order behaviour belong to B2,
 * the not_activated -> activated write belongs to the B5 activation runbook.
 *
 * Author checklist (database/migrations/README.md):
 * 1. Copy field reconciliation - none.
 * 2. Assertions before drop - nothing is dropped.
 * 3. down() - intentionally keeps the row: the phase state must survive code
 *    rollback (contract: 回滚至不读此记录的旧版本期间，阶段状态保持原值).
 */
return new class extends Migration
{
    public function up(): void
    {
        $exists = DB::table('v2_settings')->where('name', 'shard_activation_state')->exists();
        if (!$exists) {
            DB::table('v2_settings')->insert([
                'name' => 'shard_activation_state',
                'value' => 'not_activated',
            ]);
        }

        // Settings are cached forever in Redis (App\Support\Setting).
        try {
            Cache::store('redis')->forget('admin_settings');
        } catch (\Throwable) {
            // Cache backend unavailable during migration: nothing reads this
            // key in B1, so a stale cache is harmless.
        }
    }

    public function down(): void
    {
        // Intentionally empty: the phase state survives rollback (contract C01).
        try {
            Cache::store('redis')->forget('admin_settings');
        } catch (\Throwable) {
        }
    }
};

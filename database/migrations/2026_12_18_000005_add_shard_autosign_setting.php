<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Shard B2 (contract §3 switch table): define the autosign switch.
 *
 * Store: v2_settings, row name = 'shard_autosign_enabled', initial
 * value '0'. The switch's control logic is wired in B2
 * (ShardAttributionService / ShardPhaseService, read straight from
 * the DB, never via the admin_setting() snapshot). Its meaning is
 * phase-dependent (contract §3 two-meanings rule): while
 * shard_activation_state = not_activated the attribution system is
 * inert and this value has no effect on orders; once activated, 0
 * means "stop auto-assignment, new purchases wait in the fulfilment
 * exception queue".
 *
 * Idempotent and never overwriting: an existing row (whatever its
 * value) is left untouched. down() intentionally keeps the row —
 * switch state must survive code rollback like the phase state does
 * (B1 migration 2026_12_18_000004 precedent).
 *
 * Author checklist (database/migrations/README.md):
 * 1. Copy field reconciliation - none.
 * 2. Assertions before drop - nothing is dropped.
 * 3. down() - intentionally keeps the row (see above).
 */
return new class extends Migration
{
    public function up(): void
    {
        $exists = DB::table('v2_settings')->where('name', 'shard_autosign_enabled')->exists();
        if (!$exists) {
            DB::table('v2_settings')->insert([
                'name' => 'shard_autosign_enabled',
                'value' => '0',
            ]);
        }

        // Settings are cached forever in Redis (App\Support\Setting).
        try {
            Cache::store('redis')->forget('admin_settings');
        } catch (\Throwable) {
            // Cache backend unavailable during migration: the switch is
            // read from the DB directly, so a stale snapshot is harmless.
        }
    }

    public function down(): void
    {
        // Intentionally empty: the switch row survives rollback.
        try {
            Cache::store('redis')->forget('admin_settings');
        } catch (\Throwable) {
        }
    }
};

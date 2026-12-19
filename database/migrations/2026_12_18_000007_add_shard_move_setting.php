<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Shard B4 (contract §3 switch table): define the move switch.
 *
 * Store: v2_settings, row name = 'shard_move_enabled', initial
 * value '0'. The switch gates the CREATION of new shard moves
 * (design §2.5: 迁组总开关; B4 delivers the definition, the admin
 * entry-point gate and the prepared-row creation; the executor
 * that advances prepared moves lands in B5). It is read straight
 * from the DB via ShardPhaseService, never via the admin_setting()
 * snapshot. B4 deliberately ships NO code path that flips this
 * switch: turning moves on is a B5 go-live action taken together
 * with the executor, so an operator cannot enable initiation into
 * a system that cannot yet execute.
 *
 * Idempotent and never overwriting: an existing row (whatever its
 * value) is left untouched. down() intentionally keeps the row —
 * switch state must survive code rollback like the phase state
 * does (B1 migration 2026_12_18_000004 precedent).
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
        $exists = DB::table('v2_settings')->where('name', 'shard_move_enabled')->exists();
        if (!$exists) {
            DB::table('v2_settings')->insert([
                'name' => 'shard_move_enabled',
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

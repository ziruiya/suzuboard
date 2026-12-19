<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Shard B3 (contract §3 switch table): define the boundary switch.
 *
 * Store: v2_settings, row name = 'shard_boundary_enabled', initial
 * value '0'. The switch's control logic is wired in B3
 * (ServerService::getAvailableServers dual-match predicate +
 * ShardDeliveryGuard at the client.subscribe.servers filter point);
 * it is read straight from the DB via ShardPhaseService, never via
 * the admin_setting() snapshot.
 *
 * Semantics (design §2.5, single meaning — unlike autosign this
 * switch has no phase-dependent reading): 0 = the service-scope
 * predicate is short-circuited and subscription generation behaves
 * exactly as the legacy code; 1 = dual-match is enforced. B5 flips
 * it to 1 in the activation sequence. After multiple shards serve,
 * setting it back to 0 is not a bare rollback action (design §2.5 /
 * contract §5 item 2 four-condition gate) — that is an operational
 * rule enforced by the runbook, not by this row.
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
        $exists = DB::table('v2_settings')->where('name', 'shard_boundary_enabled')->exists();
        if (!$exists) {
            DB::table('v2_settings')->insert([
                'name' => 'shard_boundary_enabled',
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

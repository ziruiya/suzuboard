<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * F-P-12-29: database backstop for the EnterpriseInventoryAlert
 * invariant "one OPEN alert per (kit, purpose, type)".
 *
 * Adds a generated column open_unique_key that is non-NULL only for
 * OPEN rows (kit/purpose NULLs are normalised to -1 so two NULL-kit
 * alerts of the same type still collide) plus a UNIQUE index over
 * it. ACKED/RESOLVED rows get NULL and never collide, so history is
 * unrestricted. Concurrent raise() calls are serialised by the
 * index: the losing insert fails and raise() returns the winner.
 *
 * up() first collapses any pre-existing duplicate OPEN rows (keeps
 * the earliest row per key, resolves the rest) so index creation
 * cannot fail on stock data.
 */
return new class extends Migration
{
    private const INDEX_NAME = 'suzu_ent_alerts_open_unique';

    public function up(): void
    {
        if (!Schema::hasTable('suzu_enterprise_inventory_alerts') || Schema::hasColumn('suzu_enterprise_inventory_alerts', 'open_unique_key')) {
            return;
        }

        $this->collapseDuplicateOpenAlerts();

        $driver = DB::connection()->getDriverName();
        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE suzu_enterprise_inventory_alerts ADD COLUMN open_unique_key VARCHAR(128) GENERATED ALWAYS AS (CASE WHEN status = 'OPEN' THEN CONCAT(COALESCE(kit_id, -1), ':', COALESCE(purpose_id, -1), ':', alert_type) ELSE NULL END) STORED");
        } else {
            DB::statement("ALTER TABLE suzu_enterprise_inventory_alerts ADD COLUMN open_unique_key VARCHAR(128) GENERATED ALWAYS AS (CASE WHEN status = 'OPEN' THEN COALESCE(kit_id, -1) || ':' || COALESCE(purpose_id, -1) || ':' || alert_type ELSE NULL END) STORED");
        }

        Schema::table('suzu_enterprise_inventory_alerts', function ($table) {
            $table->unique('open_unique_key', self::INDEX_NAME);
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('suzu_enterprise_inventory_alerts') || !Schema::hasColumn('suzu_enterprise_inventory_alerts', 'open_unique_key')) {
            return;
        }
        Schema::table('suzu_enterprise_inventory_alerts', function ($table) {
            $table->dropUnique(self::INDEX_NAME);
        });
        Schema::table('suzu_enterprise_inventory_alerts', function ($table) {
            // migration-guard: exempt - down() drops only the generated column this migration added; no row data is stored in it (it is derived from kit_id/purpose_id/alert_type/status) | approval: R2-P2-051 (F-P-12-29)
            $table->dropColumn('open_unique_key');
        });
    }

    private function collapseDuplicateOpenAlerts(): void
    {
        $seen = [];
        $rows = DB::table('suzu_enterprise_inventory_alerts')
            ->where('status', 'OPEN')
            ->orderBy('id')
            ->get(['id', 'kit_id', 'purpose_id', 'alert_type']);
        foreach ($rows as $row) {
            $key = ($row->kit_id ?? -1) . ':' . ($row->purpose_id ?? -1) . ':' . $row->alert_type;
            if (isset($seen[$key])) {
                DB::table('suzu_enterprise_inventory_alerts')
                    ->where('id', $row->id)
                    ->update(['status' => 'RESOLVED', 'resolved_at' => now()]);
            } else {
                $seen[$key] = true;
            }
        }
    }
};

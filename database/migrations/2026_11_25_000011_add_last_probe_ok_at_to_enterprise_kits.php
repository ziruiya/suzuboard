<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SB-ER-007: separate "last probe attempt" from "last probe PASS".
 *
 * EnterpriseInventoryHealthService::recordResult() used to stamp
 * last_probe_at on every outcome, so a kit whose probes kept failing
 * still looked freshly probed and stayed assignment-eligible. The
 * assignment freshness gate now reads last_probe_ok_at (only ever
 * stamped by a passing probe); last_probe_at remains the last attempt
 * for scheduling/display.
 *
 * Backfill: none. The original version stamped last_probe_ok_at from
 * last_probe_at for every kit with health_fail_count = 0
 * (R2-P2-003 (F-D-02-84)), but a zero failure counter does not prove a
 * probe ever passed — the counter can be reset and a kit may never
 * have passed at all — so inferred stamps let unproven kits through
 * the assignment freshness gate. All kits start unstamped and
 * re-qualify on their next genuinely passing probe, which the patrol
 * runs continuously.
 *
 * MySQL 5.7 self-check: single nullable DATETIME column, no index —
 * no 5.7 concerns.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('suzu_enterprise_inventory_kits')
            && !Schema::hasColumn('suzu_enterprise_inventory_kits', 'last_probe_ok_at')) {
            Schema::table('suzu_enterprise_inventory_kits', function (Blueprint $table) {
                $table->dateTime('last_probe_ok_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('suzu_enterprise_inventory_kits')
            && Schema::hasColumn('suzu_enterprise_inventory_kits', 'last_probe_ok_at')) {
            Schema::table('suzu_enterprise_inventory_kits', function (Blueprint $table) {
                // migration-guard: exempt - down() rollback drops column(s) added by up() (last_probe_ok_at); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
                $table->dropColumn('last_probe_ok_at');
            });
        }
    }
};

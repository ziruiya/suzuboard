<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TOPUP-PAID-20261212: traffic topup becomes a paid product
 * (¥10 per 100 GiB portion, owner ruling 2026-12-12). A topup order
 * (v2_order.type = Order::TYPE_TRAFFIC_TOPUP) snapshots how many
 * portions it buys in this column, so the grant delivered by
 * OrderService::open() is a fact about the order itself — never
 * re-derived from the (possibly later re-priced) order total.
 *
 * Nullable: every pre-existing order row keeps null, which is also
 * how non-topup orders are recognised by this column.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('v2_order')) {
            return;
        }
        // Idempotent (same discipline as the R3 topup migration): a
        // partial earlier run must be completable by re-running
        // migrate.
        if (!Schema::hasColumn('v2_order', 'topup_portions')) {
            Schema::table('v2_order', function (Blueprint $table) {
                $table->unsignedInteger('topup_portions')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_order')) {
            return;
        }
        if (Schema::hasColumn('v2_order', 'topup_portions')) {
            Schema::table('v2_order', function (Blueprint $table) {
                // migration-guard: exempt - down() rollback drops column added by up() (topup_portions); values are discarded on rollback by design | approval: PENDING-OWNER (TOPUP-PAID-20261212)
                $table->dropColumn('topup_portions');
            });
        }
    }
};

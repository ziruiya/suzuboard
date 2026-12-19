<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TOPUP-PAID-20261212: link every paid topup grant to the order that
 * paid for it. order_id carries the idempotency contract of the
 * money path: the UNIQUE index admits any number of NULLs (free-era
 * rows and test fixtures) but at most ONE grant record per order,
 * so a replayed payment callback or a retried order open can never
 * mint a second grant for the same payment — the service checks for
 * an existing record first, and the index is the database-level
 * backstop behind that check.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('v2_traffic_topups')) {
            return;
        }
        // Idempotent in both halves (same discipline as the R3
        // cycle_reset_count migration): DDL auto-commits on MySQL,
        // so a failure between the column and the index is a real
        // state and must be completable by re-running migrate.
        if (!Schema::hasColumn('v2_traffic_topups', 'order_id')) {
            Schema::table('v2_traffic_topups', function (Blueprint $table) {
                $table->unsignedBigInteger('order_id')->nullable();
            });
        }
        if (!Schema::hasIndex('v2_traffic_topups', 'v2_traffic_topups_order_id_unique')) {
            Schema::table('v2_traffic_topups', function (Blueprint $table) {
                $table->unique('order_id', 'v2_traffic_topups_order_id_unique');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_traffic_topups')) {
            return;
        }
        // Drop the index BEFORE the column (R3 lesson: dropping an
        // indexed column first can leave a same-named single-column
        // index behind and break a later up()).
        if (Schema::hasIndex('v2_traffic_topups', 'v2_traffic_topups_order_id_unique')) {
            Schema::table('v2_traffic_topups', function (Blueprint $table) {
                $table->dropIndex('v2_traffic_topups_order_id_unique');
            });
        }
        if (Schema::hasColumn('v2_traffic_topups', 'order_id')) {
            Schema::table('v2_traffic_topups', function (Blueprint $table) {
                // migration-guard: exempt - down() rollback drops column added by up() (order_id); values are discarded on rollback by design | approval: PENDING-OWNER (TOPUP-PAID-20261212)
                $table->dropColumn('order_id');
            });
        }
    }
};

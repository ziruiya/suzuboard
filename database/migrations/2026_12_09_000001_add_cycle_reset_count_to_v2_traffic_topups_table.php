<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TRAFFIC-TOPUP R3 (GPT MUSTFIX M-02-R1 / M-03-R1): record the cycle
 * identity of every claim — the user's reset_count at claim time.
 *
 * "Has this cycle's grant been claimed?" is then a fact about the
 * cycle itself, independent of the record's status: closing a record
 * (superseded by a plan cover, or deducted by settlement) no longer
 * erases the claim fact, and merely moving next_reset_at (admin edit,
 * `reset:traffic --force` recalculation) no longer mints a fresh
 * claim — only a real performReset(), which increments reset_count,
 * opens a new cycle. Two legal resets inside the same wall-clock
 * second still open two distinct cycles because reset_count is a
 * counter, not a timestamp.
 *
 * Nullable: rows written before R3 carry no snapshot; the service
 * falls back to the legacy anchor identity for those rows only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('v2_traffic_topups')) {
            return;
        }
        // Idempotent in both halves (R3 replica rollback drill): a
        // partial earlier run — DDL auto-commits on MySQL, so a
        // failure between the column and the index is a real state —
        // must be completable by simply running migrate again.
        if (!Schema::hasColumn('v2_traffic_topups', 'cycle_reset_count')) {
            Schema::table('v2_traffic_topups', function (Blueprint $table) {
                $table->unsignedBigInteger('cycle_reset_count')->nullable();
            });
        }
        if (!Schema::hasIndex('v2_traffic_topups', 'v2_traffic_topups_user_id_cycle_reset_count_index')) {
            Schema::table('v2_traffic_topups', function (Blueprint $table) {
                $table->index(['user_id', 'cycle_reset_count'], 'v2_traffic_topups_user_id_cycle_reset_count_index');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_traffic_topups')) {
            return;
        }
        // Drop the index BEFORE the column: on MySQL, dropping a
        // column that participates in a composite index only removes
        // the column from the index and leaves a same-named
        // single-column index behind, which then makes a later up()
        // fail with a duplicate key name (found by the R3 replica
        // rollback drill; the first cut of this migration had
        // exactly that defect).
        if (Schema::hasIndex('v2_traffic_topups', 'v2_traffic_topups_user_id_cycle_reset_count_index')) {
            Schema::table('v2_traffic_topups', function (Blueprint $table) {
                $table->dropIndex('v2_traffic_topups_user_id_cycle_reset_count_index');
            });
        }
        if (Schema::hasColumn('v2_traffic_topups', 'cycle_reset_count')) {
            Schema::table('v2_traffic_topups', function (Blueprint $table) {
                // migration-guard: exempt - down() rollback drops column(s) added by up() (cycle_reset_count); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
                $table->dropColumn('cycle_reset_count');
            });
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P3-007 / F-D-04-24: forward compensation for
 * 2026_12_18_000003_create_shard_audit_tables (executed migration,
 * never edited).
 *
 * Defect: v2_shard_move has no created_at column, and prepared_at
 * is nullable, so a move row can exist with no temporal anchor at
 * all and post-hoc audit cannot order it. The only production
 * creation path (ShardMoveService::prepare) does stamp
 * prepared_at, but the schema itself guarantees nothing.
 *
 * Compensation: add created_at (unsigned int unix time, the shard
 * tables' convention) and backfill it for existing rows from the
 * earliest lifecycle timestamp the row already carries
 * (prepared_at, then committed_at, then converged_at). Rows with
 * no lifecycle timestamp at all keep NULL - the value is declared
 * unknown, never fabricated. ShardMoveService::prepare stamps
 * created_at for new rows in the same change.
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation:
 *      v2_shard_move.prepared_at   -> created_at (first choice)
 *      v2_shard_move.committed_at  -> created_at (fallback)
 *      v2_shard_move.converged_at  -> created_at (fallback)
 *    No source column is altered or dropped; the backfill only
 *    fills rows where created_at is NULL, so re-running up() never
 *    overwrites a value written by the service.
 * 2. Assertions before drop: up() drops nothing.
 * 3. down() backfill: down() drops only the column this same
 *    migration installed; the backfilled values are discarded with
 *    it (they remain derivable from the lifecycle columns, which
 *    down() never touches).
 */
return new class extends Migration
{
    private const TABLE = 'v2_shard_move';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }
        if (!Schema::hasColumn(self::TABLE, 'created_at')) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unsignedInteger('created_at')->nullable();
            });
        }
        DB::table(self::TABLE)
            ->whereNull('created_at')
            ->update([
                'created_at' => DB::raw('COALESCE(prepared_at, committed_at, converged_at)'),
            ]);
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE) || !Schema::hasColumn(self::TABLE, 'created_at')) {
            return;
        }
        Schema::table(self::TABLE, function (Blueprint $table) {
            // migration-guard: exempt - down() drops only the column this same migration's up() installed; its values are derived from the retained lifecycle timestamp columns | approval: R2-P3-007 build note (fix-round2 batch, 2026-12-23)
            $table->dropColumn('created_at');
        });
    }
};

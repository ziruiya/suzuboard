<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P3-007 / F-D-04-38: forward compensation for
 * 2026_12_19_000001_create_pool_registry_tables (executed
 * migration, never edited).
 *
 * Defect: pool_cohort_members has no uniqueness at all. The live
 * service contract (CohortAssignmentService, Filing-1 note) is
 * stronger than a plain (cohort_id, user_id) unique would be: a
 * user may hold at most one ACTIVE membership (left_at IS NULL)
 * across ALL cohorts, while any number of historical (left) rows
 * for the same user / cohort pair must stay legal - a plain unique
 * on (cohort_id, user_id) would block a legitimate re-join after
 * leaving. The service enforces the contract with a check-then-act
 * exists() probe inside a transaction, which races under
 * concurrency.
 *
 * Compensation: the generated-column pattern of
 * 2026_12_18_000003. active_user_id is user_id while the row is
 * active and NULL once left_at is set; a UNIQUE index on it makes
 * the service contract a schema fact without touching history
 * rows. Users holding several active memberships abort the
 * migration BEFORE any DDL, with the offending user ids.
 * The 12-15 cohort size band is a cohort-level aggregate and is
 * NOT expressible as a row constraint; it stays with
 * CohortAssignmentService / PoolParams (recorded, not silently
 * dropped).
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: no rows copied or transformed; the
 *    generated column derives from (left_at, user_id) of the row.
 * 2. Assertions before drop: up() drops nothing; the duplicate
 *    precheck runs before the column / index DDL.
 * 3. down() backfill: down() drops only the unique index and the
 *    generated column this same migration installed; no membership
 *    row is touched in either direction.
 */
return new class extends Migration
{
    private const TABLE = 'pool_cohort_members';

    private const COLUMN = 'active_user_id';

    private const INDEX = 'pool_cohort_members_active_user_uq';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }
        if (Schema::hasColumn(self::TABLE, self::COLUMN)) {
            return;
        }

        $offenders = DB::table(self::TABLE)
            ->select('user_id')
            ->whereNull('left_at')
            ->groupBy('user_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('user_id');
        if ($offenders->isNotEmpty()) {
            throw new RuntimeException(
                'R2-P3-007/F-D-04-38: pool_cohort_members holds more than one active (left_at IS NULL) membership for user_id(s) '
                . $offenders->implode(', ')
                . '; resolve the duplicate memberships operationally before deploying. No schema has been changed.'
            );
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->unsignedInteger(self::COLUMN)->nullable()
                ->virtualAs('CASE WHEN left_at IS NULL THEN user_id ELSE NULL END');
        });
        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->unique(self::COLUMN, self::INDEX);
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE) || !Schema::hasColumn(self::TABLE, self::COLUMN)) {
            return;
        }
        if (Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropUnique(self::INDEX);
            });
        }
        Schema::table(self::TABLE, function (Blueprint $table) {
            // migration-guard: exempt - down() drops only the generated column this same migration's up() installed; it is derived from (left_at, user_id) and holds no source data | approval: R2-P3-007 build note (fix-round2 batch, 2026-12-23)
            $table->dropColumn(self::COLUMN);
        });
    }
};

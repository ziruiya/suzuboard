<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P3-007 / F-D-04-39: forward compensation for
 * 2026_12_19_000001_create_pool_registry_tables (executed
 * migration, never edited).
 *
 * Defect: the original file header declares "max 1 running batch
 * per parent domain" for pool_mint_batches, but the schema carries
 * only a plain (parent_domain_id, status) index. The application
 * guard (ReplenishmentService: exists-check, then create) is a
 * check-then-act race - two concurrent replenishments can both
 * pass the check and both sit in RUNNING.
 *
 * Compensation: the same generated-column pattern the shard
 * audit migration (2026_12_18_000003) already uses for its partial
 * uniqueness contract. running_parent_domain_id is
 * parent_domain_id while status='RUNNING' and NULL otherwise; a
 * UNIQUE index on it admits at most one RUNNING batch per domain
 * while any number of COMPLETED / FAILED rows coexist (NULLs never
 * collide). Existing multi-RUNNING domains abort the migration
 * BEFORE any DDL, with the offending domain ids.
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: no rows copied or transformed; the
 *    generated column is derived by the database from
 *    (status, parent_domain_id) of the same row.
 * 2. Assertions before drop: up() drops nothing; the duplicate
 *    precheck runs before the column / index DDL.
 * 3. down() backfill: down() drops only the unique index and the
 *    generated column this same migration installed; no batch row
 *    is touched in either direction.
 */
return new class extends Migration
{
    private const TABLE = 'pool_mint_batches';

    private const COLUMN = 'running_parent_domain_id';

    private const INDEX = 'pool_mint_batches_running_domain_uq';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }
        if (Schema::hasColumn(self::TABLE, self::COLUMN)) {
            return;
        }

        $offenders = DB::table(self::TABLE)
            ->select('parent_domain_id')
            ->where('status', 'RUNNING')
            ->groupBy('parent_domain_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('parent_domain_id');
        if ($offenders->isNotEmpty()) {
            throw new RuntimeException(
                'R2-P3-007/F-D-04-39: pool_mint_batches holds more than one RUNNING batch for parent_domain_id(s) '
                . $offenders->implode(', ')
                . '; resolve the concurrent batches operationally before deploying. No schema has been changed.'
            );
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->unsignedInteger(self::COLUMN)->nullable()
                ->virtualAs("CASE WHEN status = 'RUNNING' THEN parent_domain_id ELSE NULL END");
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
            // migration-guard: exempt - down() drops only the generated column this same migration's up() installed; it is derived from (status, parent_domain_id) and holds no source data | approval: R2-P3-007 build note (fix-round2 batch, 2026-12-23)
            $table->dropColumn(self::COLUMN);
        });
    }
};

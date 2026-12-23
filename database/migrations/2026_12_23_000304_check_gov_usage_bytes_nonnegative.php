<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P3-006 / F-D-03-16: forward compensation for
 * 2026_11_28_000004_create_suzu_gov_usage_projection (executed
 * migration, never edited).
 *
 * Defect: suzu_gov_usage_events.bytes_up / bytes_down are signed
 * bigInteger with no non-negative constraint; a negative byte
 * event could be stored and would then be summed by the
 * projection / rolling-window readers, silently reducing a
 * user's accounted usage. The only writer
 * (GovUsageProjector::projectBatch) stores real pre-multiplier
 * byte counts or applied traffic deltas - both non-negative by
 * domain - so a schema-level floor of zero matches the writer
 * contract.
 *
 * Compensation: a CHECK (bytes_up >= 0 AND bytes_down >= 0) is
 * installed forward. MySQL gets a real CHECK constraint; SQLite
 * (test environment) has no ALTER TABLE ADD CONSTRAINT, so the
 * same predicate is enforced with BEFORE INSERT / BEFORE UPDATE
 * triggers using RAISE(ABORT). Any other driver aborts loudly
 * instead of silently skipping (the F-D-03-33 failure mode is not
 * repeated in new code). Existing negative rows abort the
 * migration BEFORE any DDL, with the offending count.
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: no copy, no transform, no writes
 *    to existing rows - a constraint install only.
 * 2. Assertions before drop: up() drops nothing; the negative-row
 *    precheck runs before the constraint DDL.
 * 3. down() backfill: down() removes only the constraint /
 *    triggers this migration itself installed; no data is
 *    touched in either direction.
 */
return new class extends Migration
{
    private const TABLE = 'suzu_gov_usage_events';

    private const NAME = 'suzu_gov_usage_bytes_nonneg';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        $negative = DB::table(self::TABLE)
            ->where('bytes_up', '<', 0)
            ->orWhere('bytes_down', '<', 0)
            ->count();
        if ($negative > 0) {
            throw new RuntimeException(
                "R2-P3-006/F-D-03-16: {$negative} suzu_gov_usage_events row(s) hold negative bytes_up/bytes_down; "
                . 'correct or retire them operationally before deploying. No schema has been changed.'
            );
        }

        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'mysql') {
            DB::statement('ALTER TABLE `suzu_gov_usage_events` ADD CONSTRAINT `' . self::NAME . '` CHECK (bytes_up >= 0 AND bytes_down >= 0)');
        } elseif ($driver === 'sqlite') {
            DB::statement("CREATE TRIGGER `" . self::NAME . "_ins` BEFORE INSERT ON `suzu_gov_usage_events` FOR EACH ROW WHEN NEW.bytes_up < 0 OR NEW.bytes_down < 0 BEGIN SELECT RAISE(ABORT, 'suzu_gov_usage_bytes_nonneg violated'); END");
            DB::statement("CREATE TRIGGER `" . self::NAME . "_upd` BEFORE UPDATE ON `suzu_gov_usage_events` FOR EACH ROW WHEN NEW.bytes_up < 0 OR NEW.bytes_down < 0 BEGIN SELECT RAISE(ABORT, 'suzu_gov_usage_bytes_nonneg violated'); END");
        } else {
            throw new RuntimeException(
                "R2-P3-006/F-D-03-16: unsupported database driver '{$driver}' for the non-negative bytes check; refusing to silently skip."
            );
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'mysql') {
            // migration-guard: exempt - down() drops only the CHECK constraint this same migration's up() installed; it destroys no rows or columns | approval: R2-P3-006 build note (fix-round2 batch, 2026-12-23)
            DB::statement('ALTER TABLE `suzu_gov_usage_events` DROP CHECK `' . self::NAME . '`');
        } elseif ($driver === 'sqlite') {
            // migration-guard: exempt - down() drops only the triggers this same migration's up() installed; they destroy no rows or columns | approval: R2-P3-006 build note (fix-round2 batch, 2026-12-23)
            DB::statement('DROP TRIGGER IF EXISTS `' . self::NAME . '_ins`');
            // migration-guard: exempt - down() drops only the triggers this same migration's up() installed; they destroy no rows or columns | approval: R2-P3-006 build note (fix-round2 batch, 2026-12-23)
            DB::statement('DROP TRIGGER IF EXISTS `' . self::NAME . '_upd`');
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P3-006 / F-D-03-20: forward compensation for
 * 2026_11_29_000001_ent_r1_recovery (executed migration, never
 * edited).
 *
 * Defect: suzu_enterprise_recovery_attempts.outcome is a free
 * string(8) carrying the round state machine; the only guard was
 * a column comment, so a misspelled or out-of-set value could be
 * stored (or silently truncated) with no schema-level guarantee.
 *
 * Compensation: a CHECK installs the closed value set forward.
 * The set is taken from the live writer's model constants
 * (EnterpriseRecoveryAttempt): PENDING, PASS, FAIL and DEFERRED
 * (ENT-PROBE-01 added DEFERRED after the audited migration was
 * written - the audit receipt's PENDING|PASS|FAIL list is
 * incomplete against current code, and constraining to the
 * receipt's three values would reject a legitimate live outcome).
 * MySQL gets a real CHECK constraint; SQLite gets equivalent
 * BEFORE INSERT / BEFORE UPDATE RAISE(ABORT) triggers; any other
 * driver aborts loudly. Existing out-of-set rows abort the
 * migration BEFORE any DDL, listed by value.
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: no copy, no transform - a
 *    constraint install only.
 * 2. Assertions before drop: up() drops nothing; the offender
 *    precheck runs before the constraint DDL.
 * 3. down() backfill: down() removes only the constraint /
 *    triggers this migration itself installed; no data touched.
 */
return new class extends Migration
{
    private const TABLE = 'suzu_enterprise_recovery_attempts';

    private const NAME = 'suzu_ent_recovery_outcome_ck';

    private const VALUES = ['PENDING', 'PASS', 'FAIL', 'DEFERRED'];

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE) || !Schema::hasColumn(self::TABLE, 'outcome')) {
            return;
        }

        $offenders = DB::table(self::TABLE)
            ->selectRaw('outcome, COUNT(*) as row_count')
            ->whereNotIn('outcome', self::VALUES)
            ->groupBy('outcome')
            ->orderBy('outcome')
            ->get();
        if ($offenders->isNotEmpty()) {
            $summary = $offenders
                ->map(fn ($row) => "'" . $row->outcome . "' x" . $row->row_count)
                ->implode(', ');
            throw new RuntimeException(
                'R2-P3-006/F-D-03-20: suzu_enterprise_recovery_attempts holds outcome values outside '
                . '{PENDING, PASS, FAIL, DEFERRED} (' . $summary . '); correct them operationally before deploying. No schema has been changed.'
            );
        }

        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE `suzu_enterprise_recovery_attempts` ADD CONSTRAINT `" . self::NAME . "` CHECK (outcome IN ('PENDING', 'PASS', 'FAIL', 'DEFERRED'))");
        } elseif ($driver === 'sqlite') {
            DB::statement("CREATE TRIGGER `" . self::NAME . "_ins` BEFORE INSERT ON `suzu_enterprise_recovery_attempts` FOR EACH ROW WHEN NEW.outcome NOT IN ('PENDING', 'PASS', 'FAIL', 'DEFERRED') BEGIN SELECT RAISE(ABORT, 'suzu_ent_recovery_outcome_ck violated'); END");
            DB::statement("CREATE TRIGGER `" . self::NAME . "_upd` BEFORE UPDATE ON `suzu_enterprise_recovery_attempts` FOR EACH ROW WHEN NEW.outcome NOT IN ('PENDING', 'PASS', 'FAIL', 'DEFERRED') BEGIN SELECT RAISE(ABORT, 'suzu_ent_recovery_outcome_ck violated'); END");
        } else {
            throw new RuntimeException(
                "R2-P3-006/F-D-03-20: unsupported database driver '{$driver}' for the outcome check; refusing to silently skip."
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
            DB::statement('ALTER TABLE `suzu_enterprise_recovery_attempts` DROP CHECK `' . self::NAME . '`');
        } elseif ($driver === 'sqlite') {
            // migration-guard: exempt - down() drops only the triggers this same migration's up() installed; they destroy no rows or columns | approval: R2-P3-006 build note (fix-round2 batch, 2026-12-23)
            DB::statement('DROP TRIGGER IF EXISTS `' . self::NAME . '_ins`');
            // migration-guard: exempt - down() drops only the triggers this same migration's up() installed; they destroy no rows or columns | approval: R2-P3-006 build note (fix-round2 batch, 2026-12-23)
            DB::statement('DROP TRIGGER IF EXISTS `' . self::NAME . '_upd`');
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * fix-round2 rework R6 / F-D-03-03 restoration: forward compensation
 * for 2026_11_26_000013_create_suzu_commission_withdrawals (executed
 * migration, never edited) as rebuilt by
 * 2026_12_23_000301_encrypt_commission_withdrawal_account (executed
 * migration, never edited).
 *
 * Defect (proven by stepwise probe on the merged migration chain,
 * 2026-12-28): 000013 installs the withdrawal positivity guard -
 * CHECK (amount_cents > 0) inline in its SQLite CREATE TABLE and by
 * ALTER on MySQL. 000301 then widens `account` to TEXT with
 * ->change(); on SQLite Laravel rebuilds the table from the
 * introspected column list, and the table-level CHECK does not
 * survive the rebuild. After the full merged chain the SQLite DDL
 * for suzu_commission_withdrawals contains no CHECK and an INSERT
 * with amount_cents = 0 is accepted - the F-D-03-03 pin is dead in
 * the combined tree even though every individual migration reads
 * correctly. On MySQL the same ->change() is a MODIFY COLUMN and
 * preserves CHECK constraints, so the loss is SQLite-shaped; the
 * MySQL arm below still installs the constraint when (and only
 * when) it is missing, so the guard is verified, not assumed.
 *
 * Compensation: the positivity guard is re-installed forward under
 * its original constraint name. MySQL gets the real CHECK; SQLite
 * (no ALTER TABLE ADD CONSTRAINT) gets BEFORE INSERT / BEFORE
 * UPDATE triggers using RAISE(ABORT) - the enforcement form the
 * F-D-03 check-compensation migrations (000304-000306) already
 * established in this directory. Existing non-positive rows abort
 * the migration BEFORE any DDL, with the offending count. Any other
 * driver aborts loudly instead of silently skipping.
 *
 * MySQL 5.7 correction (fix-round2 deployment-blocker fix,
 * 2026-12-28): a CHECK constraint is parsed and silently DISCARDED
 * by MySQL < 8.0.16 - on the production engine (5.7.44) the MySQL
 * arm as originally written installed nothing at all (behavioral
 * probe: an amount_cents = 0 INSERT was accepted and
 * information_schema showed no constraint). The MySQL arm therefore
 * ALSO installs BEFORE INSERT / BEFORE UPDATE triggers that SIGNAL
 * SQLSTATE '45000' on violation, so the guard is real on 5.7 and
 * 8.0 alike; on 8.0 the CHECK and the triggers coexist and reject
 * identically. down() removes both, and only drops the CHECK when
 * it actually exists (5.7 has no DROP CHECK syntax to offer).
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: no copy, no transform, no writes
 *    to existing rows - a constraint install only.
 * 2. Assertions before drop: up() drops nothing; the
 *    non-positive-row precheck runs before the constraint DDL.
 * 3. down() backfill: down() removes only the constraint /
 *    triggers this migration itself installed; no data is
 *    touched in either direction.
 */
return new class extends Migration
{
    private const TABLE = 'suzu_commission_withdrawals';

    private const NAME = 'suzu_commission_withdrawals_amount_positive';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        $nonPositive = DB::table(self::TABLE)
            ->where('amount_cents', '<=', 0)
            ->count();
        if ($nonPositive > 0) {
            throw new RuntimeException(
                "fix-round2 R6/F-D-03-03: {$nonPositive} suzu_commission_withdrawals row(s) hold amount_cents <= 0; "
                . 'correct or retire them operationally before deploying. No schema has been changed.'
            );
        }

        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'mysql') {
            $exists = DB::selectOne(
                'SELECT COUNT(*) AS c FROM information_schema.TABLE_CONSTRAINTS '
                . 'WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = \'CHECK\'',
                [self::TABLE, self::NAME]
            );
            if ((int) ($exists->c ?? 0) === 0) {
                DB::statement('ALTER TABLE `suzu_commission_withdrawals` ADD CONSTRAINT `' . self::NAME . '` CHECK (amount_cents > 0)');
            }
            // MySQL < 8.0.16 discards the CHECK above at parse time, so
            // the guard is ALSO installed as SIGNAL triggers - the
            // enforcement form the SQLite arm below uses. Idempotent
            // by trigger name; on 8.0 both layers coexist.
            $triggers = collect(DB::select(
                'SELECT TRIGGER_NAME AS name FROM information_schema.TRIGGERS '
                . 'WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = ? AND TRIGGER_NAME IN (?, ?)',
                [self::TABLE, self::NAME . '_ins', self::NAME . '_upd']
            ))->pluck('name')->all();
            if (!in_array(self::NAME . '_ins', $triggers, true)) {
                DB::statement("CREATE TRIGGER `" . self::NAME . "_ins` BEFORE INSERT ON `" . self::TABLE . "` FOR EACH ROW BEGIN IF NEW.amount_cents <= 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'suzu_commission_withdrawals_amount_positive violated'; END IF; END");
            }
            if (!in_array(self::NAME . '_upd', $triggers, true)) {
                DB::statement("CREATE TRIGGER `" . self::NAME . "_upd` BEFORE UPDATE ON `" . self::TABLE . "` FOR EACH ROW BEGIN IF NEW.amount_cents <= 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'suzu_commission_withdrawals_amount_positive violated'; END IF; END");
            }
        } elseif ($driver === 'sqlite') {
            $existing = collect(DB::select(
                "SELECT name FROM sqlite_master WHERE type = 'trigger' AND tbl_name = ? AND name IN (?, ?)",
                [self::TABLE, self::NAME . '_ins', self::NAME . '_upd']
            ))->pluck('name')->all();
            if (!in_array(self::NAME . '_ins', $existing, true)) {
                DB::statement("CREATE TRIGGER `" . self::NAME . "_ins` BEFORE INSERT ON `suzu_commission_withdrawals` FOR EACH ROW WHEN NEW.amount_cents <= 0 BEGIN SELECT RAISE(ABORT, 'suzu_commission_withdrawals_amount_positive violated'); END");
            }
            if (!in_array(self::NAME . '_upd', $existing, true)) {
                DB::statement("CREATE TRIGGER `" . self::NAME . "_upd` BEFORE UPDATE ON `suzu_commission_withdrawals` FOR EACH ROW WHEN NEW.amount_cents <= 0 BEGIN SELECT RAISE(ABORT, 'suzu_commission_withdrawals_amount_positive violated'); END");
            }
        } else {
            throw new RuntimeException(
                "fix-round2 R6/F-D-03-03: unsupported database driver '{$driver}' for the withdrawal amount check; refusing to silently skip."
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
            // migration-guard: exempt - down() drops only the triggers this same migration's up() installed; they destroy no rows or columns | approval: fix-round2 deployment-blocker fix (2026-12-28)
            DB::statement('DROP TRIGGER IF EXISTS `' . self::NAME . '_ins`');
            // migration-guard: exempt - down() drops only the triggers this same migration's up() installed; they destroy no rows or columns | approval: fix-round2 deployment-blocker fix (2026-12-28)
            DB::statement('DROP TRIGGER IF EXISTS `' . self::NAME . '_upd`');
            $exists = DB::selectOne(
                'SELECT COUNT(*) AS c FROM information_schema.TABLE_CONSTRAINTS '
                . 'WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = \'CHECK\'',
                [self::TABLE, self::NAME]
            );
            if ((int) ($exists->c ?? 0) > 0) {
                // migration-guard: exempt - down() drops only the CHECK constraint this same migration's up() installed (or verified); it destroys no rows or columns | approval: fix-round2 rework R6 chief-review disposition (2026-12-28)
                DB::statement('ALTER TABLE `suzu_commission_withdrawals` DROP CHECK `' . self::NAME . '`');
            }
        } elseif ($driver === 'sqlite') {
            // migration-guard: exempt - down() drops only the triggers this same migration's up() installed; they destroy no rows or columns | approval: fix-round2 rework R6 chief-review disposition (2026-12-28)
            DB::statement('DROP TRIGGER IF EXISTS `' . self::NAME . '_ins`');
            // migration-guard: exempt - down() drops only the triggers this same migration's up() installed; they destroy no rows or columns | approval: fix-round2 rework R6 chief-review disposition (2026-12-28)
            DB::statement('DROP TRIGGER IF EXISTS `' . self::NAME . '_upd`');
        }
    }
};

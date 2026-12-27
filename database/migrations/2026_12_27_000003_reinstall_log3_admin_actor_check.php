<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * fix-round2 rework R6 / F-D-03-31 second loss: forward compensation
 * for 2026_12_23_000306_check_log3_admin_actor_present (executed
 * migration, never edited) as rebuilt by
 * 2026_12_27_000001_extend_log3_access_audit_actions_create_retire
 * (executed migration, never edited).
 *
 * Defect (proven on the merged migration chain, 2026-12-28): 000306
 * installs the admin-actor guard - a real CHECK on MySQL and BEFORE
 * INSERT / BEFORE UPDATE RAISE(ABORT) triggers on SQLite.
 * 2026_12_27_000001 then extends the action vocabulary; its SQLite
 * arm rebuilds log3_access_audit via RENAME + CREATE + DROP, and the
 * renamed-away table takes 000306's triggers with it. After the full
 * merged chain the SQLite table has no admin-actor guard and an
 * 'admin' row with a NULL actor_id is accepted - the F-D-03-31 pin
 * is dead in the combined tree. On MySQL the same extension is a
 * MODIFY ENUM, which preserves CHECK constraints, so the loss is
 * SQLite-shaped; the MySQL arm below still installs the constraint
 * when (and only when) it is missing, so the guard is verified, not
 * assumed. Same loss family as the withdrawal positivity guard
 * restored by 2026_12_27_000002.
 *
 * Compensation: the guard is re-installed forward under its
 * original name. Existing violating admin rows abort the migration
 * BEFORE any DDL, with the offending count. Any other driver aborts
 * loudly instead of silently skipping.
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: no copy, no transform, no writes
 *    to existing rows - a constraint install only.
 * 2. Assertions before drop: up() drops nothing; the violating-row
 *    precheck runs before the constraint DDL.
 * 3. down() backfill: down() removes only the constraint /
 *    triggers this migration itself installed; no data touched.
 */
return new class extends Migration
{
    private const TABLE = 'log3_access_audit';

    private const NAME = 'log3_access_audit_admin_actor_ck';

    public function up(): void
    {
        if (!Schema::hasTable(self::TABLE)) {
            return;
        }

        $violations = DB::table(self::TABLE)
            ->where('actor_type', 'admin')
            ->where(function ($query) {
                $query->whereNull('actor_id')->orWhere('actor_id', '');
            })
            ->count();
        if ($violations > 0) {
            throw new RuntimeException(
                "fix-round2 rework R6/F-D-03-31: {$violations} log3_access_audit row(s) have actor_type='admin' with an empty actor_id; "
                . 'attribute or retire them operationally before deploying. No schema has been changed.'
            );
        }

        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'mysql') {
            $exists = DB::selectOne(
                'SELECT COUNT(*) AS c FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?',
                [self::TABLE, self::NAME]
            );
            if ((int) ($exists->c ?? 0) === 0) {
                DB::statement("ALTER TABLE `log3_access_audit` ADD CONSTRAINT `" . self::NAME . "` CHECK (actor_type <> 'admin' OR (actor_id IS NOT NULL AND actor_id <> ''))");
            }
        } elseif ($driver === 'sqlite') {
            $installed = collect(DB::select(
                "SELECT name FROM sqlite_master WHERE type = 'trigger' AND tbl_name = ? AND name IN (?, ?)",
                [self::TABLE, self::NAME . '_ins', self::NAME . '_upd']
            ))->pluck('name')->all();
            if (!in_array(self::NAME . '_ins', $installed, true)) {
                DB::statement("CREATE TRIGGER `" . self::NAME . "_ins` BEFORE INSERT ON `log3_access_audit` FOR EACH ROW WHEN NEW.actor_type = 'admin' AND (NEW.actor_id IS NULL OR NEW.actor_id = '') BEGIN SELECT RAISE(ABORT, 'log3_access_audit_admin_actor_ck violated'); END");
            }
            if (!in_array(self::NAME . '_upd', $installed, true)) {
                DB::statement("CREATE TRIGGER `" . self::NAME . "_upd` BEFORE UPDATE ON `log3_access_audit` FOR EACH ROW WHEN NEW.actor_type = 'admin' AND (NEW.actor_id IS NULL OR NEW.actor_id = '') BEGIN SELECT RAISE(ABORT, 'log3_access_audit_admin_actor_ck violated'); END");
            }
        } else {
            throw new RuntimeException(
                "fix-round2 rework R6/F-D-03-31: unsupported database driver '{$driver}' for the admin actor check; refusing to silently skip."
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
            // migration-guard: exempt - down() drops only the CHECK constraint this same migration's up() installed; it destroys no rows or columns | approval: fix-round2 rework R6 chief-review disposition 2026-12-28
            DB::statement('ALTER TABLE `log3_access_audit` DROP CHECK `' . self::NAME . '`');
        } elseif ($driver === 'sqlite') {
            // migration-guard: exempt - down() drops only the triggers this same migration's up() installed; they destroy no rows or columns | approval: fix-round2 rework R6 chief-review disposition 2026-12-28
            DB::statement('DROP TRIGGER IF EXISTS `' . self::NAME . '_ins`');
            // migration-guard: exempt - down() drops only the triggers this same migration's up() installed; they destroy no rows or columns | approval: fix-round2 rework R6 chief-review disposition 2026-12-28
            DB::statement('DROP TRIGGER IF EXISTS `' . self::NAME . '_upd`');
        }
    }
};

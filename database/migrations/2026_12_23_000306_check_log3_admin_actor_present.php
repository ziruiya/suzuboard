<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P3-006 / F-D-03-31: forward compensation for
 * 2026_12_02_000002_create_log3_destlog_evidence (executed
 * migration, never edited).
 *
 * Defect: log3_access_audit.actor_id is nullable for every
 * actor_type, so a row with actor_type='admin' can be stored
 * with no principal at all - the evidence-access audit trail can
 * contain anonymous admin actions and the attribution chain
 * breaks. (Live admin writers do supply the id:
 * Log3WorkbenchController and Log3InvestigationController pass
 * the authenticated admin id; agent rows pass the machine id and
 * system rows pass a fixed label, so only the admin case needs
 * the guarantee.)
 *
 * Compensation: a conditional CHECK installs the rule forward -
 * an admin row must carry a non-null, non-empty actor_id; agent
 * and system rows are unconstrained by this rule. MySQL gets a
 * real CHECK constraint; SQLite gets equivalent BEFORE INSERT /
 * BEFORE UPDATE RAISE(ABORT) triggers; any other driver aborts
 * loudly. Existing violating admin rows abort the migration
 * BEFORE any DDL, with their count.
 *
 * Header answers (database/migrations/README.md checklist):
 * 1. Copy field reconciliation: no copy, no transform - a
 *    constraint install only.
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
                "R2-P3-006/F-D-03-31: {$violations} log3_access_audit row(s) have actor_type='admin' with an empty actor_id; "
                . 'attribute or retire them operationally before deploying. No schema has been changed.'
            );
        }

        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE `log3_access_audit` ADD CONSTRAINT `" . self::NAME . "` CHECK (actor_type <> 'admin' OR (actor_id IS NOT NULL AND actor_id <> ''))");
        } elseif ($driver === 'sqlite') {
            DB::statement("CREATE TRIGGER `" . self::NAME . "_ins` BEFORE INSERT ON `log3_access_audit` FOR EACH ROW WHEN NEW.actor_type = 'admin' AND (NEW.actor_id IS NULL OR NEW.actor_id = '') BEGIN SELECT RAISE(ABORT, 'log3_access_audit_admin_actor_ck violated'); END");
            DB::statement("CREATE TRIGGER `" . self::NAME . "_upd` BEFORE UPDATE ON `log3_access_audit` FOR EACH ROW WHEN NEW.actor_type = 'admin' AND (NEW.actor_id IS NULL OR NEW.actor_id = '') BEGIN SELECT RAISE(ABORT, 'log3_access_audit_admin_actor_ck violated'); END");
        } else {
            throw new RuntimeException(
                "R2-P3-006/F-D-03-31: unsupported database driver '{$driver}' for the admin actor check; refusing to silently skip."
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
            DB::statement('ALTER TABLE `log3_access_audit` DROP CHECK `' . self::NAME . '`');
        } elseif ($driver === 'sqlite') {
            // migration-guard: exempt - down() drops only the triggers this same migration's up() installed; they destroy no rows or columns | approval: R2-P3-006 build note (fix-round2 batch, 2026-12-23)
            DB::statement('DROP TRIGGER IF EXISTS `' . self::NAME . '_ins`');
            // migration-guard: exempt - down() drops only the triggers this same migration's up() installed; they destroy no rows or columns | approval: R2-P3-006 build note (fix-round2 batch, 2026-12-23)
            DB::statement('DROP TRIGGER IF EXISTS `' . self::NAME . '_upd`');
        }
    }
};

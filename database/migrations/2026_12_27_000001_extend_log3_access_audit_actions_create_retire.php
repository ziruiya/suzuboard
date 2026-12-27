<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    // R2-P2-045 (P-06) Log3InvestigationController writes the audit
    // actions 'create' and 'retire' for entry-mapping lifecycle rows,
    // but the log3_access_audit action vocabulary owned by migration
    // 2026_12_02_000003 never included them (its companion stub 000004
    // defers to 000003 and adds nothing). On MySQL the ENUM rejects the
    // insert and on SQLite the CHECK constraint does, so storing or
    // retiring an entry mapping fails with a 500. Extend the vocabulary
    // here (000003/000004 have already run wherever LOG-3 is deployed,
    // so the extension must land as a new migration, not an edit).
    private const ACTIONS_BEFORE = ['issue', 'view', 'extend', 'delete', 'ingest', 'ack', 'cleanup', 'adjudicate', 'rule-write', 'audit-read'];
    private const ACTIONS_AFTER = ['issue', 'view', 'extend', 'delete', 'ingest', 'ack', 'cleanup', 'adjudicate', 'rule-write', 'audit-read', 'create', 'retire'];

    public function up(): void
    {
        if (!Schema::hasTable('log3_access_audit')) {
            return;
        }
        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE log3_access_audit MODIFY action ENUM('" . implode("','", self::ACTIONS_AFTER) . "') NOT NULL");
        }
        if ($driver === 'sqlite') {
            $this->rebuildSqlite(self::ACTIONS_AFTER, 'log3_access_audit_x1');
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('log3_access_audit')
            && DB::table('log3_access_audit')->whereIn('action', ['create', 'retire'])->exists()) {
            throw new \RuntimeException(
                'Refusing to roll back LOG-3 audit actions: create or retire history exists.'
            );
        }
        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE log3_access_audit MODIFY action ENUM('" . implode("','", self::ACTIONS_BEFORE) . "') NOT NULL");
        }
        if ($driver === 'sqlite') {
            $this->rebuildSqlite(self::ACTIONS_BEFORE, 'log3_access_audit_x2');
        }
    }

    private function rebuildSqlite(array $actions, string $backup): void
    {
        $in = "'" . implode("','", $actions) . "'";
        DB::statement("ALTER TABLE log3_access_audit RENAME TO {$backup}");
        DB::statement("CREATE TABLE log3_access_audit (
            id integer primary key autoincrement not null,
            actor_type varchar check(actor_type in ('admin','agent','system','operator')) not null,
            actor_id varchar,
            action varchar check(action in ({$in})) not null,
            target_type varchar not null,
            target_id varchar not null,
            scope text,
            reason text,
            created_at datetime not null
        )");
        DB::statement('INSERT INTO log3_access_audit (id,actor_type,actor_id,action,target_type,target_id,scope,reason,created_at)
            SELECT id,actor_type,actor_id,action,target_type,target_id,scope,reason,created_at FROM ' . $backup);
        // migration-guard: exempt - SQLite rebuild path: rows are copied into the rebuilt table before the renamed backup table is dropped | approval: R2 rework batch R2 (chief-review REJECT remediation, 2026-12-27)
        DB::statement("DROP TABLE {$backup}");
        DB::statement('CREATE INDEX log3_audit_action_time_idx ON log3_access_audit(action,created_at)');
        DB::statement('CREATE INDEX log3_audit_target_idx ON log3_access_audit(target_type,target_id)');
    }
};

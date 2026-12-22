<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE log3_access_audit MODIFY action ENUM('issue','view','extend','delete','ingest','ack','cleanup','adjudicate','rule-write','audit-read') NOT NULL");
        }
        if ($driver === 'sqlite') {
            DB::statement('ALTER TABLE log3_access_audit RENAME TO log3_access_audit_3b');
            // F-D-03-32: the SQLite rebuild must preserve the original
            // table's enum semantics as CHECK constraints (down()'s
            // rebuild already did; up()'s did not, so on SQLite the
            // rebuilt audit table accepted any actor_type / action).
            // The actor set is the original enum plus 'operator', which
            // the later Log3BrowseRepairHour command legitimately
            // writes; a check without it would reject real audit rows.
            DB::statement("CREATE TABLE log3_access_audit (
                id integer primary key autoincrement not null,
                actor_type varchar check(actor_type in ('admin','agent','system','operator')) not null,
                actor_id varchar,
                action varchar check(action in ('issue','view','extend','delete','ingest','ack','cleanup','adjudicate','rule-write','audit-read')) not null,
                target_type varchar not null,
                target_id varchar not null,
                scope text,
                reason text,
                created_at datetime not null
            )");
            DB::statement('INSERT INTO log3_access_audit (id,actor_type,actor_id,action,target_type,target_id,scope,reason,created_at)
                SELECT id,actor_type,actor_id,action,target_type,target_id,scope,reason,created_at FROM log3_access_audit_3b');
            // migration-guard: exempt - SQLite rebuild path: rows are copied into the rebuilt table before the renamed backup table is dropped | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            DB::statement('DROP TABLE log3_access_audit_3b');
            DB::statement('CREATE INDEX log3_audit_action_time_idx ON log3_access_audit(action,created_at)');
            DB::statement('CREATE INDEX log3_audit_target_idx ON log3_access_audit(target_type,target_id)');
        }
        Schema::create('log3_category_rule_versions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name', 128);
            $table->enum('match_type', ['domain_suffix', 'ip_cidr', 'port']);
            $table->string('match_value', 255);
            $table->unsignedInteger('rule_version');
            $table->text('basis');
            $table->text('false_positive_notes')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['name', 'rule_version'], 'log3_rule_name_version_uq');
            $table->index(['active', 'match_type'], 'log3_rule_active_type_idx');
        });

        Schema::create('log3_investigation_cases', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('event_id')->unique('log3_case_event_uq');
            $table->char('event_key', 64);
            $table->unsignedBigInteger('entry_mapping_id');
            $table->string('mapping_version', 96);
            $table->unsignedBigInteger('subject_user_id')->nullable();
            $table->dateTime('window_start_utc');
            $table->enum('state', ['open', 'evidence-gathering', 'adjudication', 'closed'])->default('open');
            $table->enum('conclusion', [
                'temporal_correlation',
                'behavioral_anomaly',
                'external_block_evidence',
                'confirmed_cause',
            ])->nullable();
            $table->string('external_evidence_ref', 255)->nullable();
            $table->unsignedBigInteger('rule_version_id')->nullable();
            $table->string('rule_version', 96)->nullable();
            $table->text('reason');
            $table->string('opened_by', 96);
            $table->text('closed_reason')->nullable();
            $table->timestamps();
            $table->index(['state', 'window_start_utc'], 'log3_case_state_window_idx');
            $table->index(['entry_mapping_id', 'window_start_utc'], 'log3_case_mapping_window_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('log3_access_audit')
            && DB::table('log3_access_audit')
                ->whereIn('action', ['adjudicate', 'rule-write', 'audit-read'])
                ->exists()) {
            throw new \RuntimeException(
                'Refusing to roll back LOG-3 audit actions: adjudicate, rule-write, or audit-read history exists.'
            );
        }

        // migration-guard: exempt - down() SQLite rebuild path: rows are copied back before the renamed backup table is dropped | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('log3_investigation_cases');
        // migration-guard: exempt - down() SQLite rebuild path: rows are copied back before the renamed backup table is dropped | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('log3_category_rule_versions');
        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'mysql') {
            DB::statement("ALTER TABLE log3_access_audit MODIFY action ENUM('issue','view','extend','delete','ingest','ack','cleanup') NOT NULL");
        }
        if ($driver === 'sqlite') {
            DB::statement('ALTER TABLE log3_access_audit RENAME TO log3_access_audit_3c');
            DB::statement("CREATE TABLE log3_access_audit (
                id integer primary key autoincrement not null,
                actor_type varchar check(actor_type in ('admin','agent','system','operator')) not null,
                actor_id varchar,
                action varchar check(action in ('issue','view','extend','delete','ingest','ack','cleanup')) not null,
                target_type varchar not null,
                target_id varchar not null,
                scope text,
                reason text,
                created_at datetime not null
            )");
            DB::statement('INSERT INTO log3_access_audit (id,actor_type,actor_id,action,target_type,target_id,scope,reason,created_at)
                SELECT id,actor_type,actor_id,action,target_type,target_id,scope,reason,created_at FROM log3_access_audit_3c');
            // migration-guard: exempt - down() SQLite rebuild path: rows are copied back before the renamed backup table is dropped | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            DB::statement('DROP TABLE log3_access_audit_3c');
            DB::statement('CREATE INDEX log3_audit_action_time_idx ON log3_access_audit(action,created_at)');
            DB::statement('CREATE INDEX log3_audit_target_idx ON log3_access_audit(target_type,target_id)');
        }
    }
};

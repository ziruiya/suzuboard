<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ENT-R2: own-relay entry migration support.
 *
 * - suzu_enterprise_entry_bindings: the frozen node-level entry binding
 *   table (kit + role -> relay machine / relay rule / ingress port /
 *   per-role DNS alias + record id). One row per kit node (48).
 * - suzu_enterprise_migration_steps: the E-02 executor ledger — every
 *   migration step stores old value / new value / result / recovery
 *   action so the executor is re-entrant and auditable.
 * - suzu_enterprise_legacy_entry_rules: verbatim copies of the 48
 *   third-party (csmzzmb) inventory rules, stamped VOID before the live
 *   inventory rows are re-pointed at the own-relay facts (original
 *   content preserved; nothing is deleted at the third party).
 * - inventory rules gain the explicit relay_rule_id mapping. Primary
 *   and backup of one kit now share one ingress port number on two
 *   different machines, so the (provider, public_entry_port) unique
 *   needs the role dimension — but GPT R1 M-04: node_role is NULLABLE
 *   and MySQL unique indexes ignore NULLs, so keying on node_role
 *   itself would silently drop uniqueness for NULL-role rows; and
 *   role-splitting must apply ONLY to the relay provider (legacy
 *   providers keep their original (provider, port) semantics). The
 *   generated role_key column is therefore
 *   CASE WHEN provider='relay' THEN COALESCE(node_role,'') ELSE ''
 *   END — one unique index over (provider, public_entry_port,
 *   role_key) enforces both semantics at the database level.
 * - GPT R1 M-05: migration steps carry an attempt number — the first
 *   attempt's original values are never overwritten by retries; the
 *   legacy ledger additionally stores the complete original row
 *   (row_snapshot + original_status), not only the typed columns.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('suzu_enterprise_entry_bindings', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('kit_id');
            $table->string('node_role', 16); // primary | backup
            $table->unsignedBigInteger('inventory_node_id');
            $table->unsignedBigInteger('inventory_rule_id');
            $table->unsignedBigInteger('server_id');
            $table->unsignedBigInteger('relay_machine_id');
            $table->unsignedBigInteger('relay_rule_id')->nullable();
            $table->unsignedInteger('ingress_port');
            $table->string('dns_alias');
            $table->string('dns_record_id')->nullable();
            $table->string('legacy_dns_alias');
            $table->string('legacy_dns_record_id')->nullable();
            $table->string('status', 24)->default('PENDING');
            // PENDING | RULE_CREATED | APPLIED | SYNCED | SNAPSHOT_DONE | COMPLETE | FAILED
            $table->text('last_error')->nullable();
            $table->timestamps();

            // Explicit short index names: the auto-generated names for
            // this long table name exceed MySQL's 64-char identifier
            // limit (found on the production-copy replica, 2026-11-29).
            $table->unique(['kit_id', 'node_role'], 'ent_bind_kit_role_uq');
            $table->unique(['relay_machine_id', 'ingress_port'], 'ent_bind_machine_port_uq');
            $table->index('inventory_rule_id', 'ent_bind_rule_idx');
            $table->index('status', 'ent_bind_status_idx');
        });

        Schema::create('suzu_enterprise_migration_steps', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('batch', 64);
            $table->string('phase', 24); // capacity|bindings|rules|ack|sync|snapshots|dns|retire
            $table->string('subject_type', 48);
            $table->unsignedBigInteger('subject_id');
            $table->text('old_value')->nullable(); // JSON
            $table->text('new_value')->nullable(); // JSON
            $table->string('result', 16);          // ok | failed | skipped | intent
            $table->text('detail')->nullable();
            $table->text('recovery_action')->nullable();
            $table->unsignedInteger('attempt_no')->default(1);
            $table->timestamps();

            $table->unique(['batch', 'phase', 'subject_type', 'subject_id', 'attempt_no'], 'ent_mig_steps_uniq');
            $table->index(['batch', 'phase'], 'ent_mig_steps_batch_idx');
        });

        Schema::create('suzu_enterprise_legacy_entry_rules', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('inventory_rule_id');
            $table->unsignedBigInteger('kit_id')->nullable();
            $table->string('node_role', 16)->nullable();
            $table->unsignedBigInteger('purpose_id')->nullable();
            $table->string('provider', 32);
            $table->unsignedInteger('public_entry_port');
            $table->string('target_ip', 64);
            $table->unsignedInteger('target_port');
            $table->string('provider_rule_ref')->nullable();
            $table->string('status', 24); // VOID
            $table->string('original_status', 24)->nullable();
            $table->longText('row_snapshot')->nullable(); // complete original row, JSON
            $table->string('void_batch', 64);
            $table->dateTime('voided_at');
            $table->timestamps();

            $table->unique('inventory_rule_id', 'ent_legacy_rule_uq');
            $table->index('void_batch', 'ent_legacy_batch_idx');
        });

        Schema::table('suzu_enterprise_inventory_rules', function (Blueprint $table) {
            $table->unsignedBigInteger('relay_rule_id')->nullable();
            $table->index('relay_rule_id', 'ent_rules_relay_rule_idx');
            $table->string('role_key', 16)->storedAs("CASE WHEN provider = 'relay' THEN COALESCE(node_role, '') ELSE '' END");
            $table->dropUnique('ent_rules_provider_port_unique');
            $table->unique(['provider', 'public_entry_port', 'role_key'], 'ent_rules_entry_uniq');
        });
    }

    public function down(): void
    {
        Schema::table('suzu_enterprise_inventory_rules', function (Blueprint $table) {
            $table->dropUnique('ent_rules_entry_uniq');
            $table->unique(['provider', 'public_entry_port'], 'ent_rules_provider_port_unique');
            // migration-guard: exempt - down() rollback drops column(s) added by up() (relay_rule_id); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn(['relay_rule_id', 'role_key']);
        });
        // migration-guard: exempt - down() rollback drops table 'suzu_enterprise_legacy_entry_rules' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('suzu_enterprise_legacy_entry_rules');
        // migration-guard: exempt - down() rollback drops table 'suzu_enterprise_migration_steps' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('suzu_enterprise_migration_steps');
        // migration-guard: exempt - down() rollback drops table 'suzu_enterprise_entry_bindings' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('suzu_enterprise_entry_bindings');
    }
};

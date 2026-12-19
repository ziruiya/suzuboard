<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// SB-AUTOHEAL H0 (SB-HEALTH-DESIGN v1.2): monitoring + shadow-run tables.
// Every table here is AUTOHEAL-owned. H0 code writes ONLY these tables.
return new class extends Migration {
    public function up(): void
    {
        Schema::create('autoheal_objects', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->enum('object_type', ['machine', 'inbound', 'relay_rule', 'leg', 'entry', 'dns_alias', 'external_resource']);
            $table->string('object_key', 191);
            $table->string('display_name', 191)->nullable();
            $table->unsignedBigInteger('parent_object_id')->nullable();
            $table->unsignedBigInteger('machine_id')->nullable();
            $table->unsignedBigInteger('node_id')->nullable();
            $table->string('relay_rule_id', 64)->nullable();
            $table->enum('lifecycle_state', ['ACTIVE', 'MAINTENANCE', 'RETIRED', 'DISABLED'])->default('ACTIVE');
            $table->boolean('fixed_exit_dependency')->default(false);
            $table->json('metadata')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->unique(['object_type', 'object_key'], 'autoheal_objects_type_key_unique');
            $table->index(['lifecycle_state']);
            $table->index(['machine_id']);
            $table->index(['node_id']);
        });

        Schema::create('autoheal_object_edges', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('from_object_id');
            $table->unsignedBigInteger('to_object_id');
            $table->string('edge_type', 32)->default('depends_on');
            $table->dateTime('created_at');
            $table->unique(['from_object_id', 'to_object_id', 'edge_type'], 'autoheal_edges_unique');
            $table->index(['to_object_id']);
        });

        Schema::create('autoheal_health_states', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('object_id')->unique();
            $table->enum('health_state', ['UNKNOWN', 'HEALTHY', 'DEGRADED', 'SUSPECT', 'DOWN', 'RECOVERING'])->default('UNKNOWN');
            $table->enum('fault_domain', ['BACKEND', 'PATH', 'EXTERNAL', 'CONTROL_PLANE', 'UNKNOWN'])->nullable();
            $table->enum('remediation_state', ['IDLE', 'PENDING', 'EXECUTING', 'VERIFYING', 'ROLLING_BACK', 'FAILED', 'FROZEN'])->default('IDLE');
            $table->unsignedBigInteger('root_event_id')->nullable();
            $table->dateTime('last_evidence_at')->nullable();
            $table->dateTime('state_since');
            $table->integer('version')->default(1);
            $table->dateTime('updated_at');
        });

        Schema::create('autoheal_observations', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('object_id');
            $table->enum('source', ['agent', 'probe', 'panel', 'manual']);
            $table->string('signal', 64);
            $table->json('value');
            $table->dateTime('observed_at');
            $table->dateTime('received_at');
            $table->dateTime('evidence_expires_at');
            $table->string('config_version', 64)->nullable();
            $table->string('target_identity', 191)->nullable();
            $table->index(['object_id', 'signal', 'observed_at'], 'autoheal_obs_object_signal_idx');
            $table->index(['evidence_expires_at']);
        });

        Schema::create('autoheal_root_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('title', 191);
            $table->enum('fault_domain', ['BACKEND', 'PATH', 'EXTERNAL', 'CONTROL_PLANE', 'UNKNOWN']);
            $table->enum('status', ['OPEN', 'RESOLVED'])->default('OPEN');
            $table->dateTime('first_seen_at');
            $table->dateTime('last_seen_at');
            $table->index(['status', 'fault_domain']);
        });

        Schema::create('autoheal_root_event_objects', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('root_event_id');
            $table->unsignedBigInteger('object_id');
            $table->boolean('is_root_cause')->default(false);
            $table->unique(['root_event_id', 'object_id'], 'autoheal_reo_unique');
            $table->index(['object_id']);
        });

        Schema::create('autoheal_evaluations', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('object_id');
            $table->string('from_state', 16);
            $table->string('to_state', 16);
            $table->string('rule', 64);
            $table->json('evidence')->nullable();
            $table->dateTime('evaluated_at');
            $table->index(['object_id', 'evaluated_at']);
        });

        Schema::create('autoheal_impact_estimates', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('root_event_id');
            $table->integer('pre_fault_active_users')->nullable();
            $table->integer('assigned_users')->nullable();
            $table->integer('current_active_users')->nullable();
            $table->boolean('unknown')->default(false);
            $table->dateTime('computed_at');
            $table->index(['root_event_id']);
        });

        // Shadow transaction model (design section 6): records + read-only
        // simulation ONLY. There is deliberately no executor in H0.
        Schema::create('autoheal_sim_transactions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('action_class', 16);
            $table->unsignedBigInteger('object_id')->nullable();
            $table->unsignedBigInteger('root_event_id')->nullable();
            $table->enum('mode', ['SIMULATED'])->default('SIMULATED');
            $table->enum('status', ['PLANNED', 'VERIFYING', 'DONE', 'UNKNOWN', 'CANCELLED'])->default('PLANNED');
            $table->string('idempotency_key', 191)->unique();
            $table->integer('expected_version')->nullable();
            $table->json('payload')->nullable();
            $table->json('result')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->index(['root_event_id']);
        });

        Schema::create('autoheal_cert_registry', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('domain', 191)->unique();
            $table->dateTime('expires_at')->nullable();
            $table->string('source', 64)->default('registry');
            $table->dateTime('last_checked_at')->nullable();
            $table->dateTime('updated_at');
        });

        Schema::create('autoheal_alerts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('object_id')->nullable();
            $table->unsignedBigInteger('root_event_id')->nullable();
            $table->string('kind', 64);
            $table->enum('severity', ['info', 'warning', 'critical'])->default('warning');
            $table->string('message', 512);
            $table->dateTime('created_at');
            $table->dateTime('acked_at')->nullable();
            $table->index(['object_id', 'kind', 'created_at']);
        });

        Schema::create('autoheal_external_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('object_id');
            $table->string('event_type', 64)->default('external_dependency_change');
            $table->json('detail')->nullable();
            $table->dateTime('detected_at');
            $table->index(['object_id', 'detected_at']);
        });

        Schema::create('autoheal_credential_checks', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name', 128)->unique();
            $table->string('kind', 64);
            $table->dateTime('expires_at')->nullable();
            $table->string('permission_scope', 255)->nullable();
            $table->enum('status', ['ok', 'expiring', 'expired', 'overprivileged', 'unknown'])->default('unknown');
            $table->dateTime('last_checked_at')->nullable();
        });

        Schema::create('autoheal_system_checks', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('check_name', 64);
            $table->enum('status', ['ok', 'warning', 'failed', 'unknown']);
            $table->json('detail')->nullable();
            $table->dateTime('checked_at');
            $table->index(['check_name', 'checked_at']);
        });

        Schema::create('autoheal_probe_runs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('probe_point', 32);
            $table->dateTime('scheduled_at');
            $table->dateTime('started_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->enum('status', ['planned', 'done', 'missed', 'error'])->default('planned');
            $table->unique(['probe_point', 'scheduled_at'], 'autoheal_probe_runs_unique');
        });

        // Append-only proof for G1/G4: every AUTOHEAL write lands here and
        // table_name must always be an autoheal_* table.
        Schema::create('autoheal_shadow_audit', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('table_name', 64);
            $table->unsignedBigInteger('row_id')->nullable();
            $table->string('action', 32);
            $table->string('actor', 64)->default('autoheal');
            $table->dateTime('created_at');
            $table->index(['table_name', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach ([
            'autoheal_shadow_audit', 'autoheal_probe_runs', 'autoheal_system_checks',
            'autoheal_credential_checks', 'autoheal_external_events', 'autoheal_alerts',
            'autoheal_cert_registry', 'autoheal_sim_transactions', 'autoheal_impact_estimates',
            'autoheal_evaluations', 'autoheal_root_event_objects', 'autoheal_root_events',
            'autoheal_observations', 'autoheal_health_states', 'autoheal_object_edges',
            'autoheal_objects',
        ] as $table) {
            // migration-guard: exempt - down() rollback drops table '?' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            Schema::dropIfExists($table);
        }
    }
};

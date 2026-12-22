<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('log3_freeze_commands', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('event_ref', 128);
            $table->unsignedBigInteger('entry_mapping_id');
            $table->string('entry_mapping_version', 96);
            $table->unsignedBigInteger('machine_id');
            $table->integer('node_id');
            $table->json('user_ids');
            $table->dateTime('window_start_utc');
            $table->dateTime('window_end_utc');
            $table->text('reason');
            $table->string('issued_by', 96);
            $table->enum('status', ['pending', 'uploaded', 'failed', 'expired'])->default('pending');
            $table->unsignedBigInteger('slice_id')->nullable();
            $table->text('ack_detail')->nullable();
            $table->timestamps();
            $table->index(['machine_id', 'status', 'id'], 'log3_freeze_machine_status_idx');
            $table->index(['entry_mapping_id', 'window_start_utc'], 'log3_freeze_mapping_window_idx');
        });

        Schema::create('log3_evidence_slices', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('command_id')->unique('log3_slice_command_unique');
            $table->unsignedBigInteger('machine_id');
            $table->integer('node_id');
            $table->integer('agent_generation');
            $table->unsignedBigInteger('entry_mapping_id');
            $table->string('entry_mapping_version', 96);
            $table->dateTime('window_start_utc');
            $table->dateTime('window_end_utc');
            $table->unsignedInteger('row_count');
            $table->char('sha256', 64);
            $table->text('freeze_reason');
            $table->string('operator', 96);
            $table->dateTime('received_at');
            $table->dateTime('expires_at');
            $table->text('extended_reason')->nullable();
            $table->softDeletes();
            $table->index(['expires_at', 'deleted_at'], 'log3_slice_expiry_deleted_idx');
            $table->index(['machine_id', 'node_id', 'window_start_utc'], 'log3_slice_machine_node_window_idx');
        });

        Schema::create('log3_evidence_rows', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('slice_id');
            $table->dateTime('window_start_utc');
            $table->integer('node_id');
            $table->unsignedBigInteger('user_id');
            $table->integer('agent_generation');
            $table->string('dest_domain', 255)->nullable();
            $table->string('dest_ip', 64)->nullable();
            $table->unsignedInteger('dest_port');
            $table->enum('fact_source', ['requested_domain', 'requested_ip', 'resolved_ip', 'sni_observed', 'dns_query']);
            $table->unsignedBigInteger('sessions');
            $table->unsignedBigInteger('established');
            $table->unsignedBigInteger('dial_fail');
            $table->unsignedBigInteger('bytes_up');
            $table->unsignedBigInteger('bytes_down');
            $table->unsignedInteger('evidence_quality');
            $table->boolean('overflow')->default(false);
            $table->unsignedBigInteger('omitted_count')->default(0);
            $table->string('category', 64)->default('');
            // F-D-03-30: rows carry the owning slice's expiry,
            // denormalised at ingest. Previously only slices had
            // expires_at, so once a slice expired or was soft-deleted
            // its per-user destination rows had no retention handle of
            // their own and could outlive the slice indefinitely.
            $table->dateTime('expires_at')->nullable();
            $table->index(['slice_id', 'window_start_utc', 'node_id', 'user_id'], 'log3_evidence_row_lookup_idx');
            $table->index('expires_at', 'log3_evidence_row_expiry_idx');
        });

        Schema::create('log3_access_audit', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->enum('actor_type', ['admin', 'agent', 'system']);
            $table->string('actor_id', 96)->nullable();
            $table->enum('action', ['issue', 'view', 'extend', 'delete', 'ingest', 'ack', 'cleanup']);
            $table->string('target_type', 64);
            $table->string('target_id', 96);
            $table->text('scope')->nullable();
            $table->text('reason')->nullable();
            $table->dateTime('created_at');
            $table->index(['action', 'created_at'], 'log3_audit_action_time_idx');
            $table->index(['target_type', 'target_id'], 'log3_audit_target_idx');
        });
    }

    public function down(): void
    {
        // migration-guard: exempt - down() rollback drops table 'log3_access_audit' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('log3_access_audit');
        // migration-guard: exempt - down() rollback drops table 'log3_evidence_rows' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('log3_evidence_rows');
        // migration-guard: exempt - down() rollback drops table 'log3_evidence_slices' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('log3_evidence_slices');
        // migration-guard: exempt - down() rollback drops table 'log3_freeze_commands' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('log3_freeze_commands');
    }
};

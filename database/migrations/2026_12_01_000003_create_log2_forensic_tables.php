<?php

use App\Services\Log1\Retention;
use App\Services\Log2\Schema as Log2;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('log_user_node_forensic_5m', function (Blueprint $table) {
            $table->dateTime('window_start_utc');
            $table->dateTime('window_end_utc');
            $table->integer('node_id');
            $table->unsignedBigInteger('user_id');
            $table->integer('agent_generation');
            foreach (Log2::ESTIMATES as $field) {
                $table->double($field)->nullable();
            }
            foreach (Log2::SHARES as $field) {
                $table->decimal($field, 6, 4)->nullable();
            }
            foreach (Log2::HISTOGRAM as $field) {
                $table->unsignedBigInteger($field);
            }
            foreach (Log2::TAXONOMY as $field) {
                $table->unsignedBigInteger($field);
            }
            $table->unsignedBigInteger('domain_target_sessions')->default(0);
            $table->unsignedBigInteger('entry_mapping_id')->nullable();
            $table->string('entry_mapping_version', 96)->nullable();
            $table->enum('mapping_confidence', Log2::MAPPING_CONFIDENCE);
            $table->decimal('coverage_ratio', 8, 6)->nullable();
            $table->enum('coverage_state', Log2::COVERAGE_STATES);
            $table->enum('evidence_quality', Log2::EVIDENCE_QUALITIES);
            $table->boolean('sampled')->default(false);
            $table->primary(['window_start_utc', 'node_id', 'user_id'], 'log2_forensic_user_window_pk');
            $table->index(['entry_mapping_id', 'window_start_utc'], 'log2_forensic_mapping_window');
        });

        Schema::create('log_forensic_inbox', function (Blueprint $table) {
            $table->id();
            $table->integer('machine_id');
            $table->integer('node_id');
            $table->integer('agent_generation');
            $table->dateTime('window_start_utc')->index();
            $table->unsignedInteger('shard_index');
            $table->dateTime('received_at');
            $table->char('digest', 64);
            $table->mediumText('report_rows')->nullable();
            $table->enum('status', ['pending', 'applied', 'superseded', 'expired', 'conflict'])->default('pending');
            $table->unique(['node_id', 'agent_generation', 'window_start_utc', 'shard_index'], 'log2_forensic_report_identity');
            $table->index(['status', 'id']);
            $table->index(['machine_id', 'window_start_utc']);
        });

        Schema::create('log_forensic_windows', function (Blueprint $table) {
            $table->integer('node_id');
            $table->integer('agent_generation');
            $table->dateTime('window_start_utc');
            $table->dateTime('window_end_utc');
            $table->integer('machine_id');
            $table->char('header_digest', 64);
            $table->unsignedInteger('declared_shard_total');
            $table->unsignedInteger('received_shard_count')->default(0);
            $table->unsignedInteger('applied_shard_count')->default(0);
            $table->decimal('coverage_ratio', 8, 6)->nullable();
            $table->enum('coverage_state', Log2::COVERAGE_STATES)->default('measured');
            $table->unsignedBigInteger('observed_connections');
            $table->unsignedBigInteger('carried_domain_unattributed_sessions')->default(0);
            $table->unsignedBigInteger('dropped_total');
            $table->unsignedBigInteger('dropped_events_ref')->nullable();
            $table->unsignedInteger('sketch_overflow_users');
            $table->boolean('sketch_overflow_saturated')->default(false);
            $table->char('m1_fingerprint', 64)->nullable();
            $table->integer('clock_offset_ms')->nullable();
            $table->enum('clock_sync_state', Log2::CLOCK_SYNC_STATES)->nullable();
            $table->unsignedBigInteger('entry_mapping_id')->nullable();
            $table->string('entry_mapping_version', 96)->nullable();
            $table->enum('mapping_confidence', Log2::MAPPING_CONFIDENCE);
            $table->boolean('late_corrected')->default(false);
            $table->integer('superseded_by_generation')->nullable();
            $table->dateTime('superseded_at')->nullable();
            $table->primary(['node_id', 'window_start_utc', 'agent_generation'], 'log2_forensic_window_pk');
            $table->index(['window_start_utc', 'superseded_by_generation'], 'log2_forensic_window_active');
        });

        Schema::create('log_forensic_generations', function (Blueprint $table) {
            $table->integer('node_id');
            $table->integer('agent_generation');
            $table->dateTime('first_window_utc');
            $table->primary(['node_id', 'agent_generation']);
        });

        Schema::create('log_forensic_state', function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->unsignedInteger('pending_count')->default(0);
            $table->unsignedBigInteger('refused_reports')->default(0);
            $table->unsignedBigInteger('expired_reports')->default(0);
            $table->dateTime('reconcile_cursor_window_start_utc')->nullable();
            $table->integer('reconcile_cursor_node_id')->nullable();
            $table->integer('reconcile_cursor_agent_generation')->nullable();
        });
        DB::table('log_forensic_state')->insert(['id' => 1]);

        Retention::provision();
    }

    public function down(): void
    {
        foreach ([...array_keys(Log2::PARTITIONS), 'log_forensic_inbox', 'log_forensic_windows', 'log_forensic_generations',
            'log_forensic_state'] as $table) {
            // migration-guard: exempt - down() rollback drops table '?' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            Schema::dropIfExists($table);
        }
    }
};

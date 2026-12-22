<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('log3_entry_mappings', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('mapping_version', 96);
            // F-D-03-29: enum values are frozen schema literals, NOT
            // runtime config. Reading config('log3.*') made the created
            // schema depend on the environment at migration time (empty
            // config => unbuildable table; changed config => a different
            // schema per environment). The literals below are the values
            // config/log3.php carried when this migration was written
            // (entry_kinds / group_keys); config must mirror the schema,
            // never the other way round.
            $table->enum('entry_kind', ['relay_machine', 'seller_entry', 'vx_provider']);
            $table->integer('machine_id')->nullable();
            $table->enum('group_key', ['A', 'B', 'C', 'VIP']);
            $table->json('alias_set');
            $table->dateTime('effective_from');
            $table->dateTime('effective_to')->nullable();
            $table->enum('status', ['active', 'retired'])->default('active');
            $table->timestamps();
            $table->index(['status', 'effective_from', 'effective_to'], 'log3_mapping_effective_idx');
        });

        Schema::create('log3_ambiguous_entries', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('observation_key', 64)->unique('log3_ambiguous_observation_uq');
            $table->integer('node_id');
            $table->integer('agent_generation')->nullable();
            $table->unsignedBigInteger('subject_user_id')->nullable();
            $table->string('entry_identifier', 128);
            $table->dateTime('window_start_utc');
            $table->string('reason', 48);
            $table->json('original_association_key');
            $table->dateTime('created_at');
            $table->index(['window_start_utc', 'node_id'], 'log3_ambiguous_window_node_idx');
            $table->index(['subject_user_id', 'window_start_utc'], 'log3_ambiguous_user_window_idx');
        });

        Schema::create('log3_signal_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('event_key', 64)->unique('log3_signal_event_key_uq');
            $table->unsignedBigInteger('entry_mapping_id');
            $table->string('mapping_version', 96);
            $table->dateTime('window_start_utc');
            $table->enum('signal_kind', ['S2', 'S3', 'S5']);
            $table->unsignedBigInteger('subject_user_id')->nullable();
            $table->json('metrics');
            $table->enum('evidence_quality', ['HIGH', 'MED', 'LOW']);
            $table->dateTime('created_at');
            $table->index(['entry_mapping_id', 'window_start_utc'], 'log3_signal_mapping_window_idx');
            $table->index(['subject_user_id', 'window_start_utc'], 'log3_signal_user_window_idx');
            $table->index('window_start_utc', 'log3_signal_retention_window_idx');
        });
    }

    public function down(): void
    {
        // migration-guard: exempt - down() rollback drops table 'log3_signal_events' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('log3_signal_events');
        // migration-guard: exempt - down() rollback drops table 'log3_ambiguous_entries' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('log3_ambiguous_entries');
        // migration-guard: exempt - down() rollback drops table 'log3_entry_mappings' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('log3_entry_mappings');
    }
};

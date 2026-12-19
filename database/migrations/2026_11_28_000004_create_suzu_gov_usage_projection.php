<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suzu_gov_usage_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('user_id');
            $table->integer('node_id');
            $table->string('batch_identity', 128);
            $table->integer('collected_from');
            $table->integer('collected_to');
            $table->bigInteger('bytes_up');
            $table->bigInteger('bytes_down');
            $table->integer('accounted_at');
            $table->integer('projected_at');
            $table->unique(['batch_identity', 'user_id'], 'suzu_gov_usage_batch_user_uq');
            $table->index(['user_id', 'collected_to'], 'suzu_gov_usage_user_time_idx');
            $table->index('collected_to', 'suzu_gov_usage_time_idx');
        });

        // Completed results survive the shorter traffic inbox retention,
        // so the rolling projection can be rebuilt across its full lifetime.
        Schema::create('suzu_gov_applied_batches', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('batch_identity', 64)->unique();
            $table->char('receipt_hash', 64)->nullable()->index();
            $table->integer('node_id');
            $table->integer('collected_from')->nullable();
            $table->integer('collected_to')->nullable()->index();
            $table->integer('accounted_at')->nullable();
            $table->longText('applied_deltas');
        });

        Schema::create('suzu_gov_projected_batches', function (Blueprint $table) {
            $table->unsignedBigInteger('source_id')->primary();
            $table->foreign('source_id')->references('id')->on('suzu_gov_applied_batches')->cascadeOnDelete();
        });

        Schema::create('suzu_gov_projection_state', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('last_scanned_id')->default(0);
            $table->integer('last_run_at')->nullable();
            $table->text('last_summary')->nullable();
        });
    }

    public function down(): void
    {
        // migration-guard: exempt - down() rollback drops table 'suzu_gov_projection_state' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('suzu_gov_projection_state');
        // migration-guard: exempt - down() rollback drops table 'suzu_gov_projected_batches' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('suzu_gov_projected_batches');
        // migration-guard: exempt - down() rollback drops table 'suzu_gov_applied_batches' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('suzu_gov_applied_batches');
        // migration-guard: exempt - down() rollback drops table 'suzu_gov_usage_events' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('suzu_gov_usage_events');
    }
};

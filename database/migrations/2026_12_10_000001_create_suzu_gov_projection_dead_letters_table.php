<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // D-P1-16 quarantine: batches whose projection failed (undecodable
        // applied_deltas, strict event-insert conflicts, ...) are recorded
        // here in a separate transaction together with their checkpoint,
        // so one bad batch can never stall the GOV usage projection.
        //
        // F-D-04-05: idempotent - skip when the table already exists,
        // and abort loudly (instead of failing on a raw FK error) when
        // the referenced suzu_gov_applied_batches table is missing.
        if (Schema::hasTable('suzu_gov_projection_dead_letters')) {
            return;
        }
        if (!Schema::hasTable('suzu_gov_applied_batches')) {
            throw new \RuntimeException(
                'suzu_gov_applied_batches is missing - run 2026_11_28_000004_create_suzu_gov_usage_projection before creating suzu_gov_projection_dead_letters.'
            );
        }
        Schema::create('suzu_gov_projection_dead_letters', function (Blueprint $table) {
            $table->unsignedBigInteger('source_id')->primary();
            $table->char('batch_identity', 64);
            $table->text('error');
            $table->integer('failed_at');
            // F-D-04-06: RESTRICT, not CASCADE - deleting an applied-batch
            // row must never silently destroy the dead-letter error
            // evidence recorded against it (quarantine audit chain).
            $table->foreign('source_id')->references('id')->on('suzu_gov_applied_batches')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // migration-guard: exempt - down() rollback drops the table created by up() | approval: D-P1-16 batch I (user order 2026-12-10; primary review PASS_WITH_FILING)
        Schema::dropIfExists('suzu_gov_projection_dead_letters');
    }
};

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
        Schema::create('suzu_gov_projection_dead_letters', function (Blueprint $table) {
            $table->unsignedBigInteger('source_id')->primary();
            $table->char('batch_identity', 64);
            $table->text('error');
            $table->integer('failed_at');
            $table->foreign('source_id')->references('id')->on('suzu_gov_applied_batches')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        // migration-guard: exempt - down() rollback drops the table created by up() | approval: D-P1-16 batch I (user order 2026-12-10; primary review PASS_WITH_FILING)
        Schema::dropIfExists('suzu_gov_projection_dead_letters');
    }
};

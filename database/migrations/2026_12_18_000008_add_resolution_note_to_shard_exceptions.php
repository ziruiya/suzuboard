<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shard B5 (F-B4-01): persist the refund-close note on the exception row.
 *
 * B4s refund-close endpoint required the operators note (the external
 * money reference) but only echoed it in the HTTP response; the row
 * itself kept no trace of it, so the bookkeeping close lost its stated
 * basis the moment the response was gone. This migration adds the
 * durable column; ShardAttributionService::markExceptionRefunded now
 * writes it in the same transaction as the state change.
 *
 * Author checklist (database/migrations/README.md):
 * 1. Copy field reconciliation - none: no rows are copied or transformed.
 * 2. Assertions before drop - nothing is dropped.
 * 3. down() - intentionally empty: the column is retained on rollback
 *    (INV-07: never drop shard data as a rollback means).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn("v2_shard_fulfillment_exception", "resolution_note")) {
            Schema::table("v2_shard_fulfillment_exception", function (Blueprint $table) {
                $table->string("resolution_note", 255)->nullable()
                    ->comment("operator note recorded at disposition (refund-close external money reference)");
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: retained on rollback (INV-07).
    }
};

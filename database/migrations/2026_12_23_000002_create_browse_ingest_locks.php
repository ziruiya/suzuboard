<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R2-P2-060 / F-P-22-21: per-(node, hour) serialization rows for
 * BrowseLogIngest. handle() insertOrIgnores the row for its (node, hour)
 * and takes it FOR UPDATE inside its transaction, so the applied check,
 * the first-part authority check, staging and apply run in one serial
 * order per hour; a concurrent duplicate push observes the committed
 * ledger row and is answered "duplicate" instead of dying on the ledger
 * unique key. Rows carry no payload data and are never deleted by the
 * ingest path (one small row per applied hour).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('browse_ingest_locks')) {
            return;
        }
        Schema::create('browse_ingest_locks', function (Blueprint $table) {
            $table->integer('node_id');
            $table->unsignedInteger('hour_ts');
            $table->primary(['node_id', 'hour_ts'], 'browse_ingest_locks_pk');
        });
    }

    public function down(): void
    {
        // migration-guard: exempt - down() drops only the lock table this migration created in up(); its rows are stateless serialization markers with no payload data | approval: R2-P2-060 / F-P-22-21 (fix-round2 batch, 2026-12-23)
        Schema::dropIfExists('browse_ingest_locks');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('suzu_traffic_batches', function (Blueprint $table) {
            $table->unsignedInteger('retry_at')->nullable();
            $table->unsignedInteger('retry_count')->default(0);
            $table->index(['status', 'retry_at'], 'suzu_tb_status_retry_idx');
        });
    }

    public function down(): void
    {
        // F-D-03-09: never resurrect batches already judged
        // 'unrecoverable' back into the processing queue on rollback.
        // If any exist, refuse the rollback until an operator has
        // dispositioned them explicitly.
        if (Schema::hasTable('suzu_traffic_batches')) {
            $unrecoverable = DB::table('suzu_traffic_batches')->where('status', 'unrecoverable')->count();
            if ($unrecoverable > 0) {
                throw new \RuntimeException(
                    "F-D-03-09 rollback aborted: {$unrecoverable} batch(es) in suzu_traffic_batches are 'unrecoverable'; "
                    . 'disposition them explicitly before rolling back (rollback must not requeue them as received).'
                );
            }
        }
        Schema::table('suzu_traffic_batches', function (Blueprint $table) {
            $table->dropIndex('suzu_tb_status_retry_idx');
            // migration-guard: exempt - down() rollback drops column(s) added by up() (retry_at); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn(['retry_at', 'retry_count']);
        });
    }
};

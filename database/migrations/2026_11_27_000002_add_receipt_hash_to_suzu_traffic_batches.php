<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('suzu_traffic_batches', function (Blueprint $table) {
            $table->char('receipt_hash', 64)->nullable()->index();
        });
    }

    public function down(): void
    {
        // F-D-03-08: rollback gate, aligned with sibling migrations
        // (e.g. 2026_11_24_000003, 2026_12_16_000004). Previously this
        // deleted every processor='batch_receipt' row unconditionally;
        // now any such row refuses the rollback instead of being
        // silently destroyed. Archive/export and deliberately clear
        // those rows first if a rollback is really intended.
        $batchReceiptRows = DB::table('suzu_traffic_batches')->where('processor', 'batch_receipt')->count();
        if ($batchReceiptRows > 0) {
            throw new \RuntimeException(
                "Cannot roll back receipt_hash migration: {$batchReceiptRows} suzu_traffic_batches row(s) "
                . "with processor='batch_receipt' would be deleted. Archive/export them and clear them "
                . 'deliberately before rolling back.'
            );
        }
        Schema::table('suzu_traffic_batches', function (Blueprint $table) {
            $table->dropIndex(['receipt_hash']);
            // migration-guard: exempt - down() rollback drops column(s) added by up() (receipt_hash); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn('receipt_hash');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    // F-P-22-14: the dropped_counter_base_unverified flag was only carried in
    // the window header digest; persist it on the window row itself so the
    // unverified-base marker stays queryable after ingest.
    public function up(): void
    {
        Schema::table('log_forensic_windows', function (Blueprint $table) {
            $table->boolean('dropped_counter_base_unverified')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('log_forensic_windows', function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops the nullable column this migration added in up(); its values are discarded on rollback by design | approval: R2-P3-066 (F-P-22-14)
            $table->dropColumn('dropped_counter_base_unverified');
        });
    }
};

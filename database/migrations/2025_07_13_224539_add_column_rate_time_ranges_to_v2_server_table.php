<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('v2_server', function (Blueprint $table) {
            $table->boolean('rate_time_enable')->default(false)->comment('是否启用动态倍率')->after('rate');
            $table->json('rate_time_ranges')->nullable()->comment('动态倍率规则')->after('rate_time_enable');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('v2_server', function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops column(s) added by up() (rate_time_enable); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn('rate_time_enable');
            // migration-guard: exempt - down() rollback drops column(s) added by up() (rate_time_ranges); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn('rate_time_ranges');
        });
    }
};

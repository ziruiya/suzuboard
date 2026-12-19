<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('v2_server', function (Blueprint $table) {
            $table->json('custom_outbounds')->nullable()->after('protocol_settings');
            $table->json('custom_routes')->nullable()->after('custom_outbounds');
            $table->json('cert_config')->nullable()->after('custom_routes');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('v2_server', function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops column(s) added by up() (custom_outbounds); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn(['custom_outbounds', 'custom_routes', 'cert_config']);
        });
    }
};

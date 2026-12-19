<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('suzu_endpoint_contracts', function (Blueprint $table) {
            $table->string('client_port_range', 11)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('suzu_endpoint_contracts', function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops column(s) added by up() (client_port_range); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn('client_port_range');
        });
    }
};

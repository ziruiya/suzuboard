<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('suzu_machine_fulfillments', function (Blueprint $table) {
            $table->json('retired_machine_ids')->nullable();
            $table->boolean('region_switch_pending')->default(false);
            $table->string('pending_region_code', 8)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('suzu_machine_fulfillments', function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops column(s) added by up() (retired_machine_ids); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn(['retired_machine_ids', 'region_switch_pending', 'pending_region_code']);
        });
    }
};

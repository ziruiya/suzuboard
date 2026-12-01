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
            $table->dropColumn(['retired_machine_ids', 'region_switch_pending', 'pending_region_code']);
        });
    }
};

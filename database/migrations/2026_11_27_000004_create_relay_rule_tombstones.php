<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('suzu_relay_rule_tombstones', function (Blueprint $table) {
            $table->unsignedBigInteger('machine_id');
            $table->string('rule_code', 32);
            $table->unsignedBigInteger('rule_id');
            $table->unsignedInteger('deleted_at');
            $table->primary(['machine_id', 'rule_code']);
        });
        Schema::table('suzu_relay_traffic_batches', function (Blueprint $table) {
            $table->unsignedInteger('rule_deleted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('suzu_relay_traffic_batches', function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops column(s) added by up() (rule_deleted_at); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn('rule_deleted_at');
        });
        // migration-guard: exempt - down() rollback drops table 'suzu_relay_rule_tombstones' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('suzu_relay_rule_tombstones');
    }
};

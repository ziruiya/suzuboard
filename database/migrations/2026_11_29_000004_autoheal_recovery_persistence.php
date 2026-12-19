<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M-11-R3: persist the recovery timing basis on the health state itself.
 * Evidence TTL is 600s but the PATH stability window is 1800s: the most
 * recent failure must NOT be forgotten when its observation rows expire,
 * and the original fault domain must survive a transit through UNKNOWN
 * (whose transition overwrites fault_domain). A schema migration is the
 * carrier because the values must live exactly as long as the health
 * state row they qualify - no side table can drift out of sync with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('autoheal_health_states', function (Blueprint $table) {
            $table->dateTime('last_failure_at')->nullable();
            $table->enum('last_fault_domain', ['BACKEND', 'PATH', 'EXTERNAL', 'CONTROL_PLANE', 'UNKNOWN'])->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('autoheal_health_states', function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops column(s) added by up() (last_failure_at); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn(['last_failure_at', 'last_fault_domain']);
        });
    }
};

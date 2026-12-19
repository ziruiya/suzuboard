<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_admin_audit_log', function (Blueprint $table) {
            $table->unsignedSmallInteger('response_status')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('v2_admin_audit_log', function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops column(s) added by up() (response_status); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn('response_status');
        });
    }
};

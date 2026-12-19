<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('suzu_machine_fulfillments', function (Blueprint $table) {
            $table->dateTime('contract_deadline_at')->nullable();
            $table->boolean('contract_overdue')->default(false);
            $table->dateTime('contract_notice_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('suzu_machine_fulfillments', function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops column(s) added by up() (contract_deadline_at); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn(['contract_deadline_at', 'contract_overdue', 'contract_notice_at']);
        });
    }
};

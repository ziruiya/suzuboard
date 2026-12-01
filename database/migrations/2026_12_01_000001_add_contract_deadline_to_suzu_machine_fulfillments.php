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
            $table->dropColumn(['contract_deadline_at', 'contract_overdue', 'contract_notice_at']);
        });
    }
};

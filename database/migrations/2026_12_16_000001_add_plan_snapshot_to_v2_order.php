<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// NULL identifies legacy orders. Later plan edits must not change delivery.
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('v2_order')) {
            return;
        }
        if (!Schema::hasColumn('v2_order', 'plan_snapshot')) {
            Schema::table('v2_order', function (Blueprint $table) {
                $table->json('plan_snapshot')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_order')) {
            return;
        }
        if (Schema::hasColumn('v2_order', 'plan_snapshot')) {
            Schema::table('v2_order', function (Blueprint $table) {
                // migration-guard: exempt - down() rollback drops column added by up() (plan_snapshot); values are discarded on rollback by design | approval: PENDING-OWNER (A01-2 M13-M10-001)
                $table->dropColumn('plan_snapshot');
            });
        }
    }
};

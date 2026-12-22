<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * F-P-03-05: verifiable stage-2 dwell for the SS2022 key
     * transition. ss2022:advance-key records the unix time of the
     * 1 -> 2 flip in v2_server.ss2022_stage2_at; the 2 -> 3 close
     * refuses unless at least one full subscription-refresh cycle
     * (24h) has elapsed since that timestamp. NULL = stage 2 was
     * entered before this column existed (or never); the 2 -> 3
     * close treats NULL as unverifiable and refuses.
     */
    public function up(): void
    {
        Schema::table('v2_server', function (Blueprint $table) {
            $table->unsignedInteger('ss2022_stage2_at')->nullable()->after('ss2022_key_stage');
        });
    }

    public function down(): void
    {
        Schema::table('v2_server', function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops the column added by up() | approval: fix-round2 R2-P2-043 F-P-03-05
            $table->dropColumn('ss2022_stage2_at');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * SB-GOV rule v2 R2 (GPT M-02): every governance usage event carries
     * the provenance of its byte amounts. 1 = verified real bytes taken
     * from the inbox payload; 2 = unverified amounts (rate-multiplied
     * legacy rows and projector fallbacks). Existing rows default to 2:
     * until the raw backfill verifies an event against its payload, its
     * amounts must not feed enforcement. Enforcement sums basis 1 only.
     */
    public function up(): void
    {
        Schema::table('suzu_gov_usage_events', function (Blueprint $table) {
            $table->unsignedTinyInteger('bytes_basis')->default(2);
        });
    }

    public function down(): void
    {
        Schema::table('suzu_gov_usage_events', function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops column(s) added by up() (bytes_basis); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn('bytes_basis');
        });
    }
};

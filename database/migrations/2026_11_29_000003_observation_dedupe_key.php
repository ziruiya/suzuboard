<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M-04-R2: evidence idempotency enforced by the database, not by a
 * check-then-insert race. Writers that carry a sample identity (the
 * LOG-0 bridge) set dedupe_key; the unique index makes a re-report of
 * the same accepted sample a no-op even under concurrency. NULL keys
 * (all other writers) never collide.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('autoheal_observations', function (Blueprint $table) {
            $table->string('dedupe_key', 64)->nullable();
            $table->unique('dedupe_key', 'autoheal_obs_dedupe_unique');
        });
    }

    public function down(): void
    {
        Schema::table('autoheal_observations', function (Blueprint $table) {
            $table->dropUnique('autoheal_obs_dedupe_unique');
            // migration-guard: exempt - down() rollback drops column(s) added by up() (dedupe_key); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn('dedupe_key');
        });
    }
};

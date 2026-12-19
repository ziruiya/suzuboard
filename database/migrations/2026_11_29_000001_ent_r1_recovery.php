<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ENT-R1: recovery state machine support.
 *
 * - kits gain the quarantine source (original vs assessed kept apart),
 *   the recovery episode marker, the failure cooldown and the batch
 *   registration reference.
 * - recovery attempts are independent round records (one row per
 *   verification round of an episode).
 * - recovery batches audit the one-time frozen-whitelist registration.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('suzu_enterprise_inventory_kits', function (Blueprint $table) {
            $table->string('quarantine_source', 16)->nullable();           // assessed source
            $table->string('quarantine_original_source', 16)->nullable(); // first recorded source, never overwritten
            $table->text('quarantine_detail')->nullable();                 // evidence references for the source
            $table->string('recovery_episode_id', 36)->nullable();
            $table->dateTime('recovery_cooldown_until')->nullable();
            $table->string('recovery_batch_id', 64)->nullable();
            $table->index('quarantine_source');
            $table->index('recovery_episode_id');
        });

        Schema::create('suzu_enterprise_recovery_attempts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('kit_id');
            $table->string('episode_id', 36);
            $table->unsignedTinyInteger('round_no');
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();
            $table->string('outcome', 8)->default('PENDING'); // PENDING | PASS | FAIL
            $table->text('checks_ref')->nullable();           // full-verification result reference (checks JSON)
            $table->timestamps();

            $table->unique(['episode_id', 'round_no']);
            $table->index(['kit_id', 'episode_id']);
        });

        Schema::create('suzu_enterprise_recovery_batches', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('batch_id', 64);
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->json('kit_ids');
            $table->json('results'); // per-kit: original status/source + outcome
            $table->timestamps();

            $table->unique('batch_id');
        });
    }

    public function down(): void
    {
        // migration-guard: exempt - down() rollback drops table 'suzu_enterprise_recovery_batches' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('suzu_enterprise_recovery_batches');
        // migration-guard: exempt - down() rollback drops table 'suzu_enterprise_recovery_attempts' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('suzu_enterprise_recovery_attempts');
        Schema::table('suzu_enterprise_inventory_kits', function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops column(s) added by up() (?); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn([
                'quarantine_source',
                'quarantine_original_source',
                'quarantine_detail',
                'recovery_episode_id',
                'recovery_cooldown_until',
                'recovery_batch_id',
            ]);
        });
    }
};

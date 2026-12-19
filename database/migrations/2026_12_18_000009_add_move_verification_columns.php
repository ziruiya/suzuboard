<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shard B5: convergence-verification bookkeeping on v2_shard_move.
 *
 * Design 7.2 makes convergence a three-part judgement; the third part
 * (a re-pull after one client refresh cycle still agrees) needs a
 * durable record of the first successful verification: verify_first_at
 * (unix time of the first pull that matched the target set) and
 * verify_set_hash (sha256 of the pulled server-id set at that time).
 * The executor writes these while the move is committed; converged is
 * only reachable from a later verification whose set hash still
 * matches after at least one refresh interval has elapsed.
 *
 * Author checklist (database/migrations/README.md):
 * 1. Copy field reconciliation - none.
 * 2. Assertions before drop - nothing is dropped.
 * 3. down() - intentionally empty (INV-07 retention).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn("v2_shard_move", "verify_first_at")) {
            Schema::table("v2_shard_move", function (Blueprint $table) {
                $table->unsignedInteger("verify_first_at")->nullable();
            });
        }
        if (!Schema::hasColumn("v2_shard_move", "verify_set_hash")) {
            Schema::table("v2_shard_move", function (Blueprint $table) {
                $table->string("verify_set_hash", 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: retained on rollback (INV-07).
    }
};

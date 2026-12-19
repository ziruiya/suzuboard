<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// SG-04-R2-R1 (GPT R3 ruling, option A): a token-uniqueness guarantee
// that covers every generation path and cannot lapse mid-transaction.
//  - UNIQUE index on v2_user.token: same-column duplicates become
//    impossible at the database level for ANY write path (rotation,
//    registration, admin creation), independent of application locking.
//  - Singleton guard row: the cross-column check (candidate vs the
//    token and prev_token columns) runs while holding this row's lock
//    inside the same transaction as the write, so the serialization
//    has no lease that could expire while a transaction is blocked.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_user', function (Blueprint $table) {
            $table->unique('token', 'v2_user_token_unique');
        });

        Schema::create('suzu_token_rotation_guard', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
        });
        DB::table('suzu_token_rotation_guard')->insert(['id' => 1]);
    }

    public function down(): void
    {
        // migration-guard: exempt - down() rollback drops table 'suzu_token_rotation_guard' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('suzu_token_rotation_guard');

        Schema::table('v2_user', function (Blueprint $table) {
            $table->dropUnique('v2_user_token_unique');
        });
    }
};

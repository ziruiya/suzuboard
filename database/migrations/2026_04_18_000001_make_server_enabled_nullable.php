<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_server', function (Blueprint $table) {
            $table->boolean('enabled')->nullable()->default(true)->change();
        });
    }

    public function down(): void
    {
        // R2-P2-003 (F-D-02-25): the original down() only re-applied
        // ->default(true)->change(): it never backfilled the NULLs up()
        // made legal and never declared nullable(false), so on MySQL the
        // rollback either failed on existing NULL rows or silently left
        // the column nullable (up/down asymmetric). Backfill first
        // (NULL meant "no explicit choice"; the pre-up default was true),
        // then restore NOT NULL explicitly.
        DB::table('v2_server')->whereNull('enabled')->update(['enabled' => true]);

        Schema::table('v2_server', function (Blueprint $table) {
            $table->boolean('enabled')->nullable(false)->default(true)->change();
        });
    }
};

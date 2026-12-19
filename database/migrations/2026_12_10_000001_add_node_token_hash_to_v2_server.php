<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table("v2_server", function (Blueprint $table) {
            $table->string("node_token_hash", 64)->nullable();
            $table->string("node_token_prev_hash", 64)->nullable()->after("node_token_hash");
            $table->unsignedBigInteger("node_token_prev_expires_at")->nullable()->after("node_token_prev_hash");
        });
    }

    public function down(): void
    {
        Schema::table("v2_server", function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops the columns added by up() | approval: D-P1-01 batch A (user order 2026-12-10; primary review PASS)
            $table->dropColumn(["node_token_hash", "node_token_prev_hash", "node_token_prev_expires_at"]);
        });
    }
};

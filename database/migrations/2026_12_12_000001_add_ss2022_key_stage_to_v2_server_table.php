<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * BF A-route (D-P1-02 addendum): per-node SS2022 key transition
     * stage (v2_server.ss2022_key_stage).
     *
     *   0 = unstaged (pre-staging default; semantics unchanged)
     *   1 = dual-accept open, subscription still on the legacy key
     *   2 = dual-accept open, subscription on the stored random key
     *   3 = closed; stored key only (new nodes are born here)
     *
     * The column only steers how ServerKeyResolver resolves and
     * advertises keys; adding it changes nothing on the wire. Stage
     * moves are made by ss2022:backfill-keys (writes the key, opens
     * stage 1) and ss2022:advance-key (1 -> 2 -> 3), never by hand.
     */
    public function up(): void
    {
        // F-D-04-09: idempotent - skip when the table is missing or
        // the column already exists, so a re-run completes instead of
        // failing on a duplicate column.
        if (!Schema::hasTable('v2_server') || Schema::hasColumn('v2_server', 'ss2022_key_stage')) {
            return;
        }

        Schema::table('v2_server', function (Blueprint $table) {
            $table->unsignedTinyInteger('ss2022_key_stage')->default(0)->after('ss2022_key');
        });
    }

    public function down(): void
    {
        Schema::table('v2_server', function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops the column added by up() | approval: BF batch A-route (user order 2026-12-10; review package bf-keys-20261212)
            $table->dropColumn('ss2022_key_stage');
        });
    }
};

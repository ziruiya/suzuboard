<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * D-P1-02: per-node random Shadowsocks 2022 server key material.
     *
     * Stores base64(random_bytes(32)) generated per node. While the
     * column is null the node still runs on the legacy timestamp-MD5
     * derivation (transition window); once filled, the node's server
     * key no longer depends on any public value. Filling is done by
     * the Server created-hook for new nodes and by the
     * `ss2022:backfill-keys` command for existing ones — this
     * migration only adds the column and changes nothing on the wire.
     */
    public function up(): void
    {
        // F-D-04-03: idempotent - skip when the table is missing or
        // the column already exists, so a re-run completes instead of
        // failing on a duplicate column.
        if (!Schema::hasTable('v2_server') || Schema::hasColumn('v2_server', 'ss2022_key')) {
            return;
        }

        Schema::table('v2_server', function (Blueprint $table) {
            $table->string('ss2022_key', 64)->nullable()->after('cert_config');
        });
    }

    public function down(): void
    {
        Schema::table('v2_server', function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops the column added by up() | approval: D-P1-02 batch BF (user order 2026-12-10; primary review PASS_WITH_FILING)
            $table->dropColumn('ss2022_key');
        });
    }
};

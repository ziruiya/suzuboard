<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddColumnAlpnToServerHysteriaTable extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('v2_server_hysteria', function (Blueprint $table) {
            // F-D-01-13: alpn was created as a tinyInteger enum
            // (0:hysteria, 1:http/1.1, 2:h2, 3:h3), but ALPN values are
            // strings ('h2', 'h3', ...) everywhere downstream: the
            // unified-table migration 2025_01_05 rebuilds this column as
            // string in its down() and current protocol code reads
            // protocol_settings.alpn as string/array. The column is
            // created as string here so the type lineage is consistent.
            // NOTE: this migration has already run in production; editing
            // the source only affects fresh installs / replays (Laravel
            // records migration name + batch only) and does not alter
            // any already-migrated database.
            $table->string('alpn')->nullable()->comment('ALPN (string form, e.g. h2, h3)');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('v2_server_hysteria', function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops column(s) added by up() (alpn); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn('alpn');
        });
    }
}

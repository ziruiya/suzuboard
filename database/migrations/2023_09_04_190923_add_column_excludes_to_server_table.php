<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddColumnExcludesToServerTable extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('v2_server_hysteria', function (Blueprint $table) {
            $table->text("excludes")->nullable()->after('tags');
        });
        Schema::table('v2_server_shadowsocks', function (Blueprint $table) {
            $table->text("excludes")->nullable()->after('tags');
        });
        Schema::table('v2_server_trojan', function (Blueprint $table) {
            $table->text("excludes")->nullable()->after('tags');
        });
        Schema::table('v2_server_vless', function (Blueprint $table) {
            $table->text("excludes")->nullable()->after('tags');
        });
        Schema::table('v2_server_vmess', function (Blueprint $table) {
            $table->text("excludes")->nullable()->after('tags');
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
            // migration-guard: exempt - down() rollback drops column(s) added by up() (excludes); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn('excludes');
        });
        Schema::table('v2_server_shadowsocks', function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops column(s) added by up() (excludes); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn('excludes');
        });
        Schema::table('v2_server_trojan', function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops column(s) added by up() (excludes); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn('excludes');
        });
        Schema::table('v2_server_vless', function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops column(s) added by up() (excludes); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn('excludes');
        });
        Schema::table('v2_server_vmess', function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops column(s) added by up() (excludes); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn('excludes');
        });
    }
}

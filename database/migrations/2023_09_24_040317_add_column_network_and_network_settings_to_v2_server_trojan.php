<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddColumnNetworkAndNetworkSettingsToV2ServerTrojan extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('v2_server_trojan', function (Blueprint $table) {
            $table->string('network', 11)->default('tcp')->after('server_name')->comment('传输协议');
            $table->text('networkSettings')->nullable()->after('network')->comment('传输协议配置');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('v2_server_trojan', function (Blueprint $table) {
            // migration-guard: exempt - down() rollback drops column(s) added by up() (network); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn(["network","networkSettings"]);
        });
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateV2SettingsTable extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::create('v2_settings', function (Blueprint $table) {
            $table->id();
            $table->string('group')->comment('设置分组')->nullable();
            $table->string('type')->comment('设置类型')->nullable();
            $table->string('name')->comment('设置名称')->unique();
            $table->string('value')->comment('设置值')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        // migration-guard: exempt - down() rollback drops table 'v2_settings' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('v2_settings');
    }
}

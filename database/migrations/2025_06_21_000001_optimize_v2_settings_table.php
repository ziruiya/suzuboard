<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

class OptimizeV2SettingsTable extends Migration
{
  /**
   * Run the migrations.
   *
   * @return void
   */
  public function up()
  {
    Schema::table('v2_settings', function (Blueprint $table) {
      // 将 value 字段改为 MEDIUMTEXT，支持最大16MB内容
      $table->mediumText('value')->nullable()->change();
      // 添加优化索引
      $table->index('name', 'idx_setting_name');
    });
  }

  /**
   * Reverse the migrations.
   *
   * @return void
   */
  public function down()
  {
    // F-D-01-33: up() widened value to MEDIUMTEXT; narrowing it back to
    // string(255) would truncate (or fail on) any setting value longer
    // than 255 characters written while up() was in effect. Fail
    // explicitly before altering the schema instead of losing data.
    $tooLong = DB::table('v2_settings')
      ->whereRaw('LENGTH(value) > 255')
      ->count();
    if ($tooLong > 0) {
      throw new RuntimeException(
        "Cannot roll back v2_settings optimisation: {$tooLong} row(s) hold value longer than 255 characters that string(255) cannot represent. Resolve those rows first."
      );
    }
    Schema::table('v2_settings', function (Blueprint $table) {
      $table->string('value')->nullable()->change();
      $table->dropIndex('idx_setting_name');
    });
  }
}
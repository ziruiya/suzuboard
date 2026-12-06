<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('autoheal_objects', function (Blueprint $table) {
            $table->dateTime('lifecycle_effective_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('autoheal_objects', function (Blueprint $table) {
            $table->dropColumn('lifecycle_effective_at');
        });
    }
};

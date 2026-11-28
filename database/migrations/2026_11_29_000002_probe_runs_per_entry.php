<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M-12-R1: probe plan granularity is per (probe_point, entry, slot) -
 * a point-level slot hid partial sampling (1 of 29 entries done read as
 * 100%). The plan key becomes the individual planned sample.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('autoheal_probe_runs', function (Blueprint $table) {
            $table->dropUnique('autoheal_probe_runs_unique');
            $table->unsignedBigInteger('entry_id')->nullable();
            $table->unique(['probe_point', 'entry_id', 'scheduled_at'], 'autoheal_probe_runs_sample_unique');
        });
    }

    public function down(): void
    {
        Schema::table('autoheal_probe_runs', function (Blueprint $table) {
            $table->dropUnique('autoheal_probe_runs_sample_unique');
            $table->dropColumn('entry_id');
            $table->unique(['probe_point', 'scheduled_at'], 'autoheal_probe_runs_unique');
        });
    }
};

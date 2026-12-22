<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
        });

        // F-D-03-23: a nullable entry_id would void the new unique key —
        // MySQL/SQLite unique indexes do not constrain NULLs, so
        // un-backfilled rows could repeat (probe_point, scheduled_at)
        // without limit and the per-entry plan uniqueness would not
        // exist for them. Pre-existing rows are point-level plans from
        // before this migration; fold them onto the sentinel entry_id 0
        // (the legacy unique(probe_point, scheduled_at) guarantees this
        // cannot collide), then make the column NOT NULL with default 0
        // so no future row can escape the key either. The only writer
        // (Autoheal SystemChecks materialiser) always passes a real
        // entry_id, so 0 unambiguously means "legacy point-level row".
        DB::table('autoheal_probe_runs')->whereNull('entry_id')->update(['entry_id' => 0]);

        Schema::table('autoheal_probe_runs', function (Blueprint $table) {
            $table->unsignedBigInteger('entry_id')->default(0)->nullable(false)->change();
            $table->unique(['probe_point', 'entry_id', 'scheduled_at'], 'autoheal_probe_runs_sample_unique');
        });
    }

    public function down(): void
    {
        // F-D-03-24: precheck BEFORE any DDL. up() legalised several
        // entries per (probe_point, scheduled_at); if any such slot
        // exists, the old unique(probe_point, scheduled_at) cannot be
        // rebuilt and the old code died after dropping entry_id,
        // stranding the table half-rolled-back. Abort here instead.
        if (Schema::hasTable('autoheal_probe_runs') && Schema::hasColumn('autoheal_probe_runs', 'entry_id')) {
            $duplicates = DB::table('autoheal_probe_runs')
                ->selectRaw('probe_point, scheduled_at, COUNT(*) as dup_count')
                ->groupBy('probe_point', 'scheduled_at')
                ->havingRaw('COUNT(*) > 1')
                ->limit(10)
                ->get();
            if ($duplicates->isNotEmpty()) {
                $summary = $duplicates
                    ->map(fn ($row) => $row->probe_point . '@' . $row->scheduled_at . ' x' . $row->dup_count)
                    ->implode(', ');
                throw new \RuntimeException(
                    'F-D-03-24 rollback aborted: multiple entries share (probe_point, scheduled_at) slots (' . $summary
                    . ') and the legacy unique(probe_point, scheduled_at) cannot be rebuilt over them. '
                    . 'No DDL has been executed; retire the per-entry runs first.'
                );
            }
        }
        Schema::table('autoheal_probe_runs', function (Blueprint $table) {
            $table->dropUnique('autoheal_probe_runs_sample_unique');
            // migration-guard: exempt - down() rollback drops column(s) added by up() (entry_id); values are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            $table->dropColumn('entry_id');
            $table->unique(['probe_point', 'scheduled_at'], 'autoheal_probe_runs_unique');
        });
    }
};

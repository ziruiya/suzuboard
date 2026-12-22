<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('autoheal_corrections', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('target_table', 64);
            $table->unsignedBigInteger('target_id');
            $table->unsignedBigInteger('object_id')->nullable();
            $table->string('correction_type', 64);
            $table->json('detail')->nullable();
            $table->string('actor', 64);
            $table->dateTime('created_at');
            $table->index(['target_table', 'target_id']);
        });
        $this->changeStatuses(true);
    }

    public function down(): void
    {
        // F-D-03-37: never rewrite CORRECTED rows into ordinary terminal
        // states on rollback — that would erase the fact a correction
        // ever happened and falsify the audit history. If any corrected
        // rows exist, refuse the rollback; the status vocabulary stays
        // widened until the corrected history is dispositioned by a
        // forward migration instead.
        foreach (['autoheal_root_events', 'autoheal_sim_transactions'] as $table) {
            if (Schema::hasTable($table)) {
                $corrected = DB::table($table)->where('status', 'CORRECTED')->count();
                if ($corrected > 0) {
                    throw new \RuntimeException(
                        "F-D-03-37 rollback aborted: {$corrected} row(s) in {$table} carry status CORRECTED; "
                        . 'rolling back must not rewrite correction history into RESOLVED/CANCELLED. '
                        . 'Disposition the corrected rows with a forward migration first.'
                    );
                }
            }
        }
        $this->changeStatuses(false);
        // migration-guard: exempt - down() rollback drops table 'autoheal_corrections' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
        Schema::dropIfExists('autoheal_corrections');
    }

    private function changeStatuses(bool $includeCorrected): void
    {
        $definitions = [
            'autoheal_root_events' => ['OPEN', 'RESOLVED'],
            'autoheal_sim_transactions' => ['PLANNED', 'VERIFYING', 'DONE', 'UNKNOWN', 'CANCELLED'],
        ];
        foreach ($definitions as $table => $values) {
            $default = $values[0];
            if ($includeCorrected) {
                $values[] = 'CORRECTED';
            }
            if (DB::getDriverName() === 'mysql') {
                $enum = "'" . implode("','", $values) . "'";
                DB::statement("ALTER TABLE `$table` MODIFY COLUMN `status` ENUM($enum) NOT NULL DEFAULT '$default'");
            } else {
                Schema::table($table, function (Blueprint $blueprint) use ($table, $values, $default) {
                    $blueprint->enum('status', $values)->default($default)->change();
                    // SQLite rebuilds the table and introspection omits CHECK constraints.
                    if ($table === 'autoheal_root_events') {
                        $blueprint->enum('fault_domain', ['BACKEND', 'PATH', 'EXTERNAL', 'CONTROL_PLANE', 'UNKNOWN'])->change();
                    } else {
                        $blueprint->enum('mode', ['SIMULATED'])->default('SIMULATED')->change();
                    }
                });
            }
        }
    }
};

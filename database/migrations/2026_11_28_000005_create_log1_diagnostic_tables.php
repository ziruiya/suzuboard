<?php

use App\Services\Log1\Schema as Log1;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('log_user_node_activity_5m', function (Blueprint $table) {
            $table->dateTime('window_start_utc');
            $table->dateTime('window_end_utc');
            $table->integer('node_id');
            $table->unsignedBigInteger('user_id');
            $table->integer('agent_generation');
            $this->userMetrics($table, false);
            $table->primary(['window_start_utc', 'node_id', 'user_id'], 'log_m1_user_window_pk');
            $table->index(['node_id', 'user_id', 'window_start_utc'], 'log_m1_user_history');
        });

        Schema::create('log_node_auth_5m', function (Blueprint $table) {
            $table->dateTime('window_start_utc');
            $table->integer('node_id');
            $table->string('inbound_protocol', 16);
            $table->unsignedInteger('auth_rejected_count');
            $table->enum('result_class', Log1::RESULTS);
            $table->unsignedInteger('connections_total');
            $table->primary(['window_start_utc', 'node_id', 'inbound_protocol', 'result_class'], 'log_m1_auth_window_pk');
        });

        Schema::create('log_entry_activity_5m', function (Blueprint $table) {
            $table->dateTime('window_start_utc');
            $table->unsignedBigInteger('entry_id');
            $table->unsignedBigInteger('mapping_id');
            $table->unsignedInteger('active_users');
            $table->unsignedBigInteger('connections_opened');
            $table->unsignedBigInteger('active_peak');
            foreach (Log1::BYTES as $field) {
                $table->unsignedBigInteger($field);
            }
            foreach (['fail_ratio', 'top5_conn_share', 'top5_bytes_share'] as $field) {
                $table->decimal($field, 5, 4);
            }
            $table->primary(['window_start_utc', 'entry_id']);
        });

        Schema::create('log_user_node_hourly', function (Blueprint $table) {
            $table->dateTime('hour_start_utc');
            $table->integer('node_id');
            $table->unsignedBigInteger('user_id');
            $table->integer('agent_generation');
            $this->userMetrics($table, true);
            $table->primary(['hour_start_utc', 'node_id', 'user_id']);
            $table->index(['user_id', 'node_id', 'hour_start_utc'], 'log_m1_hourly_history');
        });

        Schema::create('log_baseline_quantiles', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id');
            $table->integer('node_id');
            $table->unsignedSmallInteger('bucket');
            foreach (['connections', 'bytes'] as $metric) {
                foreach ([50, 95, 99] as $percentile) {
                    $table->unsignedBigInteger("p{$percentile}_$metric");
                }
            }
            $table->unsignedInteger('sample_windows');
            $table->dateTime('computed_at')->index();
            $table->primary(['user_id', 'node_id', 'bucket']);
        });

        Schema::create('log_anomaly_marks', function (Blueprint $table) {
            // MySQL requires the partition column in every unique key.
            $table->unsignedBigInteger('id', true);
            $table->dateTime('window_start_utc');
            $table->string('rule_key', 48);
            $table->enum('subject_type', ['user_node', 'entry']);
            $table->string('subject_id', 64);
            $table->decimal('observed_value', 14, 4);
            $table->decimal('baseline_value', 14, 4)->nullable();
            $table->string('note', 255)->nullable();
            if (DB::getDriverName() === 'mysql') {
                $table->primary(['id', 'window_start_utc']);
            }
            $table->unique(['window_start_utc', 'rule_key', 'subject_type', 'subject_id'], 'log_m1_mark_identity');
        });

        foreach ([false, true] as $hourly) {
            $time = $hourly ? 'hour_start_utc' : 'window_start_utc';
            Schema::create($hourly ? 'log_entry_category_hourly' : 'log_entry_category_5m', function (Blueprint $table) use ($hourly, $time) {
                $table->dateTime($time);
                $table->unsignedBigInteger('entry_id');
                $table->unsignedBigInteger('mapping_id')->nullable($hourly);
                $table->enum('category', Log1::CATEGORIES);
                foreach (Log1::CATEGORY_COUNTS as $field) {
                    $table->unsignedBigInteger($field);
                }
                $table->integer('asn_table_version')->nullable($hourly);
                $key = [$time, 'entry_id'];
                if (!$hourly) {
                    $key[] = 'mapping_id';
                }
                $table->primary([...$key, 'category']);
            });
        }

        Schema::create('log_m1_state', function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->dateTime('started_at');
            $table->enum('cleanup_status', ['idle', 'running', 'ok', 'failed'])->default('idle');
            $table->dateTime('cleanup_started_at')->nullable();
            $table->dateTime('cleanup_finished_at')->nullable();
            $table->unsignedInteger('pending_count')->default(0);
            $table->unsignedBigInteger('refused_reports')->default(0);
            $table->unsignedBigInteger('expired_reports')->default(0);
        });
        DB::table('log_m1_state')->insert(['id' => 1, 'started_at' => now('UTC')->format('Y-m-d H:i:s')]);

        Schema::create('log_m1_generations', function (Blueprint $table) {
            $table->integer('node_id');
            $table->integer('agent_generation');
            $table->dateTime('first_window_utc');
            $table->primary(['node_id', 'agent_generation']);
        });

        Schema::create('log_m1_inbox', function (Blueprint $table) {
            $table->id();
            $table->integer('node_id');
            $table->integer('agent_generation');
            $table->dateTime('window_start_utc')->index();
            $table->dateTime('received_at');
            $table->char('digest', 64);
            $table->unsignedBigInteger('dropped_total');
            $table->unsignedBigInteger('observed_connections');
            $table->text('categories')->nullable();
            $table->mediumText('report_rows')->nullable();
            $table->enum('status', ['pending', 'applied', 'superseded', 'expired'])->default('pending');
            $table->boolean('rollup_pending')->default(false);
            $table->boolean('mark_pending')->default(false);
            $table->unique(['node_id', 'agent_generation', 'window_start_utc'], 'log_m1_report_identity');
            $table->index(['status', 'id']);
            $table->index(['rollup_pending', 'window_start_utc']);
            $table->index(['mark_pending', 'window_start_utc']);
        });

        // F-D-03-17: was App\Services\Log1\Retention::provision().
        // At this point of the chain the LOG-2 tables do not exist yet,
        // so the service's hasTable-filtered registry reduced to exactly
        // the LOG-1 set snapshotted here.
        $this->provisionPartitions([
            'log_user_node_activity_5m' => ['window_start_utc', 7],
            'log_node_auth_5m' => ['window_start_utc', 7],
            'log_entry_activity_5m' => ['window_start_utc', 7],
            'log_entry_category_5m' => ['window_start_utc', 7],
            'log_user_node_hourly' => ['hour_start_utc', 30],
            'log_entry_category_hourly' => ['hour_start_utc', 30],
            'log_anomaly_marks' => ['window_start_utc', 30],
        ]);
    }

    /**
     * F-D-03-17 / F-D-03-28: partition provisioning frozen into the
     * migration. This is a verbatim snapshot of the provisioning step
     * App\Services\Log1\Retention::provision() performed at this point
     * of the migration chain (MySQL only, skip already-partitioned
     * tables, daily partitions from the retention cutoff through
     * today + 3 days, plus the p_future catch-all), with the partition
     * registry written out literally. A historical migration must not
     * depend on the current implementation of an application service:
     * if the service is ever changed, re-running this migration in a
     * fresh environment must still produce the schema it produced when
     * it was written.
     *
     * @param array<string, array{0: string, 1: int}> $registry table => [partition column, retention days]
     */
    private function provisionPartitions(array $registry): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        $now = \Carbon\CarbonImmutable::now('UTC');
        foreach ($registry as $table => [$column, $days]) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            $alreadyPartitioned = DB::table('information_schema.PARTITIONS')
                ->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', $table)
                ->whereNotNull('PARTITION_NAME')->exists();
            if ($alreadyPartitioned) {
                continue;
            }
            $first = $now->startOfDay()->subDays($days);
            $last = $now->startOfDay()->addDays(3);
            $definitions = [];
            for ($day = $first; $day->lte($last); $day = $day->addDay()) {
                $name = $day->format('\\pYmd');
                $upper = $day->addDay()->toDateTimeString();
                $definitions[] = "PARTITION $name VALUES LESS THAN ('$upper')";
            }
            $daily = implode(', ', $definitions);
            DB::statement("ALTER TABLE `$table` PARTITION BY RANGE COLUMNS (`$column`) ($daily, PARTITION p_future VALUES LESS THAN (MAXVALUE))");
        }
    }

    private function userMetrics(Blueprint $table, bool $hourly): void
    {
        foreach (Log1::USER_COUNTS as $field) {
            $hourly ? $table->unsignedBigInteger($field) : $table->unsignedInteger($field);
        }
        $table->decimal('active_average', 8, 2);
        foreach (Log1::BYTES as $field) {
            $table->unsignedBigInteger($field);
        }
        $table->unsignedInteger('observed_seconds');
        $table->enum('sample_quality', ['full', 'degraded']);
    }

    public function down(): void
    {
        foreach ([...array_keys(Log1::PARTITIONS), 'log_baseline_quantiles', 'log_m1_inbox', 'log_m1_generations', 'log_m1_state'] as $table) {
            // migration-guard: exempt - down() rollback drops table '?' created by up(); its rows are discarded on rollback by design | approval: PENDING-OWNER (stock registration, J2 2026-12-10)
            Schema::dropIfExists($table);
        }
    }
};

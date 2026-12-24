<?php

namespace App\Services\Log1;

use Carbon\CarbonImmutable;
use App\Services\Log2\Schema as Log2Schema;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema as DatabaseSchema;
use RuntimeException;
use Throwable;

class Retention
{
    public static function cutoff(CarbonImmutable $now, int $days): CarbonImmutable
    {
        return $now->startOfDay()->subDays($days);
    }

    public static function provision(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        $now = CarbonImmutable::now('UTC');
        foreach (self::partitionsRegistry() as $table => [$column, $days]) {
            $names = DB::table('information_schema.PARTITIONS')
                ->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', $table)
                ->whereNotNull('PARTITION_NAME')
                ->orderBy('PARTITION_ORDINAL_POSITION')->pluck('PARTITION_NAME')->all();
            if (!$names) {
                $daily = self::definitions(self::cutoff($now, $days), $now->startOfDay()->addDays(3));
                DB::statement("ALTER TABLE `$table` PARTITION BY RANGE COLUMNS (`$column`) ($daily, PARTITION p_future VALUES LESS THAN (MAXVALUE))");
                continue;
            }
            // F-P-22-03: "any partition exists" is not "fully provisioned".
            // A half-partitioned table (missing p_future, or missing daily
            // segments) must be healed here, otherwise partitions() throws
            // on the missing p_future and the retention chain never recovers.
            $dailyNames = array_values(array_filter(
                $names,
                fn ($name) => preg_match('/\Ap[0-9]{8}\z/', (string) $name),
            ));
            $complete = end($names) === 'p_future' && $dailyNames
                && self::missingDailyPartitions($dailyNames, self::cutoff($now, $days), $now->startOfDay()->addDays(3)) === [];
            if ($complete) {
                continue;
            }
            if (end($names) !== 'p_future') {
                // No trailing MAXVALUE partition to reorganize: append one.
                // Existing partitions keep their bounds; rows at/after the
                // last bound land in p_future.
                DB::statement("ALTER TABLE `$table` ADD PARTITION (PARTITION p_future VALUES LESS THAN (MAXVALUE))");
                $names[] = 'p_future';
            }
            $missing = self::missingDailyPartitions(
                $dailyNames,
                $dailyNames ? CarbonImmutable::createFromFormat('!Ymd', substr((string) end($dailyNames), 1), 'UTC')->addDay()
                    : self::cutoff($now, $days),
                $now->startOfDay()->addDays(3),
            );
            if ($missing !== []) {
                $first = $missing[0];
                $last = $missing[count($missing) - 1];
                $daily = self::definitions($first, $last);
                DB::statement("ALTER TABLE `$table` REORGANIZE PARTITION p_future INTO ($daily, PARTITION p_future VALUES LESS THAN (MAXVALUE))");
            }
        }
    }

    public function clean(CarbonImmutable $now, callable $output): void
    {
        $mysql = DB::getDriverName() === 'mysql';
        $lock = 'log1:retention:' . sha1(DB::getDatabaseName());
        if ($mysql && !(int) DB::selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lock], false)->acquired) {
            throw new RuntimeException('LOG-1 retention is already running');
        }
        // Non-MySQL drivers have no GET_LOCK; hold a cache lock for the
        // whole clean (state writes included) so prune cannot re-enter.
        $cacheLock = null;
        if (!$mysql) {
            $cacheLock = Cache::lock($lock, 3600);
            if (!$cacheLock->acquire()) {
                throw new RuntimeException('LOG-1 retention is already running');
            }
        }

        $state = DB::table('log_m1_state')->where('id', 1);
        try {
            $state->update([
                'cleanup_status' => 'running', 'cleanup_started_at' => $now->toDateTimeString(),
                'cleanup_finished_at' => null,
            ]);
            $this->prune($now, $output);
            $state->update([
                'cleanup_status' => 'ok', 'cleanup_finished_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
            ]);
        } catch (Throwable $error) {
            $state->update([
                'cleanup_status' => 'failed', 'cleanup_finished_at' => CarbonImmutable::now('UTC')->toDateTimeString(),
            ]);
            throw $error;
        } finally {
            if ($mysql) {
                DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$lock], false);
            }
            $cacheLock?->release();
        }
    }

    public function status(callable $output): void
    {
        $state = DB::table('log_m1_state')->where('id', 1)->first();
        if ($state === null) {
            $output('cleanup_status=missing (log_m1_state state row is absent)');
        } else {
            $output("cleanup_status=$state->cleanup_status started_at=" . ($state->cleanup_started_at ?? 'none')
                . ' finished_at=' . ($state->cleanup_finished_at ?? 'none') . ' (UTC)');
            $output("pending=$state->pending_count refused_reports=$state->refused_reports expired_reports=$state->expired_reports");
        }

        if (DB::getDriverName() === 'mysql') {
            foreach (array_keys(self::partitionsRegistry()) as $table) {
                $latest = $this->inventory($table)->where('PARTITION_NAME', '!=', 'p_future')->max('PARTITION_NAME');
                $output("$table latest_daily_partition=" . ($latest ?? 'missing'));
            }
        }
    }

    private function prune(CarbonImmutable $now, callable $output): void
    {
        // Expire queue work before retiring the corresponding storage ranges.
        DB::transaction(function () use ($now, $output) {
            $state = DB::table('log_m1_state')->where('id', 1)->lockForUpdate()->first();
            $expired = DB::table('log_m1_inbox')->where('window_start_utc', '<', self::cutoff($now, 7)->toDateTimeString());
            $dropped = (clone $expired)->where('status', 'pending')->count();
            $removed = $expired->delete();
            DB::table('log_m1_state')->where('id', 1)->update([
                'pending_count' => $state->pending_count - $dropped,
                'expired_reports' => $state->expired_reports + $dropped,
            ]);
            $output("log_m1_inbox expired=$removed pending_dropped=$dropped total_expired_reports=" . ($state->expired_reports + $dropped));
        }, 3);

        if (DatabaseSchema::hasTable('log_forensic_inbox')) {
            $forensicCutoff = self::cutoff($now, 3)->toDateTimeString();
            [$forensicRemoved, $forensicPending] = DB::transaction(function () use ($forensicCutoff) {
                $state = DB::table('log_forensic_state')->where('id', 1)->lockForUpdate()->first();
                DB::table('log_forensic_windows')->where('window_start_utc', '<', $forensicCutoff)
                    ->orderBy('node_id')->orderBy('window_start_utc')->orderBy('agent_generation')
                    ->lockForUpdate()->get();
                $expired = DB::table('log_forensic_inbox')->where('window_start_utc', '<', $forensicCutoff);
                $pending = (clone $expired)->where('status', 'pending')->count();
                $removed = $expired->delete();
                DB::table('log_forensic_windows')->where('window_start_utc', '<', $forensicCutoff)->delete();
                DB::table('log_forensic_generations')->whereNotExists(function ($query) use ($forensicCutoff) {
                    $query->selectRaw('1')->from('log_forensic_windows as retained_windows')
                        ->whereColumn('retained_windows.node_id', 'log_forensic_generations.node_id')
                        ->whereColumn('retained_windows.agent_generation', 'log_forensic_generations.agent_generation')
                        ->where('retained_windows.window_start_utc', '>=', $forensicCutoff);
                })->delete();
                $pendingNow = DB::table('log_forensic_inbox')->where('status', 'pending')->count();
                DB::table('log_forensic_state')->where('id', 1)->update([
                    'pending_count' => $pendingNow,
                    'expired_reports' => (int) $state->expired_reports + $pending,
                ]);

                return [$removed, $pending];
            }, 3);
            $output("log_forensic_inbox expired=$forensicRemoved pending_dropped=$forensicPending");
        }

        foreach (self::partitionsRegistry() as $table => [$column, $days]) {
            $cutoff = self::cutoff($now, $days);
            if (DB::getDriverName() === 'mysql') {
                $output($this->partitions($table, $cutoff, $now->startOfDay()->addDays(3)));
            } else {
                $removed = DB::table($table)->where($column, '<', $cutoff->toDateTimeString())->delete();
                $output("$table cutoff={$cutoff->toDateString()} deleted=$removed (row cleanup)");
            }
        }
        $removed = DB::table('log_baseline_quantiles')
            ->where('computed_at', '<', self::cutoff($now, 30)->toDateTimeString())->delete();
        $output("log_baseline_quantiles deleted=$removed (snapshot key)");
    }

    public static function partitionsRegistry(): array
    {
        $registry = Schema::PARTITIONS + Log2Schema::PARTITIONS;

        return array_filter($registry, fn ($definition, $table) => DatabaseSchema::hasTable($table), ARRAY_FILTER_USE_BOTH);
    }

    private function partitions(string $table, CarbonImmutable $cutoff, CarbonImmutable $through): string
    {
        $names = $this->inventory($table)->orderBy('PARTITION_ORDINAL_POSITION')->pluck('PARTITION_NAME')->all();
        if (array_pop($names) !== 'p_future' || !$names) {
            throw new RuntimeException("Missing LOG-1 partitions for $table");
        }
        $latest = end($names);
        if (!is_string($latest) || !preg_match('/\Ap[0-9]{8}\z/', $latest)) {
            throw new RuntimeException("Unexpected LOG-1 partition name $latest for $table");
        }
        $latestDate = CarbonImmutable::createFromFormat('!Ymd', substr($latest, 1), 'UTC');
        if ($latestDate === false) {
            throw new RuntimeException("Unparseable LOG-1 partition name $latest for $table");
        }
        $next = $latestDate->addDay();
        if ($next->lte($through)) {
            $daily = self::definitions($next, $through);
            DB::statement("ALTER TABLE `$table` REORGANIZE PARTITION p_future INTO ($daily, PARTITION p_future VALUES LESS THAN (MAXVALUE))");
        }
        $keep = $cutoff->format('\\pYmd');
        $expired = array_filter($names, fn ($name) => preg_match('/\Ap[0-9]{8}\z/', $name) && $name < $keep);
        if ($expired) {
            DB::statement("ALTER TABLE `$table` DROP PARTITION " . implode(', ', $expired));
        }

        return "$table cutoff={$cutoff->toDateString()} daily_through={$through->toDateString()} dropped="
            . ($expired ? implode(',', $expired) : 'none');
    }

    private function inventory(string $table): Builder
    {
        return DB::table('information_schema.PARTITIONS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', $table);
    }

    /**
     * Daily partition days in [$first, $through] that have no pYYYYMMDD
     * partition yet (F-P-22-03 completeness check).
     *
     * @param list<string> $dailyNames
     * @return list<CarbonImmutable>
     */
    private static function missingDailyPartitions(array $dailyNames, CarbonImmutable $first, CarbonImmutable $through): array
    {
        $present = array_flip($dailyNames);
        $missing = [];
        for ($day = $first; $day->lte($through); $day = $day->addDay()) {
            if (!isset($present[$day->format('\\pYmd')])) {
                $missing[] = $day;
            }
        }

        return $missing;
    }

    private static function definitions(CarbonImmutable $first, CarbonImmutable $last): string
    {
        $definitions = [];
        for ($day = $first; $day->lte($last); $day = $day->addDay()) {
            $name = $day->format('\\pYmd');
            $upper = $day->addDay()->toDateTimeString();
            $definitions[] = "PARTITION $name VALUES LESS THAN ('$upper')";
        }

        return implode(', ', $definitions);
    }
}

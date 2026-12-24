<?php

namespace App\Services\Log1;

use App\Models\LogEntryMapping;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class Rollups
{
    public function __construct(private Inbox $inbox)
    {
    }

    public static function users(): Builder
    {
        return DB::table('log_user_node_activity_5m as users')
            ->join('log_m1_inbox as receipt', function ($join) {
                $join->on('receipt.node_id', '=', 'users.node_id')
                    ->on('receipt.window_start_utc', '=', 'users.window_start_utc')
                    ->on('receipt.agent_generation', '=', 'users.agent_generation')
                    ->where('receipt.status', 'applied');
            });
    }

    public function run(CarbonImmutable $now, int $limit, ?CarbonImmutable $replay = null): int
    {
        $processed = 0;
        for ($i = 0; $i < $limit; $i++) {
            $worked = DB::transaction(function () use ($now, $replay) {
                $this->inbox->lock();
                // F-P-22-07: the queue must select only the statuses the
                // closing update below can clear (applied/superseded). Any
                // other status still carrying rollup_pending would be
                // re-selected by min() every iteration, recomputing the same
                // window up to $limit times and starving later windows.
                $queue = DB::table('log_m1_inbox')->where('rollup_pending', true)
                    ->whereIn('status', ['applied', 'superseded'])
                    ->whereBetween('window_start_utc', [
                        Retention::cutoff($now, 7)->toDateTimeString(), $now->subMinutes(5)->toDateTimeString(),
                    ]);
                $window = $replay?->toDateTimeString() ?? $queue->min('window_start_utc');
                if (!$window) {
                    return false;
                }

                $at = CarbonImmutable::parse($window, 'UTC');
                $this->entries($window);
                $this->hourly($at->startOfHour());
                DB::table('log_m1_inbox')->where('window_start_utc', $window)
                    ->whereIn('status', ['applied', 'superseded'])
                    ->update(['rollup_pending' => false, 'mark_pending' => true]);

                return true;
            }, 3);
            if (!$worked) {
                break;
            }
            $processed++;
            if ($replay !== null) {
                break;
            }
        }

        return $processed;
    }

    public static function mapping(string $window): Collection
    {
        $windowEnd = CarbonImmutable::parse($window, 'UTC')->addMinutes(5)->toDateTimeString();
        $mappings = LogEntryMapping::query()->confirmed()
            ->where('valid_from', '<=', $window)
            ->where(fn ($query) => $query->whereNull('valid_to')->orWhere('valid_to', '>=', $windowEnd))
            ->get(['mapping_id', 'entry_id', 'backend_node_id', 'mapping_confidence']);
        $byEntry = $mappings->countBy('entry_id');

        return $mappings->groupBy('backend_node_id')->filter(function (Collection $group) use ($byEntry) {
            return $group->count() === 1 && $byEntry[$group->first()->entry_id] === 1
                && $group->first()->mapping_confidence !== 'AMBIGUOUS';
        })->map->first();
    }

    public static function entryUsers(string $window): Builder
    {
        return self::users()->where('users.window_start_utc', $window);
    }

    private function entries(string $window): void
    {
        $entry = DB::table('log_entry_activity_5m');
        $category = DB::table('log_entry_category_5m');
        (clone $entry)->where('window_start_utc', $window)->delete();
        (clone $category)->where('window_start_utc', $window)->delete();

        $mappings = self::mapping($window);
        $nodeRows = self::entryUsers($window)->whereIn('users.node_id', $mappings->keys())
            ->get(['users.node_id', 'users.connections_opened', 'users.active_peak', 'users.bytes_up',
                'users.bytes_down', 'users.connect_error_count'])->groupBy('node_id');
        foreach ($nodeRows as $node => $rows) {
            $mapping = $mappings[$node];
            $connections = $rows->sum('connections_opened');
            $up = $rows->sum('bytes_up');
            $down = $rows->sum('bytes_down');
            $entry->insert([
                'window_start_utc' => $window, 'entry_id' => $mapping->entry_id, 'mapping_id' => $mapping->mapping_id,
                'active_users' => $rows->count(),
                'connections_opened' => $connections,
                'active_peak' => $rows->sum('active_peak'),
                'bytes_up' => $up, 'bytes_down' => $down,
                'fail_ratio' => self::ratio($rows->sum('connect_error_count'), $connections),
                'top5_conn_share' => self::ratio($rows->pluck('connections_opened')->sortDesc()->take(5)->sum(), $connections),
                'top5_bytes_share' => self::ratio(
                    $rows->map(fn ($row) => $row->bytes_up + $row->bytes_down)->sortDesc()->take(5)->sum(),
                    $up + $down
                ),
            ]);
        }
        $receipts = DB::table('log_m1_inbox')->where('window_start_utc', $window)->where('status', 'applied')
            ->whereIn('node_id', $mappings->keys())->get(['node_id', 'categories']);
        foreach ($receipts as $receipt) {
            $mapping = $mappings[$receipt->node_id];
            $rows = json_decode($receipt->categories, true, 8, JSON_THROW_ON_ERROR);
            if ($rows) {
                $allowed = array_flip(['category', ...Schema::CATEGORY_COUNTS, 'asn_table_version']);
                $category->insert(array_map(fn ($row) => [
                    'window_start_utc' => $window, 'entry_id' => $mapping->entry_id, 'mapping_id' => $mapping->mapping_id,
                    ...array_intersect_key($row, $allowed),
                ], $rows));
            }
        }
    }

    private function hourly(CarbonImmutable $hour): void
    {
        $start = $hour->toDateTimeString();
        $end = $hour->addHour()->toDateTimeString();
        $users = DB::table('log_user_node_hourly');
        (clone $users)->where('hour_start_utc', $start)->delete();
        $select = self::users()->where('users.window_start_utc', '>=', $start)
            ->where('users.window_start_utc', '<', $end)
            ->groupBy('users.node_id', 'users.user_id')
            ->selectRaw('? AS hour_start_utc', [$start])->addSelect('users.node_id', 'users.user_id')
            ->selectRaw('MAX(users.agent_generation) AS agent_generation, MAX(active_peak) AS active_peak')
            ->selectRaw('MAX(concurrent_source_count) AS concurrent_source_count')
            ->selectRaw('ROUND(SUM(active_average * observed_seconds) * 1.0 / SUM(observed_seconds), 2) AS active_average')
            ->selectRaw("CASE WHEN SUM(observed_seconds) = 3600 AND MIN(CASE WHEN sample_quality = 'full' THEN 1 ELSE 0 END) = 1 THEN 'full' ELSE 'degraded' END AS sample_quality");
        $sums = array_values(array_diff([...Schema::USER_COUNTS, ...Schema::BYTES, 'observed_seconds'], ['active_peak', 'concurrent_source_count']));
        foreach ($sums as $field) {
            $select->selectRaw("SUM($field) AS $field");
        }
        $users->insertUsing([
            'hour_start_utc', 'node_id', 'user_id', 'agent_generation', 'active_peak', 'concurrent_source_count', 'active_average', 'sample_quality', ...$sums,
        ], $select);

        $categories = DB::table('log_entry_category_hourly');
        (clone $categories)->where('hour_start_utc', $start)->delete();
        $select = DB::table('log_entry_category_5m')->where('window_start_utc', '>=', $start)
            ->where('window_start_utc', '<', $end)->groupBy('entry_id', 'category')
            ->selectRaw('? AS hour_start_utc', [$start])->addSelect('entry_id', 'category')
            ->selectRaw('CASE WHEN MIN(mapping_id) = MAX(mapping_id) THEN MIN(mapping_id) END AS mapping_id')
            ->selectRaw('CASE WHEN MIN(asn_table_version) = MAX(asn_table_version) THEN MIN(asn_table_version) END AS asn_table_version')
            ->selectRaw('SUM(connections), SUM(bytes_up), SUM(bytes_down), MAX(active_users_estimate)');
        $categories->insertUsing([
            'hour_start_utc', 'entry_id', 'category', 'mapping_id', 'asn_table_version',
            ...Schema::CATEGORY_COUNTS,
        ], $select);
    }

    private static function ratio(int|float $count, int|float $total): float
    {
        return $total > 0 ? round($count / $total, 4) : 0.0;
    }
}

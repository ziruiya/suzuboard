<?php

namespace App\Services\Log1;

use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class Baselines
{
    public function recompute(CarbonImmutable $now): int
    {
        $at = $now->toDateTimeString();
        $cutoff = $now->startOfHour()->subDays(30)->toDateTimeString();
        $end = $now->startOfHour()->toDateTimeString();

        return DB::transaction(function () use ($at, $cutoff, $end) {
            $rows = DB::table('log_user_node_hourly')->where('hour_start_utc', '>=', $cutoff)
                ->where('hour_start_utc', '<', $end)->orderBy('user_id')->orderBy('node_id')->orderBy('hour_start_utc')
                ->select('user_id', 'node_id', 'hour_start_utc', 'connections_opened', 'bytes_up', 'bytes_down');
            $target = DB::table('log_baseline_quantiles');
            $target->delete();

            $identity = null;
            $buckets = [];
            $count = 0;
            foreach ($this->samples($rows) as $row) {
                $next = ['user_id' => $row->user_id, 'node_id' => $row->node_id];
                if ($next !== $identity && $identity !== null) {
                    $count += $this->store($identity, $buckets, $at);
                    $buckets = [];
                }
                $identity = $next;
                $hour = CarbonImmutable::parse($row->hour_start_utc, 'UTC');
                $bucket = ($hour->dayOfWeekIso - 1) * 24 + $hour->hour;
                $buckets[$bucket]['connections'][] = (int) $row->connections_opened;
                $buckets[$bucket]['bytes'][] = $row->bytes_up + $row->bytes_down;
            }

            return $count + ($identity === null ? 0 : $this->store($identity, $buckets, $at));
        }, 3);
    }

    private function samples(Builder $rows): Generator
    {
        $last = null;
        do {
            $page = (clone $rows)->when($last, fn (Builder $query) => $query->where(
                fn (Builder $after) => $after->where('user_id', '>', $last->user_id)
                    ->orWhere(fn (Builder $sameUser) => $sameUser->where('user_id', $last->user_id)
                        ->where('node_id', '>', $last->node_id))
                    ->orWhere(fn (Builder $samePair) => $samePair->where('user_id', $last->user_id)
                        ->where('node_id', $last->node_id)->where('hour_start_utc', '>', $last->hour_start_utc))
            ))->limit(1000)->get();
            yield from $page;
            $last = $page->last();
        } while ($page->count() === 1000);
    }

    private function store(array $identity, array $buckets, string $at): int
    {
        $rows = [];
        foreach ($buckets as $bucket => $metrics) {
            $row = $identity + ['bucket' => $bucket, 'computed_at' => $at, 'sample_windows' => count($metrics['bytes'])];
            foreach ($metrics as $metric => $values) {
                sort($values, SORT_NUMERIC);
                foreach ([50, 95, 99] as $p) {
                    $row["p{$p}_$metric"] = self::rank($values, $p / 100);
                }
            }
            $rows[] = $row;
        }
        foreach (array_chunk($rows, 50) as $chunk) {
            DB::table('log_baseline_quantiles')->insert($chunk);
        }

        return count($rows);
    }

    public static function rank(array $sorted, float $quantile): int|float|null
    {
        if (!$sorted) {
            return null;
        }
        // F-P-21-21: clamp the quantile into (0, 1] locally instead
        // of trusting config (Anomalies passes log1.*_quantile
        // straight through). quantile <= 0 used to index -1 —
        // undefined key, warning, null — and quantile > 1 indexed
        // past the end the same way.
        $quantile = max(0.01, min(1.0, $quantile));
        return $sorted[(int) ceil(count($sorted) * $quantile) - 1];
    }
}

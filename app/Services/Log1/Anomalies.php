<?php

namespace App\Services\Log1;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class Anomalies
{
    public function __construct(private Inbox $inbox)
    {
    }

    public function run(CarbonImmutable $now, int $limit): array
    {
        $windows = $marks = 0;
        for ($i = 0; $i < $limit; $i++) {
            $count = DB::transaction(function () use ($now) {
                $state = $this->inbox->lock();
                $queue = DB::table('log_m1_inbox')->where('mark_pending', true)
                    ->where('window_start_utc', '>=', Retention::cutoff($now, 7)->toDateTimeString());
                $window = $queue->min('window_start_utc');
                if (!$window) {
                    return null;
                }
                $at = CarbonImmutable::parse($window, 'UTC');
                $ready = CarbonImmutable::parse($state->started_at, 'UTC')->addDays(config('log1.learning_days'));
                $count = $this->mark($at, $ready);
                // A replay or replacement can alter a verdict on the subsequent window.
                $next = $at->addMinutes(5);
                if ($next->addMinutes(5)->lte($now)) {
                    $count += $this->mark($next, $ready);
                }
                $queue->where('window_start_utc', $window)->update(['mark_pending' => false]);

                return $count;
            }, 3);
            if ($count === null) {
                break;
            }
            $windows++;
            $marks += $count;
        }

        return ['windows' => $windows, 'marks_written' => $marks];
    }

    private function mark(CarbonImmutable $at, CarbonImmutable $ready): int
    {
        if ($at->lt($ready)) {
            return 0;
        }

        $window = $at->toDateTimeString();
        $target = DB::table('log_anomaly_marks');
        (clone $target)->where('window_start_utc', $window)->delete();
        $marks = [];
        $previous = $at->subMinutes(5)->toDateTimeString();
        $currentRows = Rollups::entryUsers($window)->get($this->columns())->groupBy('node_id');
        foreach ($currentRows as $node => $rows) {
            foreach ($rows->chunk(100) as $chunk) {
                $this->markUsers($at, $previous, $node, $chunk, $marks);
            }
        }

        $mappings = Rollups::mapping($window);
        foreach ($currentRows as $node => $rows) {
            $mapping = $mappings->get($node);
            $total = $rows->sum('connections_opened');
            if (!$mapping || !$total) {
                continue;
            }
            $share = $rows->max('connections_opened') / $total;
            if ($share >= config('log1.entry_user_share')) {
                $marks[] = $this->row($window, 'entry_user_concentration', 'entry', (string) $mapping->entry_id,
                    $share, config('log1.entry_user_share'));
            }
        }

        foreach (array_chunk($marks, 50) as $chunk) {
            $target->insert($chunk);
        }

        return count($marks);
    }

    private function markUsers(CarbonImmutable $at, string $previous, int $node, Collection $current, array &$marks): void
    {
        $window = $at->toDateTimeString();
        $slots = [];
        $sameSlot = [];
        for ($age = 1; $age <= 7; $age++) {
            $prior = $at->subDays($age);
            $sameSlot[] = $prior->toDateTimeString();
            $hour = $prior->startOfHour();
            for ($minute = 0; $minute < 60; $minute += 5) {
                $slots[] = $hour->addMinutes($minute)->toDateTimeString();
            }
        }
        $history = Rollups::users()->where('users.node_id', $node)
            ->whereIn('users.user_id', $current->pluck('user_id'))
            ->whereIn('users.window_start_utc', $slots)
            ->where('users.sample_quality', 'full')
            ->get($this->columns())->groupBy('user_id');
        $prior = Rollups::entryUsers($previous)->where('users.node_id', $node)
            ->whereIn('users.user_id', $current->pluck('user_id'))->get($this->columns())->keyBy('user_id');

        foreach ($current as $row) {
            $subject = "$node:{$row->user_id}";
            $samples = $history->get($row->user_id, collect());
            $median = $samples->whereIn('window_start_utc', $sameSlot)->median('connections_opened');
            $peak = $this->quantile($samples->pluck('active_peak'), config('log1.concurrency_quantile'));
            $bytes = $this->quantile($samples->map(fn ($sample) => $sample->bytes_up + $sample->bytes_down), config('log1.bytes_quantile'));
            $last = $prior->get($row->user_id);
            $consecutive = $last && (int) $last->agent_generation === (int) $row->agent_generation;
            $short = $row->connections_closed ? $row->short_connection_count / $row->connections_closed : 0;
            $failure = $row->connections_opened ? $row->connect_error_count / $row->connections_opened : 0;
            $lastFailure = $last?->connections_opened ? $last->connect_error_count / $last->connections_opened : 0;
            $volume = $row->bytes_up + $row->bytes_down;

            foreach ([
                'connections_above_median' => [
                    $median !== null && $row->connections_opened > config('log1.connections_median_multiplier') * $median,
                    $row->connections_opened, $median,
                ],
                'concurrency_above_p99' => [
                    $peak !== null && $consecutive && min($row->active_peak, $last->active_peak) > $peak,
                    $row->active_peak, $peak,
                ],
                'short_connection_ratio' => [$short > config('log1.short_connection_ratio'), $short, config('log1.short_connection_ratio')],
                'connect_error_ratio' => [
                    $consecutive && min($failure, $lastFailure) > config('log1.connect_error_ratio'),
                    $failure, config('log1.connect_error_ratio'),
                ],
                'bytes_above_p99' => [
                    $bytes !== null && $volume > config('log1.bytes_multiplier') * $bytes,
                    $volume / 1048576, $bytes === null ? null : $bytes / 1048576,
                ],
            ] as $rule => [$triggered, $value, $baseline]) {
                if ($triggered) {
                    $marks[] = $this->row($window, $rule, 'user_node', $subject, $value, $baseline,
                        $rule === 'bytes_above_p99' ? 'Unit MiB' : null);
                }
            }
        }
    }

    private function columns(): array
    {
        return array_map(fn ($field) => "users.$field", [
            'window_start_utc', 'node_id', 'user_id', 'agent_generation', 'connections_opened', 'connections_closed',
            'active_peak', 'short_connection_count', 'connect_error_count', 'bytes_up', 'bytes_down',
        ]);
    }

    private function quantile(Collection $values, float $fraction): int|float|null
    {
        return Baselines::rank($values->sort(SORT_NUMERIC)->values()->all(), $fraction);
    }

    private function row(string $window, string $rule, string $type, string $subject, int|float $value,
        int|float|null $baseline, ?string $note = null): array
    {
        return [
            'window_start_utc' => $window, 'rule_key' => $rule, 'subject_type' => $type, 'subject_id' => $subject,
            'observed_value' => round($value, 4), 'baseline_value' => $baseline === null ? null : round($baseline, 4),
            'note' => $note,
        ];
    }
}

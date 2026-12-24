<?php

namespace App\Services\Log3;

use App\Services\Log2\ForensicInbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class SignalCorrelator
{
    public function __construct(private readonly EntryMappingResolver $mappings)
    {
    }

    public function correlate(int $mappingId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (!$to->gt($from)) {
            throw new \InvalidArgumentException('The investigation window must have a positive duration.');
        }
        // Fail closed on missing/invalid signal configuration: with no
        // thresholds the casts below would degrade to 0 and every signal
        // would trigger, and a non-positive baseline window would silently
        // mark every event baseline_absent. Validate before any row is
        // deleted or written.
        $baselineHours = $this->validatedBaselineHours();
        $this->validatedThresholds();

        return DB::transaction(function () use ($mappingId, $from, $to, $baselineHours): array {
            $mapping = DB::table('log3_entry_mappings')->where('id', $mappingId)->lockForUpdate()->first();
            if (!$mapping) {
                throw new \InvalidArgumentException('Unknown LOG-3 entry mapping.');
            }

            DB::table('log3_signal_events')->where('entry_mapping_id', $mappingId)
                ->where('window_start_utc', '>=', $from->utc()->toDateTimeString())
                ->where('window_start_utc', '<', $to->utc()->toDateTimeString())
                ->delete();

            $historyFrom = $from->subHours($baselineHours);
            $cells = $this->forensicCells($mapping, $historyFrom, $to);
            $currentCells = array_filter($cells, fn (array $cell): bool => $cell['window_start'] >= $from->toDateTimeString()
                && $cell['window_start'] < $to->toDateTimeString());
            $events = [];

            foreach ($currentCells as $cell) {
                $windowStart = $cell['window_start'];
                foreach ($cell['users'] as $userId => $current) {
                    $baseline = $this->userBaseline($cells, (int) $userId, $windowStart, $historyFrom);
                    $events = [...$events, ...$this->userEvaluations(
                        $mapping,
                        $windowStart,
                        (int) $userId,
                        $current,
                        $baseline,
                    )];
                }

                $baseline = $this->entryBaseline($cells, $windowStart, $historyFrom);
                $entry = $this->aggregateRows(array_values($cell['users']));
                $triggered = !$baseline['absent']
                    && $this->s5Triggered($entry['fail_rate'], $baseline['fail_rate'], $entry['attempts']);
                if ($triggered || $baseline['absent']) {
                    $events[] = $this->evaluation(
                        $mapping,
                        $windowStart,
                        'S5',
                        null,
                        $entry,
                        $baseline['fail_rate'],
                        $baseline['absent'],
                        $triggered,
                        'entry',
                    );
                }
            }

            foreach ($events as $event) {
                if ($event !== null) {
                    DB::table('log3_signal_events')->updateOrInsert(
                        ['event_key' => $event['event_key']],
                        $event['values'],
                    );
                }
            }

            return array_values(array_filter($events));
        }, 3);
    }

    private function validatedBaselineHours(): int
    {
        $hours = config('log3.baseline_hours');
        if (!is_numeric($hours) || (int) $hours < 1) {
            throw new \InvalidArgumentException('LOG-3 baseline_hours configuration is missing or invalid.');
        }

        return (int) $hours;
    }

    private function validatedThresholds(): array
    {
        $required = [
            'S2' => ['top1_share', 'minimum_distinct_destinations', 'baseline_distinct_multiplier'],
            'S3' => ['minimum_distinct_ips', 'minimum_distinct_ports', 'minimum_dial_fail_share'],
            'S5' => ['minimum_dial_fail_share', 'baseline_fail_rate_multiplier', 'minimum_attempts'],
        ];
        $thresholds = config('log3.signal_thresholds');
        if (!is_array($thresholds)) {
            throw new \InvalidArgumentException('LOG-3 signal_thresholds configuration is missing or invalid.');
        }
        foreach ($required as $kind => $keys) {
            if (!isset($thresholds[$kind]) || !is_array($thresholds[$kind])) {
                throw new \InvalidArgumentException("LOG-3 signal_thresholds.{$kind} configuration is missing or invalid.");
            }
            foreach ($keys as $key) {
                if (!array_key_exists($key, $thresholds[$kind]) || !is_numeric($thresholds[$kind][$key])) {
                    throw new \InvalidArgumentException("LOG-3 signal_thresholds.{$kind}.{$key} configuration is missing or invalid.");
                }
            }
        }

        return $thresholds;
    }

    private function forensicCells(object $mapping, CarbonImmutable $from, CarbonImmutable $to): array
    {
        // F-P-23-17 (scale surface): stream windows and facts with cursors
        // instead of materialising each full result set; the aggregated
        // cells themselves are the algorithm's working set and stay in memory.
        $windows = DB::table('log_forensic_windows')
            ->where('window_start_utc', '>=', $from->toDateTimeString())
            ->where('window_start_utc', '<', $to->toDateTimeString())
            ->where('applied_shard_count', '>', 0)
            ->whereNull('superseded_by_generation')
            ->orderBy('window_start_utc')->orderBy('node_id')->orderBy('agent_generation')
            ->cursor();
        $cells = [];

        foreach ($windows as $window) {
            if (!ForensicInbox::isAuthoritativeWindow($window)) {
                continue;
            }
            $resolution = $this->mappings->resolve(
                (int) $window->node_id,
                $window->window_start_utc,
                (int) $window->agent_generation,
                null,
                ['forensic_entry_mapping_id' => $window->entry_mapping_id,
                    'forensic_entry_mapping_version' => $window->entry_mapping_version],
            );
            if (!$resolution['mapping'] || (int) $resolution['mapping']->id !== (int) $mapping->id) {
                continue;
            }

            $facts = DB::table('log_user_node_forensic_5m')->where([
                'node_id' => $window->node_id,
                'agent_generation' => $window->agent_generation,
                'window_start_utc' => $window->window_start_utc,
            ])->orderBy('user_id')->cursor();
            foreach ($facts as $fact) {
                $association = [
                    'forensic_entry_mapping_id' => $fact->entry_mapping_id,
                    'forensic_entry_mapping_version' => $fact->entry_mapping_version,
                    'mapping_confidence' => $fact->mapping_confidence,
                ];
                if (!$fact->entry_mapping_id || !$fact->entry_mapping_version
                    || $fact->mapping_confidence === 'AMBIGUOUS') {
                    $this->mappings->recordAmbiguous(
                        (int) $window->node_id,
                        $window->window_start_utc,
                        'forensic_mapping_ambiguous',
                        (int) $window->agent_generation,
                        (int) $fact->user_id,
                        $association,
                    );
                    continue;
                }

                $cellKey = $window->window_start_utc;
                $cells[$cellKey] ??= ['window_start' => $cellKey, 'users' => []];
                $userId = (int) $fact->user_id;
                $cells[$cellKey]['users'][$userId][] = [
                    'fact' => $fact,
                    'version' => $resolution['mapping']->mapping_version,
                ];
            }
        }

        foreach ($cells as $windowStart => $cell) {
            foreach ($cell['users'] as $userId => $facts) {
                $cells[$windowStart]['users'][$userId] = $this->aggregateFacts($facts);
            }
        }

        ksort($cells);

        return $cells;
    }

    private function aggregateFacts(array $facts): array
    {
        $attempts = 0;
        $fails = 0;
        $destinations = 0.0;
        $ports = 0.0;
        $shares = [];
        $qualities = [];
        $sourceVersions = [];
        $sourceContexts = [];
        foreach ($facts as $item) {
            $fact = $item['fact'];
            $attempts += $this->attempts($fact);
            $fails += (int) $fact->taxonomy_dial_fail;
            $destinations = max(
                $destinations,
                (float) ($fact->dest_ip_est_v4 ?? 0) + (float) ($fact->dest_ip_est_v6 ?? 0),
            );
            // F-P-23-14: dest_port_est is a per-node estimate like destinations;
            // summing estimates across nodes systematically over-counts, so take max.
            $ports = max($ports, (float) ($fact->dest_port_est ?? 0));
            if ($fact->dest_top1_share !== null) {
                $shares[] = [(float) $fact->dest_top1_share, max(1, $this->attempts($fact))];
            }
            $qualities[] = $fact->evidence_quality;
            $sourceVersions[] = $fact->entry_mapping_version;
            $sourceContexts[] = [
                'node_id' => (int) $fact->node_id,
                'agent_generation' => (int) $fact->agent_generation,
                'window_start_utc' => $fact->window_start_utc,
                'forensic_entry_mapping_version' => $fact->entry_mapping_version,
            ];
        }

        return [
            'attempts' => $attempts,
            'fails' => $fails,
            'fail_rate' => $attempts > 0 ? $fails / $attempts : null,
            'distinct_destinations' => $destinations,
            'distinct_ips' => $destinations,
            'distinct_ports' => $ports,
            'top1_share' => $this->weightedShare($shares),
            'evidence_quality' => $this->worstQuality($qualities),
            'entry_mapping_version' => $facts[0]['version'],
            'forensic_entry_mapping_versions' => array_values(array_unique($sourceVersions)),
            'source_contexts' => $sourceContexts,
        ];
    }

    private function aggregateRows(array $rows): array
    {
        if (!$rows) {
            return [
                'attempts' => 0, 'fails' => 0, 'fail_rate' => null,
                'distinct_destinations' => 0.0, 'distinct_ips' => 0.0,
                'distinct_ports' => 0.0, 'top1_share' => null,
                'evidence_quality' => 'LOW', 'entry_mapping_version' => '',
                'forensic_entry_mapping_versions' => [], 'source_contexts' => [],
            ];
        }

        $attempts = array_sum(array_column($rows, 'attempts'));
        $fails = array_sum(array_column($rows, 'fails'));
        $shares = [];
        foreach ($rows as $row) {
            if ($row['top1_share'] !== null) {
                $shares[] = [$row['top1_share'], max(1, $row['attempts'])];
            }
        }

        return [
            'attempts' => $attempts,
            'fails' => $fails,
            'fail_rate' => $attempts > 0 ? $fails / $attempts : null,
            'distinct_destinations' => array_sum(array_column($rows, 'distinct_destinations')),
            'distinct_ips' => array_sum(array_column($rows, 'distinct_ips')),
            'distinct_ports' => array_sum(array_column($rows, 'distinct_ports')),
            'top1_share' => $this->weightedShare($shares),
            'evidence_quality' => $this->worstQuality(array_column($rows, 'evidence_quality')),
            'entry_mapping_version' => $rows[0]['entry_mapping_version'],
            'forensic_entry_mapping_versions' => array_values(array_unique(array_merge(
                ...array_column($rows, 'forensic_entry_mapping_versions'),
            ))),
            'source_contexts' => array_merge(...array_column($rows, 'source_contexts')),
        ];
    }

    private function userBaseline(array $cells, int $userId, string $windowStart, CarbonImmutable $historyFrom): array
    {
        $destinations = [];
        $failRates = [];
        $present = false;
        foreach ($cells as $cell) {
            if ($cell['window_start'] < $historyFrom->toDateTimeString()
                || $cell['window_start'] >= $windowStart
                || !isset($cell['users'][$userId])) {
                continue;
            }
            $row = $cell['users'][$userId];
            $present = true;
            if ($row['attempts'] > 0) {
                $destinations[] = $row['distinct_destinations'];
                if ($row['fail_rate'] !== null) {
                    $failRates[] = $row['fail_rate'];
                }
            }
        }

        return [
            'destinations' => $this->median($destinations),
            'fail_rate' => $this->median($failRates),
            'absent' => !$present || !$destinations || !$failRates,
        ];
    }

    private function entryBaseline(array $cells, string $windowStart, CarbonImmutable $historyFrom): array
    {
        $rates = [];
        foreach ($cells as $cell) {
            if ($cell['window_start'] < $historyFrom->toDateTimeString()
                || $cell['window_start'] >= $windowStart) {
                continue;
            }
            $aggregate = $this->aggregateRows(array_values($cell['users']));
            if ($aggregate['attempts'] > 0 && $aggregate['fail_rate'] !== null) {
                $rates[] = $aggregate['fail_rate'];
            }
        }
        $median = $this->median($rates);

        return ['fail_rate' => $median, 'absent' => $median === null];
    }

    private function userEvaluations(
        object $mapping,
        string $windowStart,
        int $userId,
        array $current,
        array $baseline,
    ): array {
        $thresholds = config('log3.signal_thresholds');
        // F-P-23-16: use the same truthiness semantics as userBaseline()'s
        // 'absent' flag — a zero median baseline is absent, not a real baseline.
        $s2BaselineAbsent = empty($baseline['destinations']);
        $s2Multiple = $baseline['destinations'] > 0
            ? $current['distinct_destinations'] / $baseline['destinations']
            : null;
        $s2Limit = max(
            (float) $thresholds['S2']['minimum_distinct_destinations'],
            (float) $thresholds['S2']['baseline_distinct_multiplier'] * (float) $baseline['destinations'],
        );
        $s2Triggered = !$s2BaselineAbsent
            && $current['top1_share'] !== null
            && $current['top1_share'] >= (float) $thresholds['S2']['top1_share']
            && $current['distinct_destinations'] >= $s2Limit;

        $s3BaselineAbsent = $baseline['absent'];
        $s3Triggered = !$s3BaselineAbsent
            && $current['distinct_ips'] >= (float) $thresholds['S3']['minimum_distinct_ips']
            && $current['distinct_ports'] >= (float) $thresholds['S3']['minimum_distinct_ports']
            && $current['fail_rate'] !== null
            && $current['fail_rate'] >= (float) $thresholds['S3']['minimum_dial_fail_share'];

        $s5BaselineAbsent = empty($baseline['fail_rate']);
        $s5Triggered = !$s5BaselineAbsent
            && $this->s5Triggered($current['fail_rate'], $baseline['fail_rate'], $current['attempts']);

        $events = [];
        if ($s2Triggered || $s2BaselineAbsent) {
            $events[] = $this->evaluation(
                $mapping, $windowStart, 'S2', $userId, $current, $baseline['destinations'],
                $s2BaselineAbsent, $s2Triggered, 'user', ['baseline_multiple' => $s2Multiple, 'threshold_destinations' => $s2Limit],
            );
        }
        if ($s3Triggered || $s3BaselineAbsent) {
            $events[] = $this->evaluation(
                $mapping, $windowStart, 'S3', $userId, $current, $baseline['fail_rate'],
                $s3BaselineAbsent, $s3Triggered, 'user',
            );
        }
        if ($s5Triggered || $s5BaselineAbsent) {
            $events[] = $this->evaluation(
                $mapping, $windowStart, 'S5', $userId, $current, $baseline['fail_rate'],
                $s5BaselineAbsent, $s5Triggered, 'user',
            );
        }

        return $events;
    }

    private function s5Triggered(?float $failRate, ?float $baseline, int $attempts): bool
    {
        $thresholds = config('log3.signal_thresholds.S5');

        return $failRate !== null && $baseline !== null
            && $failRate >= (float) $thresholds['minimum_dial_fail_share']
            && $failRate >= (float) $thresholds['baseline_fail_rate_multiplier'] * $baseline
            && $attempts >= (int) $thresholds['minimum_attempts'];
    }

    private function evaluation(
        object $mapping,
        string $windowStart,
        string $kind,
        ?int $userId,
        array $current,
        float|int|null $baseline,
        bool $baselineAbsent,
        bool $triggered,
        string $scope,
        array $extraMetrics = [],
    ): array {
        // F-P-23-15: S3 triggers on a composite (distinct_ips/distinct_ports/
        // fail_share), so its observed value is the ports dimension and no
        // single fail-rate deviation multiple is meaningful for it.
        $observedValue = match ($kind) {
            'S2' => $current['distinct_destinations'],
            'S3' => $current['distinct_ports'],
            default => $current['fail_rate'],
        };
        $deviationMultiple = $kind !== 'S3' && $baseline !== null && (float) $baseline > 0 && $observedValue !== null
            ? (float) $observedValue / (float) $baseline
            : null;
        $metrics = [
            'triggered' => $triggered,
            'baseline_absent' => $baselineAbsent,
            'baseline_value' => $baseline,
            'observed_value' => $observedValue,
            'deviation_multiple' => $deviationMultiple,
            'top1_share' => $current['top1_share'],
            'distinct_destinations_ip_estimate' => $current['distinct_destinations'],
            'distinct_ips' => $current['distinct_ips'],
            'distinct_ports' => $current['distinct_ports'],
            'attempts' => $current['attempts'],
            'dial_fail_count' => $current['fails'],
            'dial_fail_share' => $current['fail_rate'],
            'scope' => $scope,
            'destination_count_scope' => 'max per-node (dest_ip_est_v4 + dest_ip_est_v6)',
            'entry_mapping_version' => $mapping->mapping_version,
            'forensic_entry_mapping_versions' => $current['forensic_entry_mapping_versions'],
            'source_contexts' => $current['source_contexts'],
            ...$extraMetrics,
        ];
        $quality = $current['evidence_quality'];
        if ($baselineAbsent) {
            $quality = $this->lowerQuality($quality);
        }
        $key = hash('sha256', implode('|', [
            (string) $mapping->id, $mapping->mapping_version, $windowStart, $kind, (string) ($userId ?? 'entry'),
        ]));

        return [
            'event_key' => $key,
            'values' => [
                'entry_mapping_id' => $mapping->id,
                'mapping_version' => $mapping->mapping_version,
                'window_start_utc' => $windowStart,
                'signal_kind' => $kind,
                'subject_user_id' => $userId,
                'metrics' => json_encode($metrics, JSON_THROW_ON_ERROR),
                'evidence_quality' => $quality,
                'created_at' => now('UTC')->toDateTimeString(),
            ],
        ];
    }

    private function attempts(object $fact): int
    {
        return (int) $fact->taxonomy_dial_fail
            + (int) $fact->taxonomy_policy_close
            + (int) $fact->taxonomy_established_close_undifferentiated;
    }

    private function median(array $values): ?float
    {
        if (!$values) {
            return null;
        }
        sort($values, SORT_NUMERIC);
        $count = count($values);
        $middle = intdiv($count, 2);

        return $count % 2 ? (float) $values[$middle]
            : ((float) $values[$middle - 1] + (float) $values[$middle]) / 2;
    }

    private function weightedShare(array $shares): ?float
    {
        if (!$shares) {
            return null;
        }
        $weight = array_sum(array_column($shares, 1));

        return $weight ? array_sum(array_map(fn (array $share) => $share[0] * $share[1], $shares)) / $weight : null;
    }

    private function worstQuality(array $qualities): string
    {
        $rank = ['LOW' => 1, 'MED' => 2, 'HIGH' => 3];
        $quality = 'HIGH';
        foreach ($qualities as $item) {
            // F-P-23-13: normalise unknown quality strings to LOW instead of
            // returning the unknown value verbatim (and never index $rank
            // with an unvalidated key on later iterations).
            $normalised = isset($rank[$item]) ? $item : 'LOW';
            if ($rank[$normalised] < $rank[$quality]) {
                $quality = $normalised;
            }
        }

        return $quality;
    }

    private function lowerQuality(string $quality): string
    {
        return match ($quality) {
            'HIGH' => 'MED',
            'MED', 'LOW' => 'LOW',
            default => 'LOW',
        };
    }
}

<?php

namespace App\Services\Log3;

use App\Services\Log2\ForensicInbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class InvestigationQuery
{
    public function __construct(private readonly EntryMappingResolver $mappings)
    {
    }

    public function l1(int $mappingId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $events = DB::table('log3_signal_events')->where('entry_mapping_id', $mappingId)
            ->where('window_start_utc', '>=', $from->utc()->toDateTimeString())
            ->where('window_start_utc', '<', $to->utc()->toDateTimeString())
            ->orderBy('window_start_utc')->orderBy('signal_kind')->orderBy('subject_user_id')
            ->get();
        $triggered = $events->filter(function (object $event): bool {
            $metrics = json_decode($event->metrics, true, 16, JSON_THROW_ON_ERROR);

            return (bool) ($metrics['triggered'] ?? false);
        })->values();

        $users = $triggered->whereNotNull('subject_user_id')->pluck('subject_user_id')->unique()->count();
        $windows = $triggered->pluck('window_start_utc')->unique()->values();
        $composition = $triggered->countBy('signal_kind')->all();
        $items = $triggered->map(function (object $event): array {
            return [
                'id' => (int) $event->id,
                'entry_mapping_id' => (int) $event->entry_mapping_id,
                'mapping_version' => $event->mapping_version,
                'window_start_utc' => $event->window_start_utc,
                'signal_kind' => $event->signal_kind,
                'subject_user_id' => $event->subject_user_id === null ? null : (int) $event->subject_user_id,
                'metrics' => json_decode($event->metrics, true, 16, JSON_THROW_ON_ERROR),
                'evidence_quality' => $event->evidence_quality,
            ];
        });

        return [
            'mapping_id' => $mappingId,
            'window' => ['from' => $from->utc()->toIso8601String(), 'to' => $to->utc()->toIso8601String()],
            'impact' => [
                'user_count' => $users,
                'windows' => $windows,
                'signal_composition' => $composition,
            ],
            'events' => $items,
        ];
    }

    public function l2(int $mappingId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $mapping = DB::table('log3_entry_mappings')->where('id', $mappingId)->first();
        if (!$mapping) {
            throw new \InvalidArgumentException('Unknown LOG-3 entry mapping.');
        }
        $source = $this->forensicRows($mapping, $from, $to);
        $govUsage = $this->govUsage($mapping, $from, $to);
        $deviations = $this->eventMetrics($mappingId, $from, $to);
        /** @var list<array<string, mixed>> $rows */
        $rows = [];
        $ambiguousUsers = $source['ambiguous_users'];

        foreach ($source['rows'] as $fact) {
            $window = $fact->window_start_utc;
            $userId = (int) $fact->user_id;
            $totals = $govUsage[$window . '|' . (int) $fact->node_id] ?? ['users' => [], 'total' => 0.0];
            $bytes = $totals['users'][$userId] ?? 0.0;
            $dev = $deviations[$window][$userId] ?? [];
            $deviation = $dev ? max($dev) : null;
            $attempts = $this->attempts($fact);
            $rows[] = [
                'mapping_id' => $mappingId,
                'mapping_version' => $mapping->mapping_version,
                'node_id' => (int) $fact->node_id,
                'agent_generation' => (int) $fact->agent_generation,
                'entry_mapping_version_source' => $fact->entry_mapping_version,
                'window_start_utc' => $window,
                'subject_user_id' => $userId,
                'flow_bytes' => $bytes,
                'flow_share' => $totals['total'] > 0 ? $bytes / $totals['total'] : null,
                'dial_fail_rate' => $attempts > 0 ? (int) $fact->taxonomy_dial_fail / $attempts : null,
                'concentration_top1' => $fact->dest_top1_share === null ? null : (float) $fact->dest_top1_share,
                'distinct_destinations_ip_estimate' => (float) ($fact->dest_ip_est_v4 ?? 0)
                    + (float) ($fact->dest_ip_est_v6 ?? 0),
                'deviation_multiple' => $deviation,
                'evidence_quality' => $fact->evidence_quality,
            ];
        }
        usort($rows, static function (array $a, array $b): int {
            return ($b['deviation_multiple'] ?? -1) <=> ($a['deviation_multiple'] ?? -1)
                ?: [$a['window_start_utc'], $a['subject_user_id']]
                    <=> [$b['window_start_utc'], $b['subject_user_id']];
        });

        return [
            'mapping_id' => $mappingId,
            'window' => ['from' => $from->utc()->toIso8601String(), 'to' => $to->utc()->toIso8601String()],
            'rows' => $rows,
            'ambiguous_users' => array_values($ambiguousUsers),
        ];
    }

    private function forensicRows(object $mapping, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $windows = DB::table('log_forensic_windows')
            ->where('window_start_utc', '>=', $from->utc()->toDateTimeString())
            ->where('window_start_utc', '<', $to->utc()->toDateTimeString())
            ->where('applied_shard_count', '>', 0)
            ->whereNull('superseded_by_generation')
            ->orderBy('window_start_utc')->orderBy('node_id')->orderBy('agent_generation')->get();
        $rows = [];
        $ambiguous = [];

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
                false,
            );
            $candidateIds = $resolution['candidate_mapping_ids'];
            $facts = DB::table('log_user_node_forensic_5m')->where([
                'node_id' => $window->node_id,
                'agent_generation' => $window->agent_generation,
                'window_start_utc' => $window->window_start_utc,
            ])->orderBy('user_id')->get();

            foreach ($facts as $fact) {
                if (!$resolution['mapping']) {
                    if (in_array($mapping->id, $candidateIds, true)) {
                        $ambiguous[] = $this->ambiguousRow($window, $fact, $resolution['reason']);
                    }
                    continue;
                }
                if ((int) $resolution['mapping']->id !== (int) $mapping->id) {
                    continue;
                }
                if (!$fact->entry_mapping_id || !$fact->entry_mapping_version
                    || $fact->mapping_confidence === 'AMBIGUOUS') {
                    $ambiguous[] = $this->ambiguousRow($window, $fact, 'forensic_mapping_ambiguous');
                    continue;
                }
                $rows[] = $fact;
            }
        }

        return ['rows' => $rows, 'ambiguous_users' => $ambiguous];
    }

    private function govUsage(object $mapping, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if (!Schema::hasTable('suzu_gov_usage_events')) {
            return [];
        }
        $windows = DB::table('log_forensic_windows')
            ->where('window_start_utc', '>=', $from->utc()->toDateTimeString())
            ->where('window_start_utc', '<', $to->utc()->toDateTimeString())
            ->where('applied_shard_count', '>', 0)
            ->whereNull('superseded_by_generation')->orderBy('window_start_utc')->orderBy('node_id')->get();
        $usage = [];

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
                false,
            );
            if (!$resolution['mapping'] || (int) $resolution['mapping']->id !== (int) $mapping->id) {
                continue;
            }
            $start = CarbonImmutable::parse($window->window_start_utc, 'UTC')->timestamp;
            $end = $start + 300;
            // GOV batches lack generation and mapping columns; allocate their bytes only inside this
            // authoritative node/window context, which supplies the generation and resolved mapping version.
            $batches = DB::table('suzu_gov_usage_events')->where('node_id', $window->node_id)
                ->where('collected_from', '<', $end)->where('collected_to', '>', $start)
                ->get(['id', 'user_id', 'collected_from', 'collected_to', 'bytes_up', 'bytes_down']);
            foreach ($batches as $batch) {
                $duration = max(0, (int) $batch->collected_to - (int) $batch->collected_from);
                $overlap = max(0, min($end, (int) $batch->collected_to) - max($start, (int) $batch->collected_from));
                if (!$duration || !$overlap) {
                    continue;
                }
                $bytes = ((int) $batch->bytes_up + (int) $batch->bytes_down) * ($overlap / $duration);
                // Bytes are keyed by node as well as window: GOV batches are
                // collected per node, and l2() reports per fact (node
                // granularity), so a window-only total would be counted once
                // per node the user appears on in that window.
                $usageKey = $window->window_start_utc . '|' . (int) $window->node_id;
                $userId = (int) $batch->user_id;
                $usage[$usageKey] ??= ['users' => [], 'total' => 0.0];
                $usage[$usageKey]['users'][$userId] = ($usage[$usageKey]['users'][$userId] ?? 0.0) + $bytes;
                $usage[$usageKey]['total'] += $bytes;
            }
        }

        return $usage;
    }

    private function eventMetrics(int $mappingId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $events = DB::table('log3_signal_events')->where('entry_mapping_id', $mappingId)
            ->where('window_start_utc', '>=', $from->utc()->toDateTimeString())
            ->where('window_start_utc', '<', $to->utc()->toDateTimeString())
            ->whereNotNull('subject_user_id')->get();
        $result = [];
        foreach ($events as $event) {
            $metrics = json_decode($event->metrics, true, 16, JSON_THROW_ON_ERROR);
            if (!($metrics['triggered'] ?? false) || ($metrics['baseline_absent'] ?? true)) {
                continue;
            }
            $multiple = $metrics['deviation_multiple'] ?? $metrics['baseline_multiple'] ?? null;
            if ($multiple !== null) {
                $result[$event->window_start_utc][(int) $event->subject_user_id][] = (float) $multiple;
            }
        }

        return $result;
    }

    private function ambiguousRow(object $window, object $fact, string $reason): array
    {
        return [
            'node_id' => (int) $window->node_id,
            'agent_generation' => (int) $window->agent_generation,
            'window_start_utc' => $window->window_start_utc,
            'subject_user_id' => (int) $fact->user_id,
            'association_status' => 'AMBIGUOUS',
            'reason' => $reason,
        ];
    }

    private function attempts(object $fact): int
    {
        return (int) $fact->taxonomy_dial_fail + (int) $fact->taxonomy_policy_close
            + (int) $fact->taxonomy_established_close_undifferentiated;
    }
}

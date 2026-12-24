<?php

namespace App\Services\Log3;

use App\Services\TelegramService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema as DatabaseSchema;

/**
 * BrowseLog daily reconcile (design v2 SS7.1), run in the same round
 * as log3:purge-retention, after the purge. Push mode fails silently
 * when an exporter dies, so the expected grid (config log3.browse_nodes
 * whitelist x every sealed hour since enablement, rolling 48h, 2h
 * enablement grace) is diffed against browse_ingest_log; the gaps,
 * open disputes and stage orphans are returned for the purge audit
 * row's scope.reconcile segment and for the browse page coverage line.
 *
 * Escalation (L6): a (node, hour) gap still open in the next round
 * (present in the previous purge audit's reconcile segment and in
 * this one) is escalated over the panel's existing watcher alert
 * channel, TelegramService::sendMessageWithAdmin (the same channel
 * the CheckServer watcher uses), plus the browse_reconcile_gap
 * structured log line that every gapped round emits.
 */
class BrowseReconcile
{
    /**
     * @param list<array{node_id:int, hour_ts:int}> $stageOrphans orphans swept by this round's purge
     * @return array<string,mixed>
     */
    public function reconcile(CarbonImmutable $now, array $stageOrphans = []): array
    {
        $empty = [
            'gaps' => [], 'gap_count' => 0, 'gap_nodes_24h' => 0,
            'disputes' => [], 'stage_orphans' => array_values($stageOrphans),
            'escalated' => false,
        ];
        if (!DatabaseSchema::hasTable('browse_ingest_log')) {
            return $empty;
        }

        $windowStart = $now->subHours(48)->timestamp;
        $received = [];
        DB::table('browse_ingest_log')
            ->where('hour_ts', '>=', $windowStart - 3600)
            ->get(['node_id', 'hour_ts'])
            ->each(function (object $row) use (&$received): void {
                $received[(int) $row->node_id . ':' . (int) $row->hour_ts] = true;
            });

        $gaps = [];
        foreach ((array) config('log3.browse_nodes', []) as $entry) {
            if (!is_array($entry) || !isset($entry['node_id'], $entry['enabled_at'])) {
                continue;
            }
            $nodeId = (int) $entry['node_id'];
            try {
                $enabledAt = CarbonImmutable::parse((string) $entry['enabled_at'], 'UTC')->utc();
            } catch (\Throwable) {
                continue;
            }
            // First accountable hour: enabled for at least the 2h grace
            // and fully ended before now.
            $firstHour = max(
                $windowStart - ($windowStart % 3600),
                (int) (floor(($enabledAt->timestamp + 7200) / 3600) * 3600),
            );
            for ($hour = $firstHour; $hour + 3600 <= $now->timestamp; $hour += 3600) {
                if (!isset($received[$nodeId . ':' . $hour])) {
                    $gaps[] = ['node_id' => $nodeId, 'hour_ts' => $hour];
                }
            }
        }

        $gapNodes24h = [];
        foreach ($gaps as $gap) {
            if ($gap['hour_ts'] >= $now->timestamp - 86400) {
                $gapNodes24h[$gap['node_id']] = true;
            }
        }

        $disputes = $this->openDisputes($now);
        $result = [
            'gaps' => $gaps,
            'gap_count' => count($gaps),
            'gap_nodes_24h' => count($gapNodes24h),
            'disputes' => $disputes,
            'stage_orphans' => array_values($stageOrphans),
            'escalated' => false,
        ];

        if ($gaps !== []) {
            $persistent = $this->persistentGaps($gaps);
            Log::warning('browse-log reconcile gap', [
                'event' => 'browse_reconcile_gap',
                'gap_count' => count($gaps),
                'gap_nodes_24h' => count($gapNodes24h),
                'persistent_count' => count($persistent),
                'gaps' => $gaps,
            ]);
            if ($persistent !== []) {
                $result['escalated'] = $this->escalate($persistent);
            }
        }

        return $result;
    }

    /**
     * Disputes recorded by ingest in the reconcile window (audit rows
     * with outcome=dispute) that are still open. A dispute is resolved
     * only by evidence of a genuine re-application: an ingest_log row
     * for the hour received AFTER the latest dispute (design SS5.3 /
     * SS7.1 "continuously visible" semantics).
     *
     * The originally applied row can never resolve a dispute: a
     * dispute is by definition a conflicting re-push of an already
     * applied hour, so that row always predates the dispute. A repair
     * alone does not resolve it either -- repair deletes facts and
     * the ledger row, and the dispute stays listed until the hour is
     * actually rebuilt by a re-push. A fresh dispute after a
     * re-application reopens the hour (the latest dispute governs).
     *
     * @return list<array{node_id:int, hour_ts:int}>
     */
    private function openDisputes(CarbonImmutable $now): array
    {
        if (!DatabaseSchema::hasTable('log3_access_audit')) {
            return [];
        }
        $latestDisputeAt = [];
        // No age cutoff: a dispute stays continuously visible until a
        // genuine re-application resolves it, however old it is.
        DB::table('log3_access_audit')
            ->where('action', 'ingest')->where('target_type', 'browse_hour')
            ->orderBy('id')
            ->get(['target_id', 'scope', 'created_at'])
            ->each(function (object $row) use (&$latestDisputeAt): void {
                $scope = is_string($row->scope) ? json_decode($row->scope, true) : null;
                if (!is_array($scope) || ($scope['outcome'] ?? null) !== 'dispute') {
                    return;
                }
                [$nodeId, $hourTs] = array_pad(explode(':', (string) $row->target_id, 2), 2, '0');
                $key = (int) $nodeId . ':' . (int) $hourTs;
                $at = CarbonImmutable::parse((string) $row->created_at, 'UTC')->utc()->timestamp;
                if (!isset($latestDisputeAt[$key]) || $at > $latestDisputeAt[$key]) {
                    $latestDisputeAt[$key] = $at;
                }
            });

        $open = [];
        foreach ($latestDisputeAt as $key => $disputeAt) {
            [$nodeId, $hourTs] = explode(':', $key);
            $reapplied = DB::table('browse_ingest_log')
                ->where('node_id', (int) $nodeId)->where('hour_ts', (int) $hourTs)
                ->where('received_at', '>', $disputeAt)->exists();
            if (!$reapplied) {
                $open[] = ['node_id' => (int) $nodeId, 'hour_ts' => (int) $hourTs];
            }
        }

        return $open;
    }

    /**
     * Gaps that were already open in the previous purge round's audit
     * row (scope.reconcile.gaps) and are still open now.
     *
     * @param list<array{node_id:int, hour_ts:int}> $gaps
     * @return list<array{node_id:int, hour_ts:int}>
     */
    private function persistentGaps(array $gaps): array
    {
        if (!DatabaseSchema::hasTable('log3_access_audit')) {
            return [];
        }
        $previous = DB::table('log3_access_audit')
            ->where('actor_id', 'log3:purge-retention')->where('action', 'cleanup')
            ->orderByDesc('id')->first(['scope']);
        if (!$previous || !is_string($previous->scope)) {
            return [];
        }
        $scope = json_decode($previous->scope, true);
        $previousGaps = is_array($scope) && is_array($scope['reconcile']['gaps'] ?? null)
            ? $scope['reconcile']['gaps'] : [];
        $previousKeys = [];
        foreach ($previousGaps as $gap) {
            if (is_array($gap) && isset($gap['node_id'], $gap['hour_ts'])) {
                $previousKeys[(int) $gap['node_id'] . ':' . (int) $gap['hour_ts']] = true;
            }
        }

        return array_values(array_filter($gaps,
            static fn (array $gap): bool => isset($previousKeys[$gap['node_id'] . ':' . $gap['hour_ts']])));
    }

    /** @param list<array{node_id:int, hour_ts:int}> $persistent */
    private function escalate(array $persistent): bool
    {
        $lines = array_map(
            static fn (array $gap): string => 'node ' . $gap['node_id'] . ' hour '
                . gmdate('Y-m-d H:00', $gap['hour_ts']) . ' UTC',
            array_slice($persistent, 0, 20),
        );
        try {
            app(TelegramService::class)->sendMessageWithAdmin(
                "BrowseLog 对账告警：以下节点小时连续两轮缺报未补齐：\n" . implode("\n", $lines));

            return true;
        } catch (\Throwable $e) {
            Log::warning('browse-log reconcile escalation failed', [
                'event' => 'browse_reconcile_escalation_failed', 'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}

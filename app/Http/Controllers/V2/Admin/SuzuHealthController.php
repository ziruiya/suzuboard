<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * 线路健康 page data (SB-AUTOHEAL + SB-LOG LOG-0) — READ ONLY.
 *
 * The AUTOHEAL object/health/root-event view is served by the existing
 * AutohealController::overview (suzu/autoheal/overview). This controller
 * only adds the activity layer the overview does not carry: sampling
 * counters, recent evaluations, the shadow audit trail (the action
 * record surface while H0 runs in shadow mode) and the LOG-0 probe
 * results / entry events. No mutating routes exist.
 *
 * Query discipline (review M-09): per-entry latest probe / today's
 * daily row are fetched with two batched queries, never one query per
 * entry; only fields the page renders are selected; list ordering is
 * deterministic (time DESC, id DESC).
 */
class SuzuHealthController extends Controller
{
    public function activity(): JsonResponse
    {
        $since24h = now()->subDay();
        // LOG-0 daily rows are keyed by the CST (Asia/Shanghai) date.
        $todayCst = now('Asia/Shanghai')->toDateString();

        // F-P-08-36: the counter block runs a dozen full-table
        // aggregates on big流水 tables; cache it briefly (60s) so
        // health-page polling does not re-scan them every request.
        // Counter values may lag reality by up to the TTL.
        $counters = Cache::remember('suzu_health:activity_counters', 60, fn () => [
            'observations_total' => DB::table('autoheal_observations')->count(),
            'observations_24h' => DB::table('autoheal_observations')->where('observed_at', '>=', $since24h)->count(),
            'evaluations_total' => DB::table('autoheal_evaluations')->count(),
            'evaluations_24h' => DB::table('autoheal_evaluations')->where('evaluated_at', '>=', $since24h)->count(),
            'shadow_audit_total' => DB::table('autoheal_shadow_audit')->count(),
            // Observation span only — NOT a formal shadow-period start
            // (review M-06): the page must not present the earliest
            // retained observation as an acceptance clock.
            'earliest_observation_at' => DB::table('autoheal_observations')->min('observed_at'),
            'latest_observation_at' => DB::table('autoheal_observations')->max('observed_at'),
            'alerts_open' => DB::table('autoheal_alerts')->whereNull('acked_at')->count(),
            'probe_runs_24h' => DB::table('autoheal_probe_runs')->where('scheduled_at', '>=', $since24h)->count(),
            'log_probes_24h' => DB::table('log_probe_results')->where('checked_at', '>=', $since24h)->count(),
            'log_probes_failed_24h' => DB::table('log_probe_results')
                ->where('checked_at', '>=', $since24h)->whereNotNull('error_class')->count(),
        ]);

        $evaluations = DB::table('autoheal_evaluations as e')
            ->leftJoin('autoheal_objects as o', 'o.id', '=', 'e.object_id')
            ->select('e.id', 'e.object_id', 'o.display_name', 'o.object_type', 'e.from_state', 'e.to_state', 'e.rule', 'e.evaluated_at')
            ->orderByDesc('e.evaluated_at')->orderByDesc('e.id')->limit(50)->get();

        $shadowAudit = DB::table('autoheal_shadow_audit')
            ->select('id', 'table_name', 'row_id', 'action', 'actor', 'created_at')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get();

        // F-P-08-37: bounded like every other list in this payload.
        $entries = DB::table('log_entries')
            ->select('entry_id', 'provider', 'entry_key', 'hostname', 'kind', 'shared_flag', 'config_version')
            ->orderBy('entry_id')->limit(500)->get();

        // Batched latest probe per entry (review M-09-R1): "latest"
        // is a SAMPLING-time concept, not an insertion-order one —
        // late-arriving or backfilled rows can carry a larger id with
        // an older checked_at. Select per entry by checked_at DESC
        // with id DESC as the deterministic tie-break, still in a
        // constant number of queries (join against the per-entry
        // MAX(checked_at), then resolve ties in memory).
        $latestTimes = DB::table('log_probe_results')
            ->select('entry_id', DB::raw('MAX(checked_at) as mx'))
            ->groupBy('entry_id');
        $latestProbes = DB::table('log_probe_results as p')
            ->joinSub($latestTimes, 't', function ($join) {
                $join->on('t.entry_id', '=', 'p.entry_id')
                    ->on('t.mx', '=', 'p.checked_at');
            })
            ->select('p.id', 'p.entry_id', 'p.probe_point', 'p.checked_at', 'p.target_ip',
                'p.dns_state', 'p.tcp_state', 'p.handshake_state', 'p.loss_pct', 'p.rtt_ms', 'p.error_class')
            ->get()
            ->groupBy('entry_id')
            ->map(fn ($rows) => $rows->sortByDesc('id')->first());

        // Today's (CST) daily row per entry — never a historical
        // substitute (review M-07): no row today means "no data today".
        $dailyToday = DB::table('log_entry_daily')
            ->select('entry_id', 'date_cst', 'probe_total', 'probe_ok')
            ->where('date_cst', $todayCst)->get()->keyBy('entry_id');

        $entries = $entries->map(function ($entry) use ($latestProbes, $dailyToday) {
            $entry->latest_probe = $latestProbes->get($entry->entry_id);
            $entry->daily_today = $dailyToday->get($entry->entry_id);
            return $entry;
        });

        $probes = DB::table('log_probe_results as p')
            ->leftJoin('log_entries as le', 'le.entry_id', '=', 'p.entry_id')
            ->select('p.id', 'p.entry_id', 'le.entry_key', 'p.probe_point', 'p.checked_at', 'p.target_ip',
                'p.dns_state', 'p.tcp_state', 'p.handshake_state', 'p.loss_pct', 'p.rtt_ms', 'p.error_class')
            ->orderByDesc('p.checked_at')->orderByDesc('p.id')->limit(50)->get();

        $entryEvents = DB::table('log_entry_events')
            ->select('incident_id', 'entry_id', 'opened_at', 'closed_at', 'error_class', 'attribution_status', 'status')
            ->orderByDesc('opened_at')->orderByDesc('incident_id')->limit(30)->get();

        $coverageResult = $this->guardedLog3Rows(['log_forensic_windows'], function () {
            // F-P-08-33: only shortfall rows are ever used below, so
            // push that filter into SQL and cap the row set - the old
            // unbounded get() loaded every window row of 72h into
            // memory just to discard the healthy majority.
            return DB::table('log_forensic_windows')
                ->select('node_id', 'coverage_ratio', 'coverage_state', 'window_start_utc')
                ->where('window_start_utc', '>=', now()->subHours(72)->toDateTimeString())
                ->where(function ($q) {
                    $q->where('coverage_state', '!=', 'measured')
                        ->orWhereNull('coverage_ratio')
                        ->orWhere('coverage_ratio', '<', 1.0);
                })
                ->orderByDesc('window_start_utc')->limit(500)->get();
        });
        $log3CoverageShortfalls = $coverageResult['rows']->filter(function (object $row): bool {
            return $row->coverage_state !== 'measured'
                || $row->coverage_ratio === null
                || (float) $row->coverage_ratio < 1.0;
        })->values();
        $cleanupResult = $this->guardedLog3Rows(['log3_access_audit'], function () {
            // F-P-08-35: select only the columns the page/anomaly
            // logic uses - the old get() shipped every column of the
            // forensic audit row (incl. the free-text reason).
            return DB::table('log3_access_audit')
                ->select('id', 'actor_type', 'actor_id', 'action', 'target_type', 'target_id', 'scope', 'created_at')
                ->where('action', 'cleanup')
                ->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get();
        });
        $slicesResult = $this->guardedLog3Rows(['log3_evidence_slices'], function () {
            return DB::table('log3_evidence_slices')
                ->select('id', 'node_id', 'row_count', 'received_at', 'expires_at', 'deleted_at')
                // F-P-08-34: deterministic (time DESC, id DESC) per
                // this file's stated ordering discipline.
                ->orderByDesc('received_at')->orderByDesc('id')->limit(50)->get();
        });
        $heartbeatResult = $this->guardedLog3Rows(['servers', 'server_machines'], function () {
            return DB::table('servers')
                ->leftJoin('server_machines', 'server_machines.id', '=', 'servers.machine_id')
                ->select('servers.id as node_id', 'server_machines.last_seen_at', 'server_machines.is_active')
                ->get();
        });
        $log3Cleanup = $cleanupResult['rows'];
        $log3Slices = $slicesResult['rows'];
        $heartbeatCoverage = $heartbeatResult['rows'];
        $log3Anomalies = $log3CoverageShortfalls->map(function (object $row): array {
            return [
                'kind' => 'forensic_coverage_shortfall',
                'node_id' => (int) $row->node_id,
                'window_start_utc' => $row->window_start_utc,
                'coverage_ratio' => $row->coverage_ratio,
                'coverage_state' => $row->coverage_state,
            ];
        })->values();
        $log3CleanupAnomalies = $log3Cleanup->filter(function (object $row): bool {
            $scope = json_decode((string) $row->scope, true);
            return is_array($scope) && (($scope['failure'] ?? false) === true
                || ($scope['success'] ?? true) === false);
        })->values();
        foreach ($log3CleanupAnomalies as $row) {
            $log3Anomalies = $log3Anomalies->concat([[
                'kind' => 'cleanup_log_anomaly',
                'target_id' => $row->target_id,
                'created_at' => $row->created_at,
                'scope' => json_decode((string) $row->scope, true),
            ]]);
        }

        return $this->success([
            'counters' => $counters,
            'daily_date_cst' => $todayCst,
            'evaluations' => $evaluations,
            'shadow_audit' => $shadowAudit,
            'log_entries' => $entries,
            'log_probes' => $probes,
            'log_entry_events' => $entryEvents,
            'log3' => [
                'forensic_coverage_lookback_hours' => 72,
                'ring_coverage_status' => 'not_reported',
                'forensic_coverage_shortfalls' => $log3CoverageShortfalls,
                'forensic_coverage_shortfalls_status' => $coverageResult['status'],
                'slice_expiry_outcomes' => $log3Cleanup,
                'slice_expiry_outcomes_status' => $cleanupResult['status'],
                'slices' => $log3Slices,
                'slices_status' => $slicesResult['status'],
                'anomalies' => $log3Anomalies,
                'anomalies_status' => $coverageResult['status'] === 'ok' && $cleanupResult['status'] === 'ok'
                    ? 'ok'
                    : 'unknown',
                'heartbeat_coverage_metadata' => $heartbeatCoverage,
                'heartbeat_coverage_metadata_status' => $heartbeatResult['status'],
            ],
        ]);
    }

    /**
     * @template T of object
     * @param array<int, string> $tables
     * @param Closure(): Collection<int, T> $query
     * @return array{rows: Collection<int, T>, status: 'ok'|'unknown'}
     */
    private function guardedLog3Rows(array $tables, Closure $query): array
    {
        try {
            foreach ($tables as $table) {
                if (!Schema::hasTable($table)) {
                    return ['rows' => collect(), 'status' => 'unknown'];
                }
            }

            return ['rows' => $query(), 'status' => 'ok'];
        } catch (Throwable) {
            return ['rows' => collect(), 'status' => 'unknown'];
        }
    }
}

<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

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

        $counters = [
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
        ];

        $evaluations = DB::table('autoheal_evaluations as e')
            ->leftJoin('autoheal_objects as o', 'o.id', '=', 'e.object_id')
            ->select('e.id', 'e.object_id', 'o.display_name', 'o.object_type', 'e.from_state', 'e.to_state', 'e.rule', 'e.evaluated_at')
            ->orderByDesc('e.evaluated_at')->orderByDesc('e.id')->limit(50)->get();

        $shadowAudit = DB::table('autoheal_shadow_audit')
            ->select('id', 'table_name', 'row_id', 'action', 'actor', 'created_at')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get();

        $entries = DB::table('log_entries')
            ->select('entry_id', 'provider', 'entry_key', 'hostname', 'kind', 'shared_flag', 'config_version')
            ->orderBy('entry_id')->get();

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

        return $this->success([
            'counters' => $counters,
            'daily_date_cst' => $todayCst,
            'evaluations' => $evaluations,
            'shadow_audit' => $shadowAudit,
            'log_entries' => $entries,
            'log_probes' => $probes,
            'log_entry_events' => $entryEvents,
        ]);
    }
}

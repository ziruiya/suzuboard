<?php

namespace App\Services\Autoheal;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Four-caliber impact estimate (design 2.2 / M-08 / U-06), reworked per
 * GPT reviews M-10 / M-10-R1:
 * - Freshness is judged PER AFFECTED NODE on that node's own latest M1
 *   window. If any affected node lacks fresh M1 data, the M1 calibers
 *   are reported UNKNOWN - partial data is never silently summed into a
 *   total that pretends full coverage.
 * - The pre-fault caliber is anchored to the root event's first_seen:
 *   the same 5-minute window exactly one day before the fault window,
 *   independent of when the latest sample happens to land.
 * - The assigned caliber (v2_server_user) is computed independently of
 *   M1 and is never blanked by M1 staleness.
 * Impact informs priority only; it is NEVER a remediation gate.
 */
class ImpactEstimator
{
    public function estimate(int $rootEventId, array $nodeIds, CarbonImmutable $now): int
    {
        $event = AutohealDb::table('autoheal_root_events')->find($rootEventId);
        // F-P-16-01: a missing root event row must NOT silently fabricate
        // a first_seen anchor from $now - the pre-fault window would be
        // anchored to "yesterday at this moment" instead of the real
        // fault time and the caller could not tell the anchor was fake.
        // With no event there is no anchor: the M1 calibers are UNKNOWN
        // (the assigned caliber below is anchor-independent and is
        // still computed).
        $firstSeen = $event ? CarbonImmutable::parse($event->first_seen_at, 'UTC') : null;

        $assigned = null;
        if (!empty($nodeIds) && \Illuminate\Support\Facades\Schema::hasTable('v2_server_user')) {
            $assigned = (int) DB::table('v2_server_user')->whereIn('server_id', $nodeIds)->distinct()->count('user_id');
        }

        $unknown = false;
        $preFault = $current = null;
        $hasM1 = \Illuminate\Support\Facades\Schema::hasTable('log_user_node_activity_5m');
        if (!$hasM1 || empty($nodeIds) || $firstSeen === null) {
            $unknown = true;
        } else {
            // F-P-16-02: ONE pass over the affected nodes computes each
            // node's latest M1 window; the freshness verdict and the
            // current caliber both consume that single result set (the
            // previous code re-ran the identical max() query per node).
            // Per-node freshness: EVERY affected node must have a fresh
            // window of its own, otherwise coverage is incomplete.
            $latestByNode = [];
            $freshNodes = 0;
            foreach ($nodeIds as $nodeId) {
                $latest = DB::table('log_user_node_activity_5m')->where('node_id', $nodeId)->max('window_start_utc');
                $latestByNode[$nodeId] = $latest;
                if ($latest && CarbonImmutable::parse($latest, 'UTC')->diffInSeconds($now) <= (int) config('autoheal.m1_fresh_seconds')) {
                    $freshNodes++;
                }
            }
            if ($freshNodes < count($nodeIds)) {
                $unknown = true; // V10: incomplete/stale M1 -> M1 calibers unknown
            } else {
                // Current caliber (M-10-R2): users are deduplicated
                // ACROSS the affected nodes - one query over each node's
                // own latest window, counting each user once no matter
                // how many affected nodes they were active on.
                $current = (int) DB::table('log_user_node_activity_5m')
                    ->where(function ($q) use ($latestByNode) {
                        foreach ($latestByNode as $nodeId => $win) {
                            $q->orWhere(fn ($w) => $w->where('node_id', $nodeId)->where('window_start_utc', $win));
                        }
                    })
                    ->distinct()->count('user_id');
                // Pre-fault (M-10-R2): the fault window is aligned to
                // the M1 five-minute grid (floored), then taken one day
                // earlier. No rows at that window means the caliber is
                // MISSING (null) - never a confirmed zero.
                $faultWindow = $firstSeen->startOfHour()
                    ->addMinutes(intdiv($firstSeen->minute, 5) * 5);
                $preWindow = $faultWindow->subDay()->toDateTimeString();
                $preRows = DB::table('log_user_node_activity_5m')
                    ->whereIn('node_id', $nodeIds)
                    ->where('window_start_utc', $preWindow);
                $preFault = $preRows->exists()
                    ? (int) (clone $preRows)->distinct()->count('user_id')
                    : null;
            }
        }

        return ShadowAudit::insert('autoheal_impact_estimates', [
            'root_event_id' => $rootEventId,
            'pre_fault_active_users' => $unknown ? null : $preFault,
            'assigned_users' => $assigned,
            'current_active_users' => $unknown ? null : $current,
            'unknown' => $unknown,
            'computed_at' => $now->toDateTimeString(),
        ], 'impact');
    }
}

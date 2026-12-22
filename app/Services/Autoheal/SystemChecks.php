<?php

namespace App\Services\Autoheal;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * P-05 (DB / queue / transaction-recovery checks) and P-09 (automation
 * credential expiry + permission self-check). AUTOHEAL registers its OWN
 * minimal credential identity, separate from the panel Cloudflare token.
 * Checks only record status; they never use a credential to write.
 */
class SystemChecks
{
    public function runP05(CarbonImmutable $now): array
    {
        $results = [];
        try {
            DB::select('select 1');
            $results['database'] = ['ok', ['probe' => 'select 1']];
        } catch (\Throwable $e) {
            $results['database'] = ['failed', ['error' => $e->getMessage()]];
        }
        try {
            $backlog = \Illuminate\Support\Facades\Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0;
            $results['queue_backlog'] = [$backlog > 1000 ? 'warning' : 'ok', ['jobs' => $backlog]];
        } catch (\Throwable $e) {
            $results['queue_backlog'] = ['unknown', ['error' => $e->getMessage()]];
        }
        $stuck = (new SimTransactions())->stuck();
        $results['transaction_recovery'] = [empty($stuck) ? 'ok' : 'warning', [
            'stuck_sim_transactions' => $stuck,
            'policy' => 're-read actual state; UNKNOWN is formal; never blind-retry',
        ]];
        foreach ($results as $name => [$status, $detail]) {
            ShadowAudit::insert('autoheal_system_checks', [
                'check_name' => 'p05_' . $name, 'status' => $status,
                'detail' => json_encode($detail), 'checked_at' => $now->toDateTimeString(),
            ], 'checks');
        }
        return $results;
    }

    public function runP09(CarbonImmutable $now): array
    {
        // Runtime identity readback (M-16-R1): P-09 evidence is the ACTUAL
        // grant set of the database identity this code executes as,
        // read back from the server - never a self-declared scope string.
        // P-09 dedicated identity (coordinator adoption of the WS-P09EVID
        // patch): ok only when the dedicated least-privilege identity is
        // verified in effect on the autoheal connection; fallback to the
        // panel identity or any over-matrix grant fails this check.
        $dedicated = (new RuntimeIdentityCheck())->verify();
        // R-04 (GPT SC review 2026-12-06): layered status vocabulary.
        // RuntimeIdentityCheck::verify() proves the CONNECTION layer
        // only (dedicated connection in effect + grants inside the
        // frozen matrix). It does NOT prove full identity isolation:
        // credential/process isolation (O-06) is unproven, the
        // four-identity duty separation is incomplete, V18 is PARTIAL
        // and the H1 identity precondition is unmet. The status word
        // therefore says exactly what was verified and the check row
        // stays 'warning' - never 'ok' - until those layers close.
        $identity = $dedicated['status'] === RuntimeIdentityCheck::STATUS_OK
            ? ['status' => 'dedicated_connection_verified', 'detail' => $dedicated['detail']]
            : ['status' => 'dedicated_identity_not_in_effect', 'detail' => $dedicated['detail']];
        // Column enums are narrower than the identity vocabulary: the
        // system_checks status enum is ok/warning/failed/unknown and the
        // credential_checks enum is ok/expiring/expired/overprivileged/
        // unknown. Map explicitly and keep the precise identity status
        // inside the detail payload (found on MySQL strict mode during
        // G4 replica verification; SQLite does not enforce enums).
        $checkStatus = match ($identity['status']) {
            // Connection layer verified, isolation layers unproven:
            // 'warning' by design (R-04), not 'ok'.
            'dedicated_connection_verified' => 'warning',
            'code_guard_only' => 'warning',
            'dedicated_identity_not_in_effect' => 'failed',
            default => 'unknown',
        };
        $detail = $identity['detail'];
        $detail['identity_status'] = $identity['status'];
        if ($identity['status'] === 'dedicated_connection_verified') {
            $detail['scope'] = 'connection_only';
            $detail['unproven_layers'] = [
                'credential_and_process_isolation_o06_unproven',
                'four_identity_duty_separation_incomplete',
                'v18_partial',
                'h1_identity_precondition_unmet',
            ];
        }
        ShadowAudit::insert('autoheal_system_checks', [
            'check_name' => 'p09_runtime_identity', 'status' => $checkStatus,
            'detail' => json_encode($detail), 'checked_at' => $now->toDateTimeString(),
        ], 'checks');

        $out = ['runtime_identity' => $identity['status']];
        foreach (AutohealDb::table('autoheal_credential_checks')->get() as $cred) {
            $status = match ($identity['status']) {
                'dedicated_connection_verified' => 'ok',
                'code_guard_only' => 'overprivileged',
                default => 'unknown',
            };
            if ($cred->expires_at) {
                $days = $now->diffInDays(CarbonImmutable::parse($cred->expires_at), false);
                if ($days < 0) {
                    $status = 'expired';
                } elseif ($days <= 14 && $status === 'ok') {
                    $status = 'expiring';
                }
            }
            ShadowAudit::update('autoheal_credential_checks', (int) $cred->id,
                ['status' => $status, 'last_checked_at' => $now->toDateTimeString()], 'checks');
            $out[$cred->name] = $status;
        }
        return $out;
    }

    /**
     * Read back the effective privileges of the runtime DB identity.
     * Statuses:
     * - dedicated_connection_verified: a dedicated identity whose grants
     *   do not include write access outside autoheal_* tables (connection
     *   layer only, R-04 - not full identity isolation).
     * - code_guard_only: the runtime identity is broader (e.g. the panel
     *   application user); in H0 the binding control is the ShadowAudit
     *   code-level guard, and provisioning a dedicated least-privilege
     *   identity is an H1 entry requirement. Reported honestly, with the
     *   actual grants as evidence.
     * - unknown: the grant set could not be read back.
     */
    private function runtimeIdentity(): array
    {
        try {
            $conn = DB::connection();
            $driver = $conn->getDriverName();
            if ($driver === 'mysql') {
                $rows = $conn->select('SHOW GRANTS FOR CURRENT_USER()');
                $grants = [];
                foreach ($rows as $row) {
                    $vals = array_values((array) $row);
                    if ($vals) {
                        $grants[] = (string) $vals[0];
                    }
                }
                $user = (string) ($conn->selectOne('SELECT CURRENT_USER() AS u')->u ?? '');
                $globalAll = collect($grants)->contains(fn ($g) => str_contains($g, 'ALL PRIVILEGES') && str_contains($g, 'ON *.*'));
                $autohealOnly = !$globalAll && collect($grants)->every(function ($g) {
                    return !preg_match('/\b(INSERT|UPDATE|DELETE|ALL PRIVILEGES)\b/', $g)
                        || str_contains($g, 'autoheal_');
                });
                return [
                    'status' => $autohealOnly ? 'dedicated_connection_verified' : 'code_guard_only',
                    'detail' => [
                        'driver' => 'mysql', 'current_user' => $user,
                        'grants' => array_slice($grants, 0, 8), 'global_all_privileges' => $globalAll,
                        'note' => $autohealOnly
                            ? 'runtime grants carry no write outside autoheal_* tables'
                            : 'runtime identity is the panel application user; H0 mitigation is the ShadowAudit code guard; dedicated least-privilege identity is an H1 entry requirement',
                    ],
                ];
            }
            return [
                'status' => 'unknown',
                'detail' => ['driver' => $driver, 'note' => 'grant readback not available for this driver'],
            ];
        } catch (\Throwable $e) {
            return ['status' => 'unknown', 'detail' => ['error' => $e->getMessage()]];
        }
    }

    /** Register AUTOHEAL's own minimal credential identity (idempotent). */
    public function registerOwnCredential(): void
    {
        $exists = AutohealDb::table('autoheal_credential_checks')->where('name', 'autoheal-shadow')->exists();
        if (!$exists) {
            ShadowAudit::insert('autoheal_credential_checks', [
                'name' => 'autoheal-shadow', 'kind' => 'panel-internal',
                'expires_at' => null,
                'permission_scope' => 'autoheal:write-own-tables; everything-else:read',
                'status' => 'unknown', 'last_checked_at' => null,
            ], 'checks');
        }
    }

    /** Retention (U-09): raw observations 14d, evaluations 90d; audit kept >=365d. */
    public function retention(CarbonImmutable $now): array
    {
        // F-P-17-01: a missing/invalid retention config must never
        // collapse to 0 days (cutoff = $now would delete ALL history).
        // Fall back to the documented 14d/90d and floor at 1 day.
        $obsDays = max(1, (int) config('autoheal.retention.observations_days', 14));
        $obsCut = $now->subDays($obsDays)->toDateTimeString();
        $obs = ShadowAudit::deleteWhere('autoheal_observations', fn ($q) => $q->where('observed_at', '<', $obsCut), 'checks');
        $evalDays = max(1, (int) config('autoheal.retention.evaluations_days', 90));
        $evalCut = $now->subDays($evalDays)->toDateTimeString();
        $eval = ShadowAudit::deleteWhere('autoheal_evaluations', fn ($q) => $q->where('evaluated_at', '<', $evalCut), 'checks');
        return ['observations_deleted' => $obs, 'evaluations_deleted' => $eval];
    }

    /**
     * G2 probe-plan reconciliation (M-12 / M-12-R1 / M-12-R2 / M-12-R3 /
     * M-12-R4).
     * - Plan unit: the INDIVIDUAL SAMPLE (point x entry x slot); a slot
     *   is done only when LOG-0 holds a result for that entry from that
     *   point in that slot. One real sample completes exactly ONE slot
     *   (M-12-R3): its 1-minute slot when planned, else its 5-minute
     *   slot; slot timestamps are deduplicated (finer cadence wins) and
     *   SUSPECT 1-minute slots start no earlier than the SUSPECT
     *   state's state_since. Materialised slots are seeded back into
     *   the plan (M-12-R4), so attribution never changes when an
     *   entry's health state changes between cycles.
     * - Plan SOURCE: the effective sampling plan of the LOG-0 design -
     *   every LIVE probe point (one that reported within 7 days) is
     *   EXPECTED to probe EVERY published entry each cycle. NOTE
     *   (SC-01 root cause, 2026-12-06): probe hosts execute only the
     *   entries configured in their local /etc/log0/probe.json - the
     *   panel does NOT push the published list. Registering an entry
     *   therefore requires a matching probe-host config rollout;
     *   pairs planned here but never executed surface as missed,
     *   which is exactly how the entry:2-5 gap was detected. Pairs are therefore
     *   live-points x published-entries, derived from panel state, not
     *   from which samples happened to arrive.
     * - Cadence: 5-minute slots normally; entries whose health state is
     *   SUSPECT are planned at the frozen design's 1-minute SUSPECT
     *   cadence (probe_round_seconds) inside the live 2h window.
     * - Backfill: the window starts at the plan watermark (latest
     *   materialised slot) and advances at most 24h per run, so a long
     *   scheduler outage is caught up over successive runs instead of
     *   leaving a permanent hole in the denominator.
     */
    public function reconcileProbeRuns(CarbonImmutable $now): array
    {
        $counts = ['planned' => 0, 'done' => 0, 'missed' => 0];
        if (!\Illuminate\Support\Facades\Schema::hasTable('log_probe_results')
            || !\Illuminate\Support\Facades\Schema::hasTable('log_entries')) {
            return $counts;
        }
        $livePoints = DB::table('log_probe_results')
            ->where('checked_at', '>=', $now->subDays(7)->toDateTimeString())
            ->distinct()->pluck('probe_point')->all();
        $entryIds = DB::table('log_entries')->pluck('entry_id')->map(fn ($e) => (int) $e)->all();
        $pairs = [];
        foreach ($livePoints as $point) {
            foreach ($entryIds as $entryId) {
                $pairs[] = [$point, $entryId];
            }
        }
        if (!$pairs) {
            return $counts;
        }
        $cutoffs = [];
        // Registry sync can refresh updated_at. Use it only for legacy rows without a lifecycle snapshot.
        foreach (AutohealDb::table('autoheal_objects')->where('object_type', 'entry')
            ->whereIn('lifecycle_state', ['RETIRED', 'DISABLED'])->get(['object_key', 'lifecycle_effective_at', 'updated_at']) as $row) {
            $entryId = (int) substr($row->object_key, strlen('entry:'));
            $cutoffs[$entryId] = CarbonImmutable::parse($row->lifecycle_effective_at ?? $row->updated_at, 'UTC');
        }
        if (\Illuminate\Support\Facades\Schema::hasTable('log_entry_mappings')) {
            $closedMappings = DB::table('log_entry_mappings as mapping')->whereNotNull('mapping.valid_to')
                ->whereNotExists(function ($query) {
                    $query->selectRaw('1')->from('log_entry_mappings as other')
                        ->whereColumn('other.entry_id', 'mapping.entry_id')
                        ->where(function ($query) {
                            $query->whereNull('other.valid_to')
                                ->orWhereColumn('other.valid_from', '>', 'mapping.valid_from');
                        });
                })->get(['mapping.entry_id', 'mapping.valid_to']);
            foreach ($closedMappings as $mapping) {
                $end = CarbonImmutable::parse($mapping->valid_to, 'UTC');
                $cutoffs[$mapping->entry_id] = isset($cutoffs[$mapping->entry_id])
                    ? $end->min($cutoffs[$mapping->entry_id]) : $end;
            }
        }
        // SUSPECT entries and WHEN each became suspect (M-12-R3): the
        // 1-minute cadence is planned from the moment the SUSPECT state
        // actually took effect (state_since), never earlier.
        $suspectSince = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('autoheal_health_states')) {
            foreach (AutohealDb::table('autoheal_objects as o')
                ->join('autoheal_health_states as hs', 'hs.object_id', '=', 'o.id')
                ->where('o.object_type', 'entry')->where('hs.health_state', 'SUSPECT')
                ->select('o.object_key', 'hs.state_since')->get() as $row) {
                $suspectSince[(int) substr($row->object_key, strlen('entry:'))] = CarbonImmutable::parse($row->state_since, 'UTC');
            }
        }
        $slotNow = $now->startOfHour()->addMinutes(intdiv($now->minute, 5) * 5);
        // Backfill direction (M-12-R3): start AT the watermark (minus a
        // 10-minute overlap) and advance FORWARD at most 24h per run.
        // Successive runs keep advancing until caught up - the window is
        // never re-anchored to "now", so a 72h outage leaves no
        // permanent hole in the plan denominator.
        $watermark = AutohealDb::table('autoheal_probe_runs')->max('scheduled_at');
        $windowFrom = $watermark
            ? CarbonImmutable::parse($watermark, 'UTC')->subMinutes(10)
            : $now->subHours(2);
        $windowToTs = min($slotNow->addMinutes(5), $windowFrom->addHours(24));
        $windowTo = $windowToTs->toDateTimeString();

        // Slot plan per pair FIRST (M-12-R3): slots are keyed by their
        // timestamp, so a timestamp that is both a 5-minute boundary and
        // a 1-minute slot exists exactly once, at the finer cadence.
        // 5-minute base cadence spans the whole window; SUSPECT entries
        // add 1-minute slots inside the live window (last 2h) but never
        // before the SUSPECT state took effect.
        $liveFrom = $now->subHours(2);
        $plan = [];
        foreach ($pairs as [$point, $entryId]) {
            $slots = [];
            // 5-minute slots stay on 5-minute boundaries and never pass
            // the window cap: during backfill the cap (watermark + 24h)
            // sits far below the current slot.
            $cap = $slotNow->lte($windowToTs) ? $slotNow : $windowToTs;
            $top = $cap->startOfHour()->addMinutes(intdiv($cap->minute, 5) * 5);
            for ($s = $top; $s->gte($windowFrom); $s = $s->subMinutes(5)) {
                $slots[$s->toDateTimeString()] = [$s, 5];
            }
            if (isset($suspectSince[$entryId])) {
                $oneFrom = $liveFrom->max($windowFrom)->max($suspectSince[$entryId]->startOfMinute());
                for ($s = $now->startOfMinute(); $s->gte($oneFrom) && $s->lte($windowToTs); $s = $s->subMinute()) {
                    $slots[$s->toDateTimeString()] = [$s, 1]; // finer cadence wins the shared timestamp
                }
            }
            if (isset($cutoffs[$entryId])) {
                $slots = array_filter($slots, fn ($slot) => $slot[0]->lt($cutoffs[$entryId]));
            }
            ksort($slots);
            $plan[$point . '|' . $entryId] = ['point' => $point, 'entry' => $entryId, 'slots' => $slots];
        }

        $existing = [];
        foreach (AutohealDb::table('autoheal_probe_runs')->whereBetween('scheduled_at', [$windowFrom->toDateTimeString(), $windowTo])->get() as $row) {
            $existing[$row->probe_point . '|' . $row->entry_id . '|' . $row->scheduled_at] = $row;
        }
        // Materialised history is part of the plan (M-12-R4): a slot
        // that already exists as a probe_runs row for a live pair stays
        // in the plan even when the entry's CURRENT health state would
        // no longer generate it (e.g. a 1-minute SUSPECT slot after the
        // entry recovered). The plan set therefore only ever grows and
        // never changes meaning, so a sample's attribution - decided by
        // this set alone - is stable across reconciliation cycles and
        // health-state changes. Cadence of a materialised-only slot is
        // inferred from its timestamp (for the missed cutoff): a
        // non-boundary timestamp can only be a 1-minute slot; a
        // boundary timestamp takes this round's generated cadence
        // (1 inside the SUSPECT plan, otherwise 5).
        foreach ($existing as $row) {
            $pairKey = $row->probe_point . '|' . (int) $row->entry_id;
            if (!isset($plan[$pairKey])) {
                continue;
            }
            $ts = (string) $row->scheduled_at;
            if (isset($plan[$pairKey]['slots'][$ts])) {
                continue;
            }
            $slot = CarbonImmutable::parse($ts, 'UTC');
            if (isset($cutoffs[$row->entry_id]) && $slot->gte($cutoffs[$row->entry_id])) {
                continue;
            }
            $isBoundary = $slot->second === 0 && $slot->minute % 5 === 0;
            $cadence = !$isBoundary ? 1 : (isset($suspectSince[(int) $row->entry_id]) ? 1 : 5);
            $plan[$pairKey]['slots'][$ts] = [$slot, $cadence];
        }
        foreach ($plan as &$pairPlanRef) {
            ksort($pairPlanRef['slots']);
        }
        unset($pairPlanRef);
        // One sample completes exactly ONE slot (M-12-R3 / M-12-R4):
        // within its (point, entry) plan it belongs to the plan slot at
        // its exact minute timestamp when one exists (that row is a
        // 1-minute slot, or the 5-minute slot sharing the timestamp),
        // otherwise to the 5-minute slot containing it - never to both,
        // and never re-attributed by a later cycle.
        $doneSet = [];
        foreach (DB::table('log_probe_results')->whereBetween('checked_at', [$windowFrom->toDateTimeString(), $windowTo])
            ->select('probe_point', 'entry_id', 'checked_at')->get() as $r) {
            $pairKey = $r->probe_point . '|' . (int) $r->entry_id;
            if (!isset($plan[$pairKey])) {
                continue;
            }
            $t = CarbonImmutable::parse($r->checked_at, 'UTC');
            $minuteSlot = $t->startOfMinute()->toDateTimeString();
            $slot5 = $t->startOfHour()->addMinutes(intdiv($t->minute, 5) * 5)->toDateTimeString();
            if (isset($plan[$pairKey]['slots'][$minuteSlot])) {
                $doneSet[$pairKey . '|' . $minuteSlot] = true;
            } elseif (isset($plan[$pairKey]['slots'][$slot5])) {
                $doneSet[$pairKey . '|' . $slot5] = true;
            }
        }
        foreach ($plan as $pairKey => $pairPlan) {
            $point = $pairPlan['point'];
            $entryId = $pairPlan['entry'];
            foreach ($pairPlan['slots'] as [$slot, $cadenceMin]) {
                $key = $pairKey . '|' . $slot->toDateTimeString();
                $row = $existing[$key] ?? null;
                // Keep materialised history immutable once the entry's cutoff takes effect.
                if ($row && isset($cutoffs[$entryId]) && $cutoffs[$entryId]->lte($now)) {
                    continue;
                }
                if (!$row) {
                    $id = ShadowAudit::insert('autoheal_probe_runs', [
                        'probe_point' => $point, 'entry_id' => $entryId,
                        'scheduled_at' => $slot->toDateTimeString(),
                        'started_at' => null, 'finished_at' => null, 'status' => 'planned',
                    ], 'checks');
                    $counts['planned']++;
                    $row = (object) ['id' => $id, 'status' => 'planned'];
                    // Backfill the map immediately (M-12-R3): a later
                    // overlapping generation in this same run must see
                    // the row instead of re-inserting the unique key.
                    $existing[$key] = $row;
                }
                if ($row->status === 'planned' || $row->status === 'missed') {
                    if (isset($doneSet[$key])) {
                        ShadowAudit::update('autoheal_probe_runs', (int) $row->id, [
                            'status' => 'done', 'finished_at' => $now->toDateTimeString(),
                        ], 'checks');
                        $counts['done']++;
                    } elseif ($slot->addMinutes($cadenceMin + 5)->lte($now) && $row->status === 'planned') {
                        ShadowAudit::update('autoheal_probe_runs', (int) $row->id, ['status' => 'missed'], 'checks');
                        $counts['missed']++;
                    }
                }
            }
        }
        return $counts;
    }

    /** G2 sampling accounting: completeness over planned probe runs. */
    public function samplingCompleteness(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $q = AutohealDb::table('autoheal_probe_runs')->whereBetween('scheduled_at', [$from->toDateTimeString(), $to->toDateTimeString()]);
        $planned = (clone $q)->count();
        $done = (clone $q)->where('status', 'done')->count();
        $missed = (clone $q)->where('status', 'missed')->count();
        return [
            'planned' => $planned, 'done' => $done, 'missed' => $missed,
            'completeness' => $planned > 0 ? round($done / $planned, 4) : null,
            'target' => config('autoheal.sampling_target'),
        ];
    }
}

<?php

namespace App\Services\Autoheal;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Four-dimension judgement engine (design 2.1/2.2), reworked per GPT
 * review M-02/M-03/M-09/M-11/M-14:
 * - Evidence has THREE states (success / failure / unknown). Missing or
 *   expired evidence is never read as failure.
 * - PATH requires backend health as a necessary condition.
 * - Recovery requires consecutive healthy rounds through RECOVERING and
 *   a stability window; all-expired evidence decays state to UNKNOWN.
 * - Root events aggregate on a DOWN ancestor in the dependency graph,
 *   never on a merely shared parent; events close when members recover.
 * Writes ONLY autoheal_* tables (via ShadowAudit).
 */
class JudgementEngine
{
    public function __construct(private array $cfg)
    {
    }

    public static function fromConfig(): self
    {
        return new self(config('autoheal'));
    }

    public function recordObservation(int $objectId, string $source, string $signal, array $value, CarbonImmutable $observedAt, ?string $configVersion = null, ?string $targetIdentity = null, ?string $dedupeKey = null): int
    {
        $now = CarbonImmutable::now('UTC');
        $row = [
            'object_id' => $objectId, 'source' => $source, 'signal' => $signal,
            'value' => json_encode($value),
            'observed_at' => $observedAt->toDateTimeString(),
            'received_at' => $now->toDateTimeString(),
            'evidence_expires_at' => $observedAt->addSeconds((int) $this->cfg['evidence_ttl_seconds'])->toDateTimeString(),
            'config_version' => $configVersion, 'target_identity' => $targetIdentity,
            'dedupe_key' => $dedupeKey,
        ];
        if ($dedupeKey !== null) {
            return ShadowAudit::insertIgnore('autoheal_observations', $row, 'engine') ?? 0;
        }
        return ShadowAudit::insert('autoheal_observations', $row, 'engine');
    }

    /**
     * Valid evidence: unexpired, inside TTL, not future-dated, clock not
     * degraded (V15). Round independence (M-04): one row per
     * (signal, identity, minute) so duplicate reports of one sample never
     * fill round quotas - for probe AND agent signals alike. Probe rows
     * from a superseded probe config version, or addressed to a different
     * target identity than the object's own, are not current evidence.
     */
    public function validObservations(int $objectId, string $signal, CarbonImmutable $now, ?string $expectedIdentity = null): array
    {
        // F-P-16-24: the evidence window limit is configuration
        // (autoheal.evidence_window_limit), not a hard-coded 60 - with
        // many probe points the old limit silently evicted older valid
        // rounds and round quotas could read as unmet while the
        // evidence existed.
        $rows = $this->currentObservationRows($now)
            ->where('object_id', $objectId)->where('signal', $signal)
            ->orderByDesc('observed_at')->limit((int) ($this->cfg['evidence_window_limit'] ?? 60))->get();
        // Per-point config currency (M-04-R2): once a probe point has
        // reported under a config version, only that version's evidence
        // from THAT point is current - superseded or unversioned rows
        // from the same point no longer judge. Points are independent:
        // one point's upgrade never invalidates another point's evidence.
        $pointConfigMax = [];
        if ($signal === 'probe.handshake') {
            foreach ($rows as $r) {
                if ($r->config_version !== null) {
                    $v0 = json_decode($r->value, true) ?: [];
                    $pt = $v0['probe_point'] ?? '?';
                    $pointConfigMax[$pt] = max($pointConfigMax[$pt] ?? 0, (int) $r->config_version);
                }
            }
        }
        $out = [];
        $seenRound = [];
        foreach ($rows as $r) {
            $v = json_decode($r->value, true) ?: [];
            if (!$this->clockIsValid($v)) {
                continue;
            }
            if ($signal === 'probe.handshake') {
                $pt = $v['probe_point'] ?? '?';
                if (isset($pointConfigMax[$pt])
                    && ($r->config_version === null || (int) $r->config_version < $pointConfigMax[$pt])) {
                    continue; // superseded / unversioned evidence from a versioned point
                }
                if ($expectedIdentity !== null && $r->target_identity !== null
                    && $r->target_identity !== $expectedIdentity) {
                    continue; // evidence about a different target identity
                }
                $roundKey = ($v['probe_point'] ?? '?') . '@' . substr((string) $r->observed_at, 0, 16);
                if (isset($seenRound[$roundKey])) {
                    continue; // duplicate report of the same sampling round
                }
                $seenRound[$roundKey] = true;
            }
            if (in_array($signal, ['agent.instance', 'agent.leg_check'], true)) {
                $roundKey = $signal . '@' . substr((string) $r->observed_at, 0, 16);
                if (isset($seenRound[$roundKey])) {
                    continue;
                }
                $seenRound[$roundKey] = true;
            }
            $out[] = ['value' => $v, 'observed_at' => $r->observed_at, 'source' => $r->source];
        }
        return $out;
    }

    private function currentObservationRows(CarbonImmutable $now): \Illuminate\Database\Query\Builder
    {
        return AutohealDb::table('autoheal_observations')
            ->where('evidence_expires_at', '>', $now->toDateTimeString())
            ->where('observed_at', '>=', $now->subSeconds((int) $this->cfg['evidence_ttl_seconds'])->toDateTimeString())
            ->where('observed_at', '<=', $now->addSeconds(120)->toDateTimeString());
    }

    private function clockIsValid(array $value): bool
    {
        // F-P-16-23 (partial, contract conflict registered in the build
        // report): a clock field that is PRESENT but null / non-numeric
        // previously collapsed to offset 0 via the ?? 0 + (int) cast and
        // passed as a healthy clock - that hole is closed here. A field
        // that is ABSENT stays valid by design: HealthIngest writes
        // observations without clock_offset_ms whenever the reporting
        // agent did not report a clock (its $base merge makes the field
        // optional), and panel-internal signals never carry it - the
        // V15 rule degrades evidence whose clock is MEASURED skewed,
        // not evidence whose source reports no clock.
        if (array_key_exists('clock_offset_ms', $value)) {
            if (!is_numeric($value['clock_offset_ms'])) {
                return false;
            }
            return abs((int) $value['clock_offset_ms']) <= (int) $this->cfg['clock_skew_degrade_ms'];
        }
        return true;
    }

    private function latestEvidenceAt(object $object, CarbonImmutable $now): ?string
    {
        $rows = $this->currentObservationRows($now)->where(function ($query) use ($object) {
            $query->where('object_id', $object->id);
            if ($object->object_type === 'machine') {
                $query->orWhere(function ($children) use ($object) {
                    $children->whereIn('object_id', AutohealDb::table('autoheal_objects')->select('id')
                        ->where('parent_object_id', $object->id))
                        ->whereIn('signal', ['agent.instance', 'agent.leg_check']);
                });
            }
        });

        $latest = null;
        foreach ($rows->cursor() as $row) {
            $value = json_decode($row->value, true) ?: [];
            if (!$this->clockIsValid($value)) {
                continue;
            }
            $at = $row->observed_at;
            if ($row->signal === 'panel.machine_seen_age') {
                $seconds = (int) ($value['seconds'] ?? 999999);
                if ($seconds >= 999999) {
                    continue;
                }
                $at = CarbonImmutable::parse($at, 'UTC')->subSeconds($seconds)->toDateTimeString();
            }
            if ($latest === null || $at > $latest) {
                $latest = $at;
            }
        }
        return $latest;
    }

    private function touchLastEvidence(object $object, object $state, CarbonImmutable $now): void
    {
        $latest = $this->latestEvidenceAt($object, $now);
        if ($latest !== null && ($state->last_evidence_at === null || $latest > $state->last_evidence_at)) {
            ShadowAudit::update('autoheal_health_states', (int) $state->id, [
                'last_evidence_at' => $latest, 'updated_at' => $now->toDateTimeString(),
            ], 'engine');
        }
    }

    private function noteUnknownReason(object $object, string $reason, CarbonImmutable $now): void
    {
        $meta = json_decode($object->metadata ?? 'null', true) ?: [];
        if (($meta['unknown_reason'] ?? null) === $reason && isset($meta['unknown_since'])) {
            return;
        }
        $at = $now->toDateTimeString();
        $meta['unknown_reason'] = $reason;
        $meta['unknown_reason_at'] = $at;
        $meta['unknown_since'] ??= $at;
        ShadowAudit::update('autoheal_objects', (int) $object->id, [
            'metadata' => json_encode($meta), 'updated_at' => $at,
        ], 'engine');
    }

    private function transition(object $object, object $state, string $to, ?string $domain, string $rule, array $evidence, CarbonImmutable $now, ?int $rootEventId = null): void
    {
        ShadowAudit::insert('autoheal_evaluations', [
            'object_id' => $object->id, 'from_state' => $state->health_state, 'to_state' => $to,
            'rule' => $rule, 'evidence' => json_encode($evidence),
            'evaluated_at' => $now->toDateTimeString(),
        ], 'engine');
        $update = [
            'health_state' => $to, 'fault_domain' => $domain,
            'root_event_id' => $rootEventId ?? $state->root_event_id,
            'state_since' => $to !== $state->health_state ? $now->toDateTimeString() : $state->state_since,
            'version' => ((int) $state->version) + 1, 'updated_at' => $now->toDateTimeString(),
        ];
        // Recovery persistence (M-11-R3): a transition INTO a fault state
        // is itself a failure observation - pin its moment and domain on
        // the state row so the stability window survives evidence expiry.
        // Transitions to UNKNOWN (evidence_expired /
        // probe_evidence_insufficient / lifecycle_gate) NEVER clear these
        // columns: they record missing evidence, not recovery.
        if (in_array($to, ['DOWN', 'DEGRADED'], true) && $domain !== null && Schema::hasColumn('autoheal_health_states', 'last_failure_at')) {
            $update['last_failure_at'] = $now->toDateTimeString();
            $update['last_fault_domain'] = $domain;
        }
        ShadowAudit::update('autoheal_health_states', (int) $state->id, $update, 'engine');
    }

    /**
     * Pin a failure moment observed WITHOUT a state transition (M-11-R3):
     * a negative sampling cycle seen while already RECOVERING restarts
     * the stability window even though no transition fires.
     */
    private function noteFailure(object $state, string $at, ?string $domain): void
    {
        if (!Schema::hasColumn('autoheal_health_states', 'last_failure_at')) {
            return;
        }
        $cur = $state->last_failure_at ?? null;
        if ($cur !== null && strcmp((string) $cur, $at) >= 0) {
            return;
        }
        $update = ['last_failure_at' => $at];
        if ($domain !== null) {
            $update['last_fault_domain'] = $domain;
        }
        ShadowAudit::update('autoheal_health_states', (int) $state->id, $update, 'engine');
    }

    public function alert(?int $objectId, string $kind, string $message, string $severity = 'warning', ?int $rootEventId = null): void
    {
        $recent = AutohealDb::table('autoheal_alerts')->where('object_id', $objectId)->where('kind', $kind)
            ->where('created_at', '>', CarbonImmutable::now('UTC')->subMinutes(10)->toDateTimeString())->exists();
        if ($recent) {
            return;
        }
        ShadowAudit::insert('autoheal_alerts', [
            'object_id' => $objectId, 'root_event_id' => $rootEventId, 'kind' => $kind,
            'severity' => $severity, 'message' => $message,
            'created_at' => CarbonImmutable::now('UTC')->toDateTimeString(), 'acked_at' => null,
        ], 'engine');
    }

    /**
     * Probe-evidence taint set (M-04-R3): {(probe_point, minute bucket)}
     * in which that point's OWN self-health check failed in that sampling
     * round. A handshake reported by a point in a round where the point
     * itself was broken is not evidence about the target - in either
     * direction. Self-health and handshake rows share one origin and one
     * minute (LOG-0 bridge), so the minute bucket is the round key.
     */
    private function probeTaintSet(int $objectId, CarbonImmutable $now): array
    {
        $taint = [];
        foreach ($this->validObservations($objectId, 'probe.self', $now) as $row) {
            if (($row['value']['ok'] ?? true) === false) {
                $taint[($row['value']['probe_point'] ?? '?') . '@' . substr((string) $row['observed_at'], 0, 16)] = true;
            }
        }
        return $taint;
    }

    /**
     * The ONLY handshake evidence any judgement path may consume
     * (M-04-R3): valid observations minus the rounds tainted by the
     * reporting point's own failure, minus ALL of them when the patrol
     * credential is positively confirmed invalid (see below).
     */
    private function usableHandshakes(int $objectId, CarbonImmutable $now, ?string $expectedIdentity = null): array
    {
        $rows = $this->validObservations($objectId, 'probe.handshake', $now, $expectedIdentity);
        if ($this->patrolCredentialInvalid($now)) {
            return [];
        }
        $taint = $this->probeTaintSet($objectId, $now);
        if (!$taint) {
            return $rows;
        }
        return array_values(array_filter($rows, function ($r) use ($taint) {
            $key = ($r['value']['probe_point'] ?? '?') . '@' . substr((string) $r['observed_at'], 0, 16);
            return !isset($taint[$key]);
        }));
    }

    /**
     * Patrol credential check (M-04-R3 / V05), panel-side and independent
     * of probe evidence: the probes authenticate their handshakes with
     * the panel account config('autoheal.patrol_user_id'). Returns true
     * ONLY on positive confirmation of invalidity - the account row is
     * missing, banned, or expired. A valid account, an unconfigured id,
     * or ANY check error returns false: missing evidence never exempts
     * (safety asymmetry - only positive evidence can taint).
     */
    private function patrolCredentialInvalid(CarbonImmutable $now): bool
    {
        $uid = $this->cfg['patrol_user_id'] ?? null;
        if (!$uid) {
            return false;
        }
        try {
            if (!Schema::hasTable('v2_user')) {
                return false;
            }
            $user = DB::table('v2_user')->where('id', (int) $uid)->first();
            if (!$user) {
                return true; // positively confirmed: account does not exist
            }
            if (!empty($user->banned)) {
                return true;
            }
            $exp = $user->expired_at ?? null;
            if ($exp !== null && (int) $exp !== 0 && (int) $exp <= $now->timestamp) {
                return true;
            }
            return false;
        } catch (\Throwable) {
            return false; // check failure is not evidence of invalidity
        }
    }

    /**
     * Evidence-insufficiency gate (M-04-R3, replaces the old global
     * latest-probe.self switch): after taint filtering, an object whose
     * reporters filed self-health failures in the CURRENT round has no
     * usable handshake evidence for that round - the verdict is
     * "evidence insufficient", never a target fault (V04/V05 semantics).
     * Points/rounds without self-health failures judge normally.
     */
    private function probeEvidenceInsufficient(int $objectId, CarbonImmutable $now): bool
    {
        if ($this->patrolCredentialInvalid($now)) {
            // The credential taints PROBE evidence only: an object with
            // no probe evidence in play is judged on its other signals.
            $hasProbeEvidence = $this->validObservations($objectId, 'probe.handshake', $now)
                || $this->validObservations($objectId, 'probe.self', $now);
            if (!$hasProbeEvidence) {
                return false;
            }
            $this->alert($objectId, 'probe_credential_invalid',
                'patrol account positively confirmed invalid (missing/banned/expired); all handshake evidence treated as credential-tainted, never as target failure', 'critical');
            return true;
        }
        $headBucket = substr($now->toDateTimeString(), 0, 16);
        foreach ($this->validObservations($objectId, 'probe.self', $now) as $row) {
            if (($row['value']['ok'] ?? true) === false
                && substr((string) $row['observed_at'], 0, 16) === $headBucket) {
                return true;
            }
        }
        return false;
    }

    /**
     * Three-state data-plane verdict from USABLE probe evidence: ok|fail|unknown.
     *
     * F-P-16-19 debounce: a 'fail' verdict requires the same debounce
     * the entry path applies (evaluateEntryPath $pointFails): at least
     * debounce.probe_rounds consecutive failing rounds from ONE probe
     * point, counting that point's newest rounds. A single failing
     * sample - or scattered fails no single point sustains for
     * probe_rounds - is 'unknown' (evidence insufficient), never
     * 'fail', so it cannot combine with seenDead into a DOWN verdict.
     * 'ok' stays single-sample: the newest usable handshake succeeded.
     */
    private function dataPlaneStatus(int $objectId, CarbonImmutable $now): string
    {
        $probes = $this->usableHandshakes($objectId, $now);
        if (!$probes) {
            return 'unknown';
        }
        if (($probes[0]['value']['ok'] ?? false) === true) {
            return 'ok';
        }
        $rounds = (int) $this->cfg['debounce']['probe_rounds'];
        $byPoint = [];
        foreach ($probes as $o) {
            $byPoint[$o['value']['probe_point'] ?? 'unknown'][] = $o;
        }
        foreach ($byPoint as $rows) {
            if (count($rows) >= $rounds
                && collect(array_slice($rows, 0, $rounds))->every(fn ($o) => ($o['value']['ok'] ?? true) === false)) {
                return 'fail';
            }
        }
        return 'unknown';
    }

    /**
     * Backend health over the object's ACTUAL backend dependency set
     * (M-02-R1/R2): itself (when a backend object), its parent chain and
     * its edge-linked dependencies, filtered to backend-bearing types
     * (machine / inbound / relay_rule / leg - DNS aliases and external
     * resources are not backends and are never asked for instance
     * evidence). EVERY necessary dependency is classified on its own
     * evidence as healthy / unhealthy / unknown, and the aggregate is
     * healthy ONLY when every necessary dependency is healthy: one
     * proven component can no longer speak for unproven ones.
     * A fresh heartbeat (seen_age) alone is control-plane liveness,
     * never backend health evidence.
     */
    public function backendHealth(object $object, CarbonImmutable $now): string
    {
        $backendTypes = ['machine', 'inbound', 'relay_rule', 'leg'];
        // F-P-16-21: a truncated dependency walk cannot prove health -
        // the aggregate over an incomplete set would be a verdict on
        // evidence that was never examined, so it reads 'unknown'.
        $walk = $this->dependencyIdsWithTruncation((int) $object->id);
        if ($walk['truncated']) {
            return 'unknown';
        }
        $candidates = [];
        foreach ($walk['ids'] as $oid) {
            $o = AutohealDb::table('autoheal_objects')->find($oid);
            if ($o && in_array($o->object_type, $backendTypes, true)) {
                $candidates[] = $oid;
            }
        }
        if (!$candidates) {
            return 'unknown';
        }
        $allHealthy = true;
        foreach ($candidates as $oid) {
            $verdict = $this->dependencyVerdict($oid, $now);
            if ($verdict === 'unhealthy') {
                return 'unhealthy';
            }
            if ($verdict !== 'healthy') {
                $allHealthy = false;
            }
        }
        return $allHealthy ? 'healthy' : 'unknown';
    }

    /** One backend dependency's own-evidence verdict. */
    private function dependencyVerdict(int $oid, CarbonImmutable $now): string
    {
        $st = AutohealDb::table('autoheal_health_states')->where('object_id', $oid)->first();
        if ($st && $st->health_state === 'DOWN' && $st->fault_domain === 'BACKEND') {
            return 'unhealthy';
        }
        $obj = AutohealDb::table('autoheal_objects')->find($oid);
        $instances = $this->validObservations($oid, 'agent.instance', $now);
        if ($instances) {
            $alive = $instances[0]['value']['alive'] ?? null;
            if ($alive === false) {
                return 'unhealthy';
            }
            if ($alive === true) {
                return 'healthy';
            }
        }
        $legs = $this->validObservations($oid, 'agent.leg_check', $now);
        if ($legs) {
            if (($legs[0]['value']['ok'] ?? false) === true) {
                return 'healthy';
            }
            if ((int) ($legs[0]['value']['consecutive_fails'] ?? 0) >= (int) $this->cfg['leg_fail_rounds']) {
                return 'unhealthy';
            }
        }
        if ($this->dataPlaneStatus($oid, $now) === 'ok') {
            return 'healthy';
        }
        // A machine may also be proven by a measured-healthy child
        // inbound: the agent reporting that inbound runs on this machine.
        // panel.relay_applied_state = APPLIED is NOT such proof (M-02-R3):
        // it attests configuration consistency only, never that the
        // machine is online or serving now, so it can never independently
        // yield 'healthy' - a machine with only APPLIED evidence stays
        // 'unknown'.
        if ($obj && $obj->object_type === 'machine') {
            foreach (AutohealDb::table('autoheal_objects')->where('parent_object_id', $oid)->pluck('id') as $childId) {
                $childInstances = $this->validObservations((int) $childId, 'agent.instance', $now);
                if ($childInstances && ($childInstances[0]['value']['alive'] ?? null) === true) {
                    return 'healthy';
                }
            }
        }
        return 'unknown';
    }

    /** Dependency set: self + parent chain + edge targets (depends_on*). */
    public function dependencyIds(int $objectId): array
    {
        return $this->dependencyIdsWithTruncation($objectId)['ids'];
    }

    /**
     * F-P-16-21: the BFS guard is a safety bound, not a silent
     * truncation - when it stops the walk with work still queued, the
     * result is INCOMPLETE and callers must know. Returns the ids plus
     * an explicit 'truncated' flag; dependencyIds() keeps the legacy
     * ids-only shape for existing callers.
     *
     * @return array{ids: int[], truncated: bool}
     */
    public function dependencyIdsWithTruncation(int $objectId): array
    {
        $ids = [$objectId => true];
        $queue = [$objectId];
        $guard = 0;
        while ($queue && $guard++ < 64) {
            $cur = array_shift($queue);
            $obj = AutohealDb::table('autoheal_objects')->find($cur);
            if ($obj && $obj->parent_object_id && !isset($ids[(int) $obj->parent_object_id])) {
                $ids[(int) $obj->parent_object_id] = true;
                $queue[] = (int) $obj->parent_object_id;
            }
            foreach (AutohealDb::table('autoheal_object_edges')->where('from_object_id', $cur)->pluck('to_object_id') as $to) {
                if (!isset($ids[(int) $to])) {
                    $ids[(int) $to] = true;
                    $queue[] = (int) $to;
                }
            }
        }
        return ['ids' => array_keys($ids), 'truncated' => $queue !== []];
    }

    public function evaluate(int $objectId, CarbonImmutable $now): string
    {
        $object = AutohealDb::table('autoheal_objects')->find($objectId);
        if (!$object) {
            return 'UNKNOWN';
        }
        $state = AutohealDb::table('autoheal_health_states')->where('object_id', $objectId)->first();
        if (!$state) {
            return 'UNKNOWN';
        }
        if (!ObjectRegistry::isActionable($object) || $object->lifecycle_state === 'MAINTENANCE') {
            if ($state->health_state !== 'UNKNOWN') {
                $this->transition($object, $state, 'UNKNOWN', null, 'lifecycle_gate', [], $now);
            }
            return 'UNKNOWN';
        }

        $this->touchLastEvidence($object, $state, $now);

        // SC-02 evidence override (GPT SC review 2026-12-06): the
        // stock_no_instance exemption is a NAME/metadata classification,
        // never a permanent exemption. A valid agent.instance observation with
        // alive=true is positive proof an instance is actually deployed
        // for this object, so instance judgement automatically resumes
        // (and a subsequent death is judged DOWN while the live
        // evidence is inside its TTL). alive=false alone is NOT such
        // proof - the agent reports it for never-deployed nodes too,
        // which is exactly the original SC-02 false-positive shape.
        $instances = $this->validObservations($objectId, 'agent.instance', $now);
        $hasLiveInstanceEvidence = collect($instances)->contains(
            fn ($o) => ($o['value']['alive'] ?? null) === true
        );
        $instanceExpected = ObjectRegistry::instanceExpected($object) || $hasLiveInstanceEvidence;
        if ($object->object_type === 'inbound' && !$instanceExpected) {
            if ($state->health_state !== 'UNKNOWN') {
                $this->transition($object, $state, 'UNKNOWN', null, 'stock_no_instance_evidence', [
                    'reason' => 'no_agent_instance_deployed', 'seen_age' => null, 'data_plane' => 'unknown',
                ], $now);
            }
            $this->noteUnknownReason($object, 'stock_no_instance_deployment', $now);
            return 'UNKNOWN';
        }

        $metering = $this->validObservations($objectId, 'agent.metering_age', $now);
        // F-P-16-26: the metering ACK threshold is configuration
        // (autoheal.metering_ack_seconds), like every other threshold
        // in this engine - it was the one hard-coded constant left.
        if ($metering && (int) ($metering[0]['value']['seconds'] ?? 0) > (int) ($this->cfg['metering_ack_seconds'] ?? 600)) {
            $this->alert($objectId, 'metering_ack_timeout', 'metering ACK age exceeds threshold; alert only, never a repoint basis');
        }

        $seen = $this->validObservations($objectId, 'panel.machine_seen_age', $now);
        $seenAge = $seen ? (int) ($seen[0]['value']['seconds'] ?? 0) : null;
        // $instances was already loaded above (SC-02 evidence override).
        $instanceRounds = (int) $this->cfg['debounce']['instance_rounds'];
        $instanceDead = $instanceExpected && count($instances) >= $instanceRounds
            && collect(array_slice($instances, 0, $instanceRounds))->every(fn ($o) => ($o['value']['alive'] ?? true) === false);
        $legs = $this->validObservations($objectId, 'agent.leg_check', $now);
        $legDead = $legs && (int) ($legs[0]['value']['consecutive_fails'] ?? 0) >= (int) $this->cfg['leg_fail_rounds'];
        $dataPlane = $this->dataPlaneStatus($objectId, $now);
        $seenDead = $seenAge !== null && $seenAge > (int) $this->cfg['machine_seen_down_seconds'];

        // --- Backend domain (M-03 three-state separation).
        // F-P-16-20: the three branches below are guarded on the target
        // state - re-confirming a state the object is already in must
        // not insert a fresh evaluations row and bump health_states
        // .version every cycle (unbounded audit/version growth). The
        // failure moment is still pinned via noteFailure(), the same
        // mechanism M-11-R3 uses for transition-less failures.
        if ($legDead) {
            if ($state->health_state !== 'DOWN') {
                $this->transition($object, $state, 'DOWN', 'BACKEND', 'leg_fail_rounds',
                    ['seen_age' => $seenAge, 'data_plane' => $dataPlane], $now);
            } else {
                $this->noteFailure($state, $now->toDateTimeString(), 'BACKEND');
            }
            return 'DOWN';
        }
        // Control-plane split (V02): control channel (instance reports /
        // heartbeat) dead, but the data plane is MEASURED healthy.
        if (($instanceDead || $seenDead) && $dataPlane === 'ok') {
            if ($state->health_state !== 'DEGRADED') {
                $this->transition($object, $state, 'DEGRADED', 'CONTROL_PLANE', 'control_plane_split', ['seen_age' => $seenAge], $now);
            } else {
                $this->noteFailure($state, $now->toDateTimeString(), 'CONTROL_PLANE');
            }
            $this->alert($objectId, 'control_plane', 'control plane abnormal while data plane measured normal; not judged DOWN', 'warning');
            return 'DEGRADED';
        }
        if ($instanceDead || ($seenDead && $dataPlane === 'fail')) {
            if ($state->health_state !== 'DOWN') {
                $this->transition($object, $state, 'DOWN', 'BACKEND',
                    $instanceDead ? 'instance_dead_rounds' : 'seen_age_plus_dataplane_fail',
                    ['seen_age' => $seenAge, 'data_plane' => $dataPlane], $now);
            } else {
                $this->noteFailure($state, $now->toDateTimeString(), 'BACKEND');
            }
            return 'DOWN';
        }
        $machineCycles = $object->object_type === 'machine' ? $this->machineCycles($objectId, $seen, $now) : [];
        $machineHasFreshEvidence = $machineCycles && reset($machineCycles) === 1;
        if ($seenDead && $dataPlane === 'unknown' && !$instanceDead && !$machineHasFreshEvidence) {
            // Heartbeat lost and NO data-plane evidence: suspect, not dead.
            if ($state->health_state !== 'SUSPECT') {
                $this->transition($object, $state, 'SUSPECT', 'UNKNOWN', 'seen_age_evidence_insufficient', ['seen_age' => $seenAge], $now);
            } else {
                $this->noteUnknownReason($object, 'heartbeat_stale_no_dataplane', $now);
            }
            $this->alert($objectId, 'evidence_insufficient', 'heartbeat lost with no data-plane evidence; not judged DOWN');
            return 'SUSPECT';
        }

        if ($object->object_type === 'entry') {
            return $this->evaluateEntryPath($object, $state, $now);
        }

        if ($this->probeEvidenceInsufficient($objectId, $now)) {
            $this->transition($object, $state, 'UNKNOWN', 'UNKNOWN', 'probe_evidence_insufficient', [], $now);
            return 'UNKNOWN';
        }

        if (in_array($object->object_type, ['relay_rule', 'leg', 'dns_alias', 'external_resource'], true)) {
            return $this->evaluateResource($object, $state, $now, $instances, $dataPlane);
        }

        if ($object->object_type === 'machine') {
            // SC-03 (GPT SC review 2026-12-06): a fresh heartbeat
            // (panel.machine_seen_age) proves CONTROL-PLANE reachability
            // only. It may end the SUSPECT evidence-insufficient state,
            // but it must never by itself promote a machine to
            // RECOVERING/HEALTHY - that requires data-plane evidence
            // (child/self agent.instance or agent.leg_check cycles).
            $dataCycles = $this->machineDataCycles($objectId, $now);
            $heartbeatOnly = $machineHasFreshEvidence && $dataCycles === [] && $instances === [];
            if ($heartbeatOnly) {
                if ($state->health_state === 'SUSPECT') {
                    $this->transition($object, $state, 'UNKNOWN', 'UNKNOWN', 'heartbeat_only_control_plane_unproven', ['seen_age' => $seenAge], $now);
                }
                if (in_array($state->health_state, ['SUSPECT', 'UNKNOWN'], true)) {
                    $this->noteUnknownReason($object, 'heartbeat_only_control_plane_unproven', $now);
                    return 'UNKNOWN';
                }
                return $state->health_state;
            }
            return $this->recoveryStep($object, $state, $now, $instances, $dataPlane, $dataCycles);
        }

        return $this->recoveryStep($object, $state, $now, $instances, $dataPlane, $machineCycles);
    }

    private function evaluateResource(object $object, object $state, CarbonImmutable $now, array $instances, string $dataPlane): string
    {
        $cycles = [];
        $id = (int) $object->id;
        switch ($object->object_type) {
            case 'leg':
                $reason = 'leg_check_not_reported';
                foreach ($this->validObservations($id, 'agent.leg_check', $now) as $row) {
                    $ok = $row['value']['ok'] ?? null;
                    if (is_bool($ok)) {
                        $this->mergeCycle($cycles, $row['observed_at'], $ok ? 1 : -1);
                    }
                }
                break;
            case 'relay_rule':
                // SC-04 (GPT SC review 2026-12-06): panel.relay_applied_state
                // is a MACHINE-level signal (one relay_config_version /
                // relay_applied_version pair per machine in PanelSignals).
                // APPLIED therefore proves only that the machine's relay
                // config bundle is in sync - it must NEVER be used as
                // positive evidence that THIS specific relay_rule is
                // healthy. Positive evidence for a rule is data-plane
                // only: agent.leg_check results reported for the rule's
                // own leg object(s). Machine-level BROKEN/CONFLICT stay
                // as negative evidence: an apply failure breaks the
                // machine-wide bundle every rule on that machine shares,
                // so the fault legitimately attributes to all of them.
                $reason = 'relay_no_rule_level_evidence';
                if ($object->parent_object_id !== null) {
                    $parent = (int) $object->parent_object_id;
                    $applyCycles = [];
                    foreach ($this->validObservations($parent, 'panel.relay_applied_state', $now) as $row) {
                        $value = match ($row['value']['state'] ?? null) {
                            'BROKEN' => -1,
                            'CONFLICT' => 0,
                            default => null, // APPLIED: neutral, see above
                        };
                        if ($value !== null) {
                            $this->mergeCycle($applyCycles, $row['observed_at'], $value);
                        }
                    }
                    krsort($applyCycles);
                    $head = reset($applyCycles);
                    $rounds = 0;
                    foreach ($applyCycles as $value) {
                        if ($value !== $head) {
                            break;
                        }
                        $rounds++;
                    }
                    $rule = match (true) {
                        $head === -1 && $rounds >= (int) $this->cfg['debounce']['instance_rounds'] => 'relay_apply_broken_rounds',
                        $head === 0 && $rounds >= 3 => 'relay_config_conflict_rounds',
                        default => null,
                    };
                    if ($rule !== null) {
                        if ($state->health_state !== 'DEGRADED' || $state->fault_domain !== 'BACKEND') {
                            $this->transition($object, $state, 'DEGRADED', 'BACKEND', $rule, ['rounds' => $rounds], $now);
                        }
                        return 'DEGRADED';
                    }
                    foreach ($this->validObservations($parent, 'panel.config_drift', $now) as $row) {
                        // Drift is machine-level too: drift=true is a
                        // neutral cycle; drift=false proves nothing
                        // about this specific rule and adds no cycle.
                        if (($row['value']['drift'] ?? null) === true) {
                            $this->mergeCycle($cycles, $row['observed_at'], 0);
                        }
                    }
                }
                // Rule-level data-plane evidence: leg_check results on
                // this rule's own leg object(s) (parent = this rule).
                foreach (AutohealDb::table('autoheal_objects')->where('parent_object_id', $id)->where('object_type', 'leg')->pluck('id') as $legId) {
                    foreach ($this->validObservations((int) $legId, 'agent.leg_check', $now) as $row) {
                        $ok = $row['value']['ok'] ?? null;
                        if (is_bool($ok)) {
                            $this->mergeCycle($cycles, $row['observed_at'], $ok ? 1 : -1);
                        }
                    }
                }
                break;
            case 'dns_alias':
                [$cycles, $reason] = $this->dnsCycles($object, $now);
                break;
            case 'external_resource':
                [$cycles, $reason] = $this->externalCycles($id, $now);
                break;
        }

        $result = $this->recoveryStep($object, $state, $now, $instances, $dataPlane, $cycles, $cycles !== [], $reason);
        if ($result === 'UNKNOWN' && in_array($reason, [
            'dns_no_recursive_answer', 'dns_authoritative_recursive_divergence',
        ], true)) {
            $this->noteUnknownReason($object, $reason, $now);
        }
        return $result;
    }

    private function dnsCycles(object $object, CarbonImmutable $now): array
    {
        $meta = json_decode($object->metadata ?? 'null', true) ?: [];
        $expected = $meta['registered_expectation'] ?? $meta['expected_authoritative'] ?? null;
        $measured = $meta['authoritative_measured'] ?? $meta['authoritative_all'] ?? [];
        $fresh = ($meta['authoritative_confirmed'] ?? false) && $measured !== []
            && isset($meta['authoritative_checked_at'])
            && abs(CarbonImmutable::parse($meta['authoritative_checked_at'], 'UTC')->diffInSeconds($now)) <= 1200;

        $cycles = [];
        $hasAnswer = $diverged = false;
        foreach ($this->validObservations((int) $object->id, 'panel.dns_recursive', $now) as $row) {
            $ips = $row['value']['ips'] ?? [];
            $value = 0;
            if ($ips !== []) {
                $hasAnswer = true;
                $mismatch = $fresh
                    ? (($expected !== null && !in_array($expected, $measured, true)) || array_intersect($ips, $measured) === [])
                    : ($expected !== null && !in_array($expected, $ips, true));
                $diverged = $diverged || $mismatch;
                $value = $mismatch ? 0 : 1;
            }
            $this->mergeCycle($cycles, $row['observed_at'], $value);
        }
        $reason = match (true) {
            $cycles === [] => 'dns_recursive_not_collected',
            !$hasAnswer => 'dns_no_recursive_answer',
            $diverged => 'dns_authoritative_recursive_divergence',
            default => 'dns_recursive_not_collected',
        };
        return [$cycles, $reason];
    }

    private function externalCycles(int $id, CarbonImmutable $now): array
    {
        $rows = $this->validObservations($id, 'panel.subscription_reach', $now);
        $reason = 'subscription_reach_not_collected';
        if ($rows === []) {
            $reason = 'no_probe_evidence_from_dependent_entries';
            $entries = AutohealDb::table('autoheal_object_edges')->where('to_object_id', $id)
                ->where('edge_type', 'depends_on_external')->pluck('from_object_id');
            foreach ($entries as $entry) {
                $rows = array_merge($rows, $this->usableHandshakes((int) $entry, $now));
            }
        }

        // SC-04 (GPT SC review 2026-12-06): subscription_reach rows are
        // recorded per subscription DOMAIN (PanelSignals stores the
        // domain in the value and as target_identity). They must be
        // attributed per domain: one domain's success must not prove
        // another domain reachable. A minute bucket is positive only
        // when EVERY domain that reported in it succeeded; any domain
        // failure makes the bucket negative. Rows without a domain
        // identity (dependent-entry handshakes proving a shared
        // provider) keep the any-success aggregation semantics, but a
        // per-domain negative verdict for the bucket dominates them.
        $domainVerdict = []; // bucket => per-domain [domain => ok] (newest row per domain wins)
        $otherCycles = [];
        foreach ($rows as $row) {
            $ok = $row['value']['ok'] ?? null;
            if (!is_bool($ok)) {
                continue;
            }
            $bucket = substr($row['observed_at'], 0, 16);
            $domain = $row['value']['domain'] ?? null;
            if (is_string($domain) && $domain !== '') {
                $domainVerdict[$bucket][$domain] ??= $ok;
            } else {
                $otherCycles[$bucket] = max($otherCycles[$bucket] ?? -1, $ok ? 1 : -1);
            }
        }
        $cycles = $otherCycles;
        foreach ($domainVerdict as $bucket => $perDomain) {
            $cycles[$bucket] = in_array(false, $perDomain, true) ? -1 : 1;
        }
        krsort($cycles);
        return [$cycles, $reason];
    }

    private function machineCycles(int $objectId, array $seen, CarbonImmutable $now): array
    {
        $cycles = [];
        foreach ($seen as $row) {
            $seconds = (int) ($row['value']['seconds'] ?? 999999);
            $this->mergeCycle($cycles, $row['observed_at'], $seconds <= (int) $this->cfg['machine_seen_down_seconds'] ? 1 : -1);
        }
        foreach (AutohealDb::table('autoheal_objects')->where('parent_object_id', $objectId)->pluck('id') as $childId) {
            foreach (['agent.instance' => 'alive', 'agent.leg_check' => 'ok'] as $signal => $field) {
                foreach ($this->validObservations((int) $childId, $signal, $now) as $row) {
                    $value = $row['value'][$field] ?? null;
                    if (is_bool($value)) {
                        $this->mergeCycle($cycles, $row['observed_at'], $value ? 1 : -1);
                    }
                }
            }
        }
        krsort($cycles);
        return $cycles;
    }

    /**
     * SC-03: data-plane cycles for a machine - ONLY evidence produced
     * by measuring the backend itself (agent.instance / agent.leg_check
     * reported for the machine's child inbounds), never the panel
     * heartbeat (panel.machine_seen_age, control plane).
     */
    private function machineDataCycles(int $objectId, CarbonImmutable $now): array
    {
        $cycles = [];
        foreach (AutohealDb::table('autoheal_objects')->where('parent_object_id', $objectId)->pluck('id') as $childId) {
            foreach (['agent.instance' => 'alive', 'agent.leg_check' => 'ok'] as $signal => $field) {
                foreach ($this->validObservations((int) $childId, $signal, $now) as $row) {
                    $value = $row['value'][$field] ?? null;
                    if (is_bool($value)) {
                        $this->mergeCycle($cycles, $row['observed_at'], $value ? 1 : -1);
                    }
                }
            }
        }
        krsort($cycles);
        return $cycles;
    }

    private function mergeCycle(array &$cycles, string $at, int $value): void
    {
        $bucket = substr($at, 0, 16);
        if (!isset($cycles[$bucket]) || $value === -1 || $cycles[$bucket] === 0) {
            $cycles[$bucket] = $value;
        }
    }

    /**
     * Recovery with debounce (M-11/M-11-R1): DOWN/DEGRADED/SUSPECT ->
     * RECOVERING on first healthy evidence; RECOVERING -> HEALTHY only
     * after recovery_rounds REAL consecutive healthy evidence rounds
     * (instance-alive rounds and deduped probe-ok rounds, counted from
     * the actual evidence timeline - never synthesised from a single
     * success) spanning the stability window for the fault domain.
     * A fresh negative evidence event during RECOVERING resets the
     * stability window. All evidence expired decays state to UNKNOWN.
     */
    private function recoveryStep(object $object, object $state, CarbonImmutable $now, array $instances, string $dataPlane, array $extraCycles = [], bool $extraEvidence = false, string $noEvidenceReason = 'evidence_expired'): string
    {
        $oid = (int) $object->id;
        $meta = json_decode($object->metadata ?? 'null', true) ?: [];
        // Recovery evidence uses the SAME identity filtering as fault
        // judgement (M-11-R2) AND the same probe taint filtering
        // (M-04-R3): a tainted round is neither a failure nor a success.
        $probes = $this->usableHandshakes($oid, $now, $meta['target_identity'] ?? null);
        // Evidence grouped into SAMPLING CYCLES (M-11-R2): one cycle =
        // one minute bucket, counted ONCE no matter how many probes or
        // signals reported inside it. A cycle is negative when ANY
        // evidence in it is negative (failure dominates), positive when
        // it holds positive evidence and no negative.
        $cycles = $extraCycles;
        foreach ($instances as $o) {
            $alive = $o['value']['alive'] ?? null;
            if ($alive === true) {
                $this->mergeCycle($cycles, (string) $o['observed_at'], 1);
            } elseif ($alive === false) {
                $this->mergeCycle($cycles, (string) $o['observed_at'], -1);
            }
        }
        foreach ($probes as $o) {
            $this->mergeCycle($cycles, (string) $o['observed_at'], (($o['value']['ok'] ?? false) === true) ? 1 : -1);
        }
        krsort($cycles);
        // Persist the newest negative cycle (M-11-R3): while RECOVERING,
        // a fresh failure restarts the stability window - pin it on the
        // state row NOW, because the observation itself expires (TTL
        // 600s) long before a 1800s window can elapse.
        if ($state->health_state === 'RECOVERING') {
            foreach ($cycles as $key => $v) {
                if ($v === -1) {
                    $dom = $state->fault_domain;
                    $this->noteFailure($state, $key . ':00', ($dom !== null && $dom !== 'UNKNOWN') ? $dom : null);
                    break; // newest-first: first negative is the latest
                }
            }
        }
        $hasAnyEvidence = $extraEvidence || $cycles !== []
            || count($this->validObservations($oid, 'panel.machine_seen_age', $now)) > 0;

        if (!$hasAnyEvidence) {
            if ($state->health_state !== 'UNKNOWN') {
                $this->transition($object, $state, 'UNKNOWN', 'UNKNOWN', 'evidence_expired', [], $now);
            }
            if ($state->health_state !== 'UNKNOWN' || $noEvidenceReason !== 'evidence_expired') {
                $this->noteUnknownReason($object, $noEvidenceReason, $now);
            }
            return 'UNKNOWN';
        }
        $headCycle = array_key_first($cycles);
        $healthy = $headCycle !== null && $cycles[$headCycle] === 1;
        if (!$healthy) {
            return $state->health_state;
        }
        if ($state->health_state === 'HEALTHY') {
            return 'HEALTHY';
        }
        if ($state->health_state === 'UNKNOWN') {
            // UNKNOWN reached by evidence EXPIRY after a fault is not
            // "never faulted" (M-11-R2): with a fault history the object
            // re-enters through RECOVERING like any other recovery.
            $faultHistory = AutohealDb::table('autoheal_evaluations')->where('object_id', $oid)
                ->whereIn('to_state', ['DOWN', 'DEGRADED'])->exists();
            if (!$faultHistory) {
                $this->transition($object, $state, 'HEALTHY', null, 'initial_healthy_evidence', [], $now);
                return 'HEALTHY';
            }
            // Re-entry keeps the ORIGINAL fault domain (M-11-R3): the
            // UNKNOWN transit overwrote fault_domain, so the persisted
            // last_fault_domain is authoritative here.
            $this->transition($object, $state, 'RECOVERING', $state->last_fault_domain ?? $state->fault_domain, 'recovery_after_expiry', [], $now);
            return 'RECOVERING';
        }
        if ($state->health_state !== 'RECOVERING') {
            $this->transition($object, $state, 'RECOVERING', $state->fault_domain, 'recovery_started', [], $now);
            return 'RECOVERING';
        }
        // Consecutive positive CYCLES from the head of the timeline.
        $consecutive = 0;
        foreach ($cycles as $v) {
            if ($v === 1) {
                $consecutive++;
            } else {
                break;
            }
        }
        // Stability window runs from the LATER of recovery start and the
        // most recent negative cycle inside the recovery: any failure
        // during the window restarts it, even when a success follows.
        // The failure moment is read from the PERSISTED last_failure_at
        // (M-11-R3): the negative cycle's observation may already have
        // expired out of the valid set, but the window it restarted must
        // not be forgotten with it.
        $windowStart = CarbonImmutable::parse($state->state_since, 'UTC');
        foreach ($cycles as $key => $v) {
            if ($v === -1) {
                $negAt = CarbonImmutable::parse($key . ':00', 'UTC');
                if ($negAt->gt($windowStart)) {
                    $windowStart = $negAt;
                }
                break; // cycles are newest-first; first negative is the latest
            }
        }
        if (!empty($state->last_failure_at)) {
            $persisted = CarbonImmutable::parse($state->last_failure_at, 'UTC');
            if ($persisted->gt($windowStart)) {
                $windowStart = $persisted;
            }
        }
        $rounds = (int) $this->cfg['debounce']['recovery_rounds'];
        // Window length follows the ORIGINAL fault domain (M-11-R3): an
        // UNKNOWN transit must not shrink a PATH 1800s window to the
        // 300s default.
        $domain = $state->last_fault_domain ?? $state->fault_domain ?? 'BACKEND';
        $window = (int) ($this->cfg['stability_window_seconds'][$domain] ?? 300);
        $sinceOk = $windowStart->addSeconds($window)->lte($now);
        if ($consecutive >= $rounds && $sinceOk) {
            $this->transition($object, $state, 'HEALTHY', null, 'recovery_confirmed', ['rounds' => $consecutive], $now);
            return 'HEALTHY';
        }
        return 'RECOVERING';
    }

    private function evaluateEntryPath(object $object, object $state, CarbonImmutable $now): string
    {
        $meta = json_decode($object->metadata ?? 'null', true) ?: [];
        $ambiguous = ($meta['mapping_confidence'] ?? null) === 'AMBIGUOUS';
        // Only USABLE handshake evidence judges (M-04-R3): rounds in
        // which the reporting point's own self-health failed are
        // excluded per (point, round); a positively-invalid patrol
        // credential excludes everything.
        $allProbes = $this->usableHandshakes((int) $object->id, $now, $meta['target_identity'] ?? null);
        if (!$allProbes) {
            if ($this->probeEvidenceInsufficient((int) $object->id, $now)) {
                // A reporting point is broken in the current round (or
                // the patrol credential is invalid): the missing verdict
                // is evidence insufficiency, never a target fault and
                // never mere expiry (V04/V05).
                $this->transition($object, $state, 'UNKNOWN', 'UNKNOWN', 'probe_evidence_insufficient', [], $now);
                return 'UNKNOWN';
            }
            // No current probe evidence at all: decay, never keep a stale
            // verdict alive on expired evidence (M-11-R1).
            if ($state->health_state !== 'UNKNOWN') {
                $this->transition($object, $state, 'UNKNOWN', 'UNKNOWN', 'evidence_expired', [], $now);
            }
            return 'UNKNOWN';
        }
        $byPoint = [];
        foreach ($allProbes as $o) {
            $byPoint[$o['value']['probe_point'] ?? 'unknown'][] = $o;
        }
        $rounds = (int) $this->cfg['debounce']['probe_rounds'];
        $pointFails = function (?string $point) use ($byPoint, $rounds): bool {
            $rows = $point === null ? [] : ($byPoint[$point] ?? []);
            if (count($rows) < $rounds) {
                return false;
            }
            return collect(array_slice($rows, 0, $rounds))->every(fn ($o) => ($o['value']['ok'] ?? true) === false);
        };
        $pointOk = function (string $point) use ($byPoint): bool {
            $rows = $byPoint[$point] ?? [];
            return $rows && ($rows[0]['value']['ok'] ?? false) === true;
        };
        $cnA = $pointFails('cn-shanghai');
        $cnB = $pointFails('cn-alt');
        $overseasOk = $pointOk('overseas-hk') || $pointOk('overseas-jp');
        // M-14-R1: an overseas FAILURE verdict requires explicit failing
        // rounds AND no overseas point reporting success - contradictory
        // evidence can never ground an attribution.
        $overseasFailureRounds = $pointFails('overseas-hk') || $pointFails('overseas-jp');
        $overseasFail = $overseasFailureRounds && !$overseasOk;

        if (!$ambiguous) {
            // PATH: dual-mainland fail + overseas OK + backend HEALTHY (M-02).
            if ($cnA && $cnB && $overseasOk) {
                $backend = $this->backendHealth($object, $now);
                if ($backend === 'healthy') {
                    $this->transition($object, $state, 'DOWN', 'PATH', 'dual_mainland_fail_overseas_ok_backend_healthy', [], $now);
                    return 'DOWN';
                }
                // Necessary evidence missing: no PATH verdict.
                if ($state->health_state !== 'SUSPECT') {
                    $this->transition($object, $state, 'SUSPECT', 'UNKNOWN', 'path_backend_not_proven_healthy', ['backend' => $backend], $now);
                }
                $this->alert($object->id, 'evidence_insufficient', 'Backend health is unproven, so the probe failures cannot be attributed to PATH.');
                return 'SUSPECT';
            }
            // EXTERNAL (M-14/M-14-R1): only for external-dependent
            // entries, with explicit overseas failure rounds, no overseas
            // success, and the backend PROVEN healthy - an unknown backend
            // has not excluded a backend cause.
            $externalDependent = in_array($meta['kind'] ?? '', ['third_party_forward', 'vx_forward'], true)
                || AutohealDb::table('autoheal_object_edges')->where('from_object_id', $object->id)
                    ->whereIn('to_object_id', AutohealDb::table('autoheal_objects')->where('object_type', 'external_resource')->pluck('id'))->exists();
            if ($cnA && $cnB && $overseasFail && $externalDependent && $this->backendHealth($object, $now) === 'healthy') {
                $this->transition($object, $state, 'DOWN', 'EXTERNAL', 'all_points_fail_external_dependency', [], $now);
                return 'DOWN';
            }
        }
        $mainlandOk = $pointOk('cn-shanghai') || $pointOk('cn-alt');
        $failureDetected = collect(array_keys($byPoint))->contains($pointFails);
        $unattributed = $failureDetected && !in_array($state->health_state, ['DOWN', 'DEGRADED'], true);
        // Pin unattributed failures and preserve the recovery stability
        // window when no mainland success reaches recoveryStep() (M-11-R3).
        if ($unattributed || (!$mainlandOk && $state->health_state === 'RECOVERING')) {
            $latestNeg = null;
            foreach ($allProbes as $o) {
                if (($o['value']['ok'] ?? true) === false) {
                    $bucket = substr((string) $o['observed_at'], 0, 16) . ':00';
                    if ($latestNeg === null || strcmp($bucket, $latestNeg) > 0) {
                        $latestNeg = $bucket;
                    }
                }
            }
            if ($latestNeg !== null) {
                $dom = $state->fault_domain;
                $this->noteFailure($state, $latestNeg, (!$unattributed && $dom !== 'UNKNOWN') ? $dom : null);
            }
        }
        // Recovery path stays available even for AMBIGUOUS entries.
        if ($mainlandOk) {
            if ($unattributed) {
                $this->alert($object->id, 'evidence_insufficient', 'Some probe points continue to fail while others succeed, and the fault remains unattributed.');
            }
            return $this->recoveryStep($object, $state, $now, [], 'ok');
        }
        if ($unattributed) {
            if ($state->health_state !== 'SUSPECT') {
                $failureRounds = [];
                foreach ($byPoint as $point => $rows) {
                    $failureRounds[$point] = 0;
                    foreach ($rows as $row) {
                        if (($row['value']['ok'] ?? true) !== false) {
                            break;
                        }
                        $failureRounds[$point]++;
                    }
                }
                $this->transition($object, $state, 'SUSPECT', 'UNKNOWN', 'failure_evidence_unattributed', [
                    'failure_rounds_by_point' => $failureRounds,
                    'backend' => $this->backendHealth($object, $now),
                    'overseas_ok' => $overseasOk,
                    'overseas_failure_rounds' => $overseasFailureRounds,
                    'ambiguous' => $ambiguous,
                ], $now);
            }
            $this->alert($object->id, 'evidence_insufficient', 'Probe failure detected, but evidence is insufficient to attribute the fault.');
            return 'SUSPECT';
        }
        return $state->health_state;
    }

    /**
     * Cycle + root aggregation (M-09): DOWN objects attach to the event of
     * their highest DOWN ancestor; unrelated siblings under a healthy
     * parent stay separate events. Events close when no member is DOWN.
     * Each root event gets an impact estimate (M-10) and its simulated
     * transaction advances on recorded evidence (M-16).
     */
    public function cycle(CarbonImmutable $now): array
    {
        $summary = ['evaluated' => 0, 'down' => 0, 'root_events' => 0];
        $downObjects = [];
        foreach (AutohealDb::table('autoheal_objects')->orderBy('id')->get() as $object) {
            $result = $this->evaluate((int) $object->id, $now);
            $summary['evaluated']++;
            if ($result === 'DOWN') {
                $summary['down']++;
                $downObjects[(int) $object->id] = $object;
            }
        }
        $groups = [];
        foreach ($downObjects as $id => $object) {
            $rootId = $this->downAncestorRoot($object, $downObjects);
            $groups[$rootId][] = $id;
        }
        foreach ($groups as $rootId => $ids) {
            $eventId = $this->openRootEvent($rootId, $ids, $now);
            $summary['root_events']++;
            $txId = SimTransactions::ensureForRootEvent($eventId, $rootId, 'OBSERVE_ONLY');
            (new SimTransactions())->advance($txId, true);
            // Affected set (M-10-R1): event members PLUS the full
            // dependent closure - objects that depend on any member,
            // transitively - so a machine/shared-entry fault counts nodes
            // that have not individually flipped DOWN yet.
            $affected = $ids;
            $queue = $ids;
            $guard = 0;
            while ($queue && $guard++ < 128) {
                $cur = array_shift($queue);
                foreach (AutohealDb::table('autoheal_object_edges')->where('to_object_id', $cur)->pluck('from_object_id') as $from) {
                    if (!in_array((int) $from, $affected, true)) {
                        $affected[] = (int) $from;
                        $queue[] = (int) $from;
                    }
                }
                foreach (AutohealDb::table('autoheal_objects')->where('parent_object_id', $cur)->pluck('id') as $child) {
                    if (!in_array((int) $child, $affected, true)) {
                        $affected[] = (int) $child;
                        $queue[] = (int) $child;
                    }
                }
            }
            // F-P-16-21: same rule for the affected-closure walk - a
            // guard-truncated closure is flagged in the cycle summary
            // instead of silently presenting a partial affected set as
            // complete.
            if ($queue !== []) {
                $summary['affected_truncated'] = true;
            }
            $nodeIds = [];
            foreach ($affected as $oid) {
                $o = AutohealDb::table('autoheal_objects')->find($oid);
                if ($o && $o->node_id) {
                    $nodeIds[] = (int) $o->node_id;
                }
            }
            (new ImpactEstimator())->estimate($eventId, array_values(array_unique($nodeIds)), $now);
        }
        $this->closeResolvedEvents($now);
        return $summary;
    }

    /**
     * Root of a DOWN object (M-09-R1): traverse the FULL dependency graph
     * upward (parent_object_id AND depends_on edges), continuing through
     * intermediates that are not themselves DOWN; the root is the highest
     * DOWN ancestor reached. Self when no DOWN ancestor exists.
     */
    private function downAncestorRoot(object $object, array $downObjects): int
    {
        $visited = [(int) $object->id => true];
        $queue = [(int) $object->id];
        $bestDown = null;
        $bestDepth = -1;
        $depth = [(int) $object->id => 0];
        while ($queue) {
            $cur = array_shift($queue);
            $ups = [];
            $obj = AutohealDb::table('autoheal_objects')->find($cur);
            if ($obj && $obj->parent_object_id) {
                $ups[] = (int) $obj->parent_object_id;
            }
            foreach (AutohealDb::table('autoheal_object_edges')->where('from_object_id', $cur)->pluck('to_object_id') as $to) {
                $ups[] = (int) $to;
            }
            foreach ($ups as $up) {
                if (isset($visited[$up])) {
                    continue;
                }
                $visited[$up] = true;
                $depth[$up] = $depth[$cur] + 1;
                $queue[] = $up;
                if (isset($downObjects[$up]) && $depth[$up] > $bestDepth) {
                    $bestDepth = $depth[$up];
                    $bestDown = $up;
                }
            }
        }
        return $bestDown ?? (int) $object->id;
    }

    /**
     * Event closure (M-09-R1): an event resolves only when EVERY member
     * is confirmed HEALTHY. Members that merely stopped being DOWN
     * (UNKNOWN / SUSPECT / RECOVERING) keep the event OPEN - not-DOWN is
     * not recovery.
     */
    private function closeResolvedEvents(CarbonImmutable $now): void
    {
        foreach (AutohealDb::table('autoheal_root_events')->where('status', 'OPEN')->get() as $event) {
            $members = AutohealDb::table('autoheal_root_event_objects')->where('root_event_id', $event->id)->pluck('object_id')->all();
            if (!$members) {
                continue;
            }
            $states = AutohealDb::table('autoheal_health_states')->whereIn('object_id', $members)->pluck('health_state')->all();
            if (count($states) === count($members) && collect($states)->every(fn ($s) => $s === 'HEALTHY')) {
                ShadowAudit::update('autoheal_root_events', (int) $event->id, [
                    'status' => 'RESOLVED', 'last_seen_at' => $now->toDateTimeString(),
                ], 'engine');
                foreach (AutohealDb::table('autoheal_sim_transactions')->where('root_event_id', $event->id)->pluck('id') as $txId) {
                    (new SimTransactions())->advance((int) $txId, true);
                }
            }
        }
    }

    private function openRootEvent(int $rootObjectId, array $objectIds, CarbonImmutable $now): int
    {
        $existing = AutohealDb::table('autoheal_root_event_objects as reo')
            ->join('autoheal_root_events as re', 're.id', '=', 'reo.root_event_id')
            ->where('reo.object_id', $rootObjectId)->where('re.status', 'OPEN')
            ->orderBy('re.id')->value('re.id');
        if ($existing) {
            $eventId = (int) $existing;
            ShadowAudit::update('autoheal_root_events', $eventId, ['last_seen_at' => $now->toDateTimeString()], 'engine');
        } else {
            $root = AutohealDb::table('autoheal_objects')->find($rootObjectId);
            $st = AutohealDb::table('autoheal_health_states')->where('object_id', $rootObjectId)->first();
            $eventId = ShadowAudit::insert('autoheal_root_events', [
                'title' => 'root cause: ' . ($root->display_name ?? $root->object_key),
                'fault_domain' => $st->fault_domain ?? 'UNKNOWN', 'status' => 'OPEN',
                'first_seen_at' => $now->toDateTimeString(), 'last_seen_at' => $now->toDateTimeString(),
            ], 'engine');
        }
        foreach ($objectIds as $oid) {
            $link = AutohealDb::table('autoheal_root_event_objects')->where('root_event_id', $eventId)->where('object_id', $oid)->exists();
            if (!$link) {
                ShadowAudit::insert('autoheal_root_event_objects', [
                    'root_event_id' => $eventId, 'object_id' => $oid, 'is_root_cause' => $oid === $rootObjectId,
                ], 'engine');
            }
            // F-P-16-25: a member without a health_states row has no
            // state row to point at the event - skip the update instead
            // of casting the missing id to 0 and writing an audit row
            // for a change that landed nowhere. (ShadowAudit::update
            // itself now also refuses to audit zero-row updates,
            // F-P-16-16; this guard keeps the intent explicit here.)
            $healthStateId = AutohealDb::table('autoheal_health_states')->where('object_id', $oid)->value('id');
            if ($healthStateId !== null) {
                ShadowAudit::update('autoheal_health_states',
                    (int) $healthStateId,
                    ['root_event_id' => $eventId], 'engine');
            }
        }
        return $eventId;
    }
}

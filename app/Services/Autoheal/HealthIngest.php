<?php

namespace App\Services\Autoheal;

use Carbon\CarbonImmutable;

/**
 * Agent health-report ingest (design 1.2). The report rides the existing
 * machine-authenticated channel; this service only translates it into
 * observations on autoheal objects. It writes nothing else, ever.
 *
 * Payload contract (see docs/autoheal-h0-schema.md):
 * { machine_id, token, reports: [ {
 *     node_id?: int, relay_rule_id?: string,
 *     observed_at: iso8601,
 *     instance?: {alive:?bool (null = UNKNOWN, never coerced),
 *                 config_applied:bool, applied_version:int,
 *                 apply_error:?string, generation:int, config_revision:int},
 *     listen?: {tcp_ok:?bool, udp_ok:?bool},
 *     leg?: {ok:bool, probe_kind:string, rtt_ms:?int, consecutive_fails:int,
 *            target_port:int, expected_target_port:int},
 *     metering_age_seconds?: int,
 *     resource?: {...}, clock_offset_ms?: int, cert_days_left?: ?int,
 *     config_drift_reason?: ?string
 * } ] }
 *
 * Ownership (M-07): a machine may only report resources registered to
 * itself. Validation (M-07-R1): field types are checked per report and a
 * malformed report is dropped in isolation - it never aborts the batch
 * and never reaches the observation store.
 */
class HealthIngest
{
    public function __construct(private JudgementEngine $engine)
    {
    }

    public function receive(array $payload, CarbonImmutable $received, ?int $authenticatedMachineId = null): int
    {
        $machineId = (int) ($payload['machine_id'] ?? 0);
        // F-P-15-28: when the transport authenticated a machine (the
        // ingest controller resolves the token against ServerMachine),
        // the payload's machine_id must be that very machine - a report
        // may not mint or impersonate another machine's object. Callers
        // that cannot supply an authenticated id keep the legacy contract,
        // but a non-positive id never creates an object.
        if ($machineId <= 0) {
            return 0;
        }
        if ($authenticatedMachineId !== null && $authenticatedMachineId !== $machineId) {
            return 0;
        }
        $machineObj = AutohealDb::table('autoheal_objects')->where('object_type', 'machine')
            ->where('machine_id', $machineId)->first();
        if (!$machineObj) {
            $machineObj = AutohealDb::table('autoheal_objects')->find(
                (new ObjectRegistry())->upsertObject('machine', 'machine:' . $machineId, ['machine_id' => $machineId])
            );
        }
        $reports = (array) ($payload['reports'] ?? []);
        if (count($reports) > 64) {
            $reports = array_slice($reports, 0, 64);
        }
        $count = 0;
        foreach ($reports as $report) {
            try {
                $count += $this->receiveOne($report, $machineId, (int) $machineObj->id, $received);
            } catch (\Throwable) {
                continue; // isolated drop
            }
        }
        return $count;
    }

    /**
     * Inner validation of the fields the judgement engine actually
     * consumes (M-07-R2): types, ranges, and mutual consistency. A
     * report whose leg claims ok=true with consecutive_fails=999 is
     * self-contradictory and is dropped whole - it must never reach the
     * observation store, because the engine reads consecutive_fails as
     * ground truth.
     */
    private function validateJudgementFields(array $report): bool
    {
        $intIn = fn ($v, int $min, int $max) => is_numeric($v) && (int) $v >= $min && (int) $v <= $max;
        if (isset($report['instance'])) {
            $inst = $report['instance'];
            if (array_key_exists('alive', $inst) && !is_bool($inst['alive']) && $inst['alive'] !== null) {
                return false;
            }
            foreach (['applied_version', 'generation', 'config_revision'] as $k) {
                if (isset($inst[$k]) && !$intIn($inst[$k], 0, PHP_INT_MAX)) {
                    return false;
                }
            }
        }
        if (isset($report['listen'])) {
            foreach (['tcp_ok', 'udp_ok'] as $k) {
                if (array_key_exists($k, $report['listen'])
                    && !is_bool($report['listen'][$k]) && $report['listen'][$k] !== null) {
                    return false;
                }
            }
        }
        if (isset($report['leg'])) {
            $leg = $report['leg'];
            if (!array_key_exists('ok', $leg) || !is_bool($leg['ok'])) {
                return false;
            }
            if (!isset($leg['consecutive_fails']) || !$intIn($leg['consecutive_fails'], 0, 10000)) {
                return false;
            }
            // Consistency with the agent's own counter semantics.
            if ($leg['ok'] && (int) $leg['consecutive_fails'] !== 0) {
                return false;
            }
            if (!$leg['ok'] && (int) $leg['consecutive_fails'] < 1) {
                return false;
            }
            if (isset($leg['rtt_ms']) && $leg['rtt_ms'] !== null && !$intIn($leg['rtt_ms'], 0, 600000)) {
                return false;
            }
            foreach (['target_port', 'expected_target_port'] as $k) {
                if (isset($leg[$k]) && !$intIn($leg[$k], 1, 65535)) {
                    return false;
                }
            }
        }
        if (isset($report['metering_age_seconds']) && !$intIn($report['metering_age_seconds'], 0, 604800)) {
            return false;
        }
        if (isset($report['cert_days_left']) && $report['cert_days_left'] !== null
            && !$intIn($report['cert_days_left'], -3650, 3650)) {
            return false;
        }
        if (isset($report['clock_offset_ms']) && !$intIn($report['clock_offset_ms'], -3600000, 3600000)) {
            return false;
        }
        // F-P-15-29: the resource segment was the one section recorded
        // with no field, type or size validation at all. Bound it to a
        // flat map of short keys and scalar values with a total size
        // cap, matching the strictness of the other segments; anything
        // else drops the report whole.
        if (isset($report['resource'])) {
            $resource = $report['resource'];
            if (!is_array($resource) || count($resource) > 32) {
                return false;
            }
            foreach ($resource as $k => $v) {
                if (!is_string($k) || $k === '' || strlen($k) > 64) {
                    return false;
                }
                if ($v !== null && !is_scalar($v)) {
                    return false;
                }
                if (is_string($v) && strlen($v) > 256) {
                    return false;
                }
                if (is_float($v) && !is_finite($v)) {
                    return false;
                }
            }
            if (strlen((string) json_encode($resource)) > 4096) {
                return false;
            }
        }
        return true;
    }

    private function receiveOne(mixed $report, int $machineId, int $machineObjId, CarbonImmutable $received): int
    {
        if (!is_array($report)) {
            return 0;
        }
        foreach (['instance', 'listen', 'leg', 'resource'] as $seg) {
            if (isset($report[$seg]) && !is_array($report[$seg])) {
                return 0;
            }
        }
        if (!$this->validateJudgementFields($report)) {
            return 0;
        }
        if (isset($report['node_id']) && !is_numeric($report['node_id'])) {
            return 0;
        }
        if (isset($report['relay_rule_id']) && !is_scalar($report['relay_rule_id'])) {
            return 0;
        }
        $observed = $received;
        if (isset($report['observed_at'])) {
            if (!is_string($report['observed_at'])) {
                return 0;
            }
            $observed = CarbonImmutable::parse($report['observed_at']); // throws -> isolated drop
        }
        // Reject absurd timestamps: >1 day old or >5 min in the future.
        if ($observed->lt($received->subDay()) || $observed->gt($received->addMinutes(5))) {
            return 0;
        }
        $clock = isset($report['clock_offset_ms']) && is_numeric($report['clock_offset_ms'])
            ? (int) $report['clock_offset_ms'] : null;

        $targets = [];
        if (!empty($report['relay_rule_id'])) {
            $leg = AutohealDb::table('autoheal_objects')->where('object_type', 'leg')
                ->where('relay_rule_id', (string) $report['relay_rule_id'])
                ->where('machine_id', $machineId)->first();
            if ($leg) {
                $targets[] = (int) $leg->id;
            }
        } elseif (!empty($report['node_id'])) {
            $inbound = AutohealDb::table('autoheal_objects')->where('object_type', 'inbound')
                ->where('node_id', (int) $report['node_id'])
                ->where('machine_id', $machineId)->first();
            if ($inbound) {
                $targets[] = (int) $inbound->id;
            }
        } else {
            $targets[] = $machineObjId;
        }
        if ($targets === []) {
            return 0;
        }

        $count = 0;
        foreach ($targets as $objectId) {
            $base = $clock !== null ? ['clock_offset_ms' => $clock] : [];
            if (isset($report['instance'])) {
                $this->engine->recordObservation($objectId, 'agent', 'agent.instance',
                    $base + (array) $report['instance'], $observed);
                $count++;
            }
            if (isset($report['listen'])) {
                $this->engine->recordObservation($objectId, 'agent', 'agent.listen',
                    $base + (array) $report['listen'], $observed);
                $count++;
            }
            if (isset($report['leg'])) {
                $this->engine->recordObservation($objectId, 'agent', 'agent.leg_check',
                    $base + (array) $report['leg'], $observed);
                $count++;
            }
            if (isset($report['metering_age_seconds']) && is_numeric($report['metering_age_seconds'])) {
                $this->engine->recordObservation($objectId, 'agent', 'agent.metering_age',
                    $base + ['seconds' => (int) $report['metering_age_seconds']], $observed);
                $count++;
            }
            if (isset($report['resource'])) {
                $this->engine->recordObservation($objectId, 'agent', 'agent.resource',
                    $base + (array) $report['resource'], $observed);
                $count++;
            }
            if (isset($report['cert_days_left']) && is_numeric($report['cert_days_left'])) {
                $this->engine->recordObservation($objectId, 'agent', 'agent.cert',
                    $base + ['days_left' => (int) $report['cert_days_left']], $observed);
                $count++;
            }
            if (!empty($report['config_drift_reason']) && is_string($report['config_drift_reason'])) {
                $this->engine->recordObservation($objectId, 'agent', 'panel.config_drift',
                    $base + ['drift' => true, 'reason' => $report['config_drift_reason']], $observed);
                $count++;
            }
        }
        return $count;
    }
}

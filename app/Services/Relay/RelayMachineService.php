<?php

namespace App\Services\Relay;

use App\Models\RelayAuditLog;
use App\Models\RelayRule;
use App\Models\ServerMachine;
use App\Services\Machine\MachineExclusivityGuard;
use Illuminate\Support\Facades\DB;

/**
 * SB-RELAY-01: relay-machine lifecycle on the panel side.
 * Enable publishes the current ruleset; disable walks the design's close
 * path — DRAINING (empty config published, existing sessions get the
 * rules' drain window) and only then DISABLED, finished by the agent ACK
 * or by the reconcile timeout. Nothing here ever deletes rules.
 */
class RelayMachineService
{
    public function __construct(private RelayConfigService $config)
    {
    }

    public function enable(ServerMachine $machine, string $actorType = 'admin', ?int $actorId = null): ServerMachine
    {
        return DB::transaction(function () use ($machine, $actorType, $actorId) {
            $machine = ServerMachine::where('id', $machine->id)->lockForUpdate()->firstOrFail();
            try {
                MachineExclusivityGuard::assertNotFulfillmentMachine((int) $machine->id, 'relay enable');
            } catch (\InvalidArgumentException $e) {
                throw new RelayValidationException($e->getMessage());
            }
            if (!$machine->isRelayRole()) {
                throw new RelayValidationException(
                    'machine "' . $machine->name . '" is a landing machine (role=landing) and cannot run the relay; set its role to relay first (it must host no nodes)'
                );
            }
            $machine->forceFill([
                'relay_enabled' => true,
                'relay_status' => ServerMachine::RELAY_STATUS_ENABLED,
                'relay_status_changed_at' => now(),
                'relay_last_error' => null,
            ])->save();
            RelayAuditLog::record($machine->id, null, $actorType, $actorId, 'machine.enable', $machine->name);
            $this->config->publish($machine, $actorType, $actorId);
            return $machine->fresh();
        });
    }

    public function beginDrain(ServerMachine $machine, string $actorType = 'admin', ?int $actorId = null): ServerMachine
    {
        // F-P-29-05: drain is a state transition, not a blind write.
        // It runs in one transaction under the machine row lock, only
        // from ENABLED: a DISABLED machine cannot be forced back to
        // DRAINING, and a repeat call on an already-DRAINING machine
        // is idempotent — it must NOT refresh relay_status_changed_at,
        // because RelayReconcileService measures the forced-disable
        // timeout from that timestamp (refreshing it would postpone
        // the timeout forever). Machine write, rule flip and publish
        // are atomic: a crash mid-way leaves no half-drained state.
        return DB::transaction(function () use ($machine, $actorType, $actorId) {
            $machine = ServerMachine::where('id', $machine->id)->lockForUpdate()->firstOrFail();
            if ($machine->relay_status === ServerMachine::RELAY_STATUS_DRAINING) {
                return $machine->fresh();
            }
            if (!$machine->relay_enabled || $machine->relay_status !== ServerMachine::RELAY_STATUS_ENABLED) {
                throw new RelayValidationException(
                    'machine "' . $machine->name . '" cannot begin draining from status ' . $machine->relay_status
                    . ($machine->relay_enabled ? '' : ' (relay disabled)') . '; only an enabled machine can drain'
                );
            }
            $machine->forceFill([
                'relay_status' => ServerMachine::RELAY_STATUS_DRAINING,
                'relay_status_changed_at' => now(),
            ])->save();
            RelayRule::where('machine_id', $machine->id)->where('enabled', true)
                ->update(['status' => RelayRule::STATUS_DRAINING]);
            RelayAuditLog::record($machine->id, null, $actorType, $actorId, 'machine.drain_begin', $machine->name);
            // Publishing while DRAINING yields the empty ruleset: listeners stop
            // taking new traffic, sessions drain on the agent side.
            $this->config->publish($machine, $actorType, $actorId);
            return $machine->fresh();
        });
    }

    /** DRAINING -> DISABLED. Called by reconcile on ACK or drain timeout. */
    public function finishDisable(ServerMachine $machine, string $reason, string $actorType = 'system', ?int $actorId = null): ServerMachine
    {
        // F-P-29-06: only a DRAINING machine may finish disabling, and
        // the machine write + rule flip are one transaction under the
        // machine row lock — a concurrent enable() can no longer be
        // silently overwritten by a stale finishDisable, and a crash
        // between the two writes leaves no half-disabled state.
        return DB::transaction(function () use ($machine, $reason, $actorType, $actorId) {
            $machine = ServerMachine::where('id', $machine->id)->lockForUpdate()->firstOrFail();
            if ($machine->relay_status !== ServerMachine::RELAY_STATUS_DRAINING) {
                throw new RelayValidationException(
                    'machine "' . $machine->name . '" cannot finish disabling from status ' . $machine->relay_status
                    . '; only a draining machine can finish disabling'
                );
            }
            $machine->forceFill([
                'relay_enabled' => false,
                'relay_status' => ServerMachine::RELAY_STATUS_DISABLED,
                'relay_status_changed_at' => now(),
            ])->save();
            RelayRule::where('machine_id', $machine->id)
                ->whereIn('status', [RelayRule::STATUS_DRAINING, RelayRule::STATUS_APPLYING, RelayRule::STATUS_APPLIED])
                ->update(['status' => RelayRule::STATUS_DISABLED]);
            RelayAuditLog::record($machine->id, null, $actorType, $actorId, 'machine.disabled', $reason);
            return $machine->fresh();
        });
    }

    public function setTier(ServerMachine $machine, string $tier, ?int $rulesLimit, ?int $tcpLimit, ?int $udpLimit, string $actorType = 'admin', ?int $actorId = null): ServerMachine
    {
        if (!isset(ServerMachine::RELAY_TIERS[$tier])) {
            throw new RelayValidationException('unknown relay tier: ' . $tier);
        }
        // F-P-29-07: explicit limits are caps, not signed quantities —
        // a negative cap would make every capacity comparison in
        // RelayRuleService run against a negative ceiling. Null still
        // means "tier default" and is allowed.
        foreach (['rules' => $rulesLimit, 'tcp' => $tcpLimit, 'udp' => $udpLimit] as $label => $limit) {
            if ($limit !== null && $limit < 0) {
                throw new RelayValidationException('relay ' . $label . ' limit must not be negative');
            }
        }
        $machine->forceFill([
            'relay_tier' => $tier,
            'relay_rules_limit' => $rulesLimit,
            'relay_tcp_limit' => $tcpLimit,
            'relay_udp_limit' => $udpLimit,
        ])->save();
        RelayAuditLog::record($machine->id, null, $actorType, $actorId, 'machine.tier', $tier);
        return $machine->fresh();
    }
}

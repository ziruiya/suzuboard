<?php

namespace App\Services\Relay;

use App\Models\RelayAuditLog;
use App\Models\RelayConfigOutbox;
use App\Models\RelayRevocation;
use App\Models\RelayRule;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\ServerService;
use Illuminate\Support\Facades\DB;

/**
 * SB-RELAY-01 config channel relay.config.v1: Outbox + full pull +
 * persistent applied ACK. Every rule/machine change publishes a NEW full
 * config document under a higher version; rollback republishes an older
 * document's content under a fresh version (versions only ever move up).
 *
 * NODE-target rules follow their node's LANDING endpoint: the hosting
 * machine's public_address + the node's effective landing port
 * (direct_port ?? server_port), derived live at publish time. The node's
 * subscription host is an entry alias and is never used as a target. A
 * target node that was deleted, lost agent eligibility, or whose machine
 * has no public_address turns the rule BROKEN: it is excluded from the
 * document and never silently rebound to anything else.
 */
class RelayConfigService
{
    public const PROTOCOL = 'relay.config.v1';

    /**
     * TCP reachability prober for the rollback gate (B04): fn(string
     * $host, int $port, float $timeoutSeconds): bool. Null = not wired
     * (unit tests, agent channel) and the rollback gate is skipped; the
     * admin controller wires RelayTargetProbe::tcp() so production
     * rollbacks are always probed. Same injectable pattern as
     * MachineRoleService's address precheck.
     */
    public function __construct(private mixed $tcpProber = null)
    {
    }

    /**
     * Build the effective config document for a machine (no persistence).
     * Side effect: rules whose NODE target lost eligibility are marked
     * BROKEN and excluded.
     */
    public function buildDocument(ServerMachine $machine): array
    {
        $rules = [];
        if ($machine->isRelayRole() && $machine->relay_enabled && $machine->relay_status !== ServerMachine::RELAY_STATUS_DRAINING) {
            RelayRule::where('machine_id', $machine->id)
                ->where('enabled', true)
                ->orderBy('id')
                ->get()
                ->each(function (RelayRule $rule) use (&$rules, $machine) {
                    $entry = $this->ruleEntry($rule);
                    if ($entry === null) {
                        return; // BROKEN, excluded
                    }
                    $rules[] = $entry;
                });
        }

        return [
            'protocol' => self::PROTOCOL,
            'machine_id' => (int) $machine->id,
            'relay_enabled' => (bool) ($machine->isRelayRole() && $machine->relay_enabled)
                && $machine->relay_status !== ServerMachine::RELAY_STATUS_DRAINING,
            'machine_status' => $machine->relay_status,
            'generated_at' => now()->toIso8601String(),
            'rules' => $rules,
        ];
    }

    private function ruleEntry(RelayRule $rule): ?array
    {
        $host = $rule->target_host;
        $port = (int) $rule->target_port;
        if ($rule->target_type === RelayRule::TARGET_NODE) {
            $node = Server::find($rule->target_node_id);
            if (!$node || !ServerService::isRelayTargetEligible($node)) {
                if ($rule->status !== RelayRule::STATUS_BROKEN) {
                    $rule->forceFill([
                        'status' => RelayRule::STATUS_BROKEN,
                        'last_error' => $node ? 'target node lost agent eligibility' : 'target node deleted',
                    ])->save();
                    RelayAuditLog::record($rule->machine_id, $rule->id, 'system', null, 'rule.broken', $rule->rule_code);
                }
                return null;
            }
            // Follow the node's current LANDING endpoint (its machine's
            // public_address + effective landing port), never the node's
            // subscription host: that host is a client-facing entry alias.
            // A landing that cannot be derived (machine address cleared
            // after the rule was created) breaks the rule, same as a lost
            // eligibility — it is excluded and never silently rebound.
            [$endpoint, $endpointError] = RelayRuleService::nodeLandingEndpoint($node);
            if ($endpoint === null) {
                if ($rule->status !== RelayRule::STATUS_BROKEN) {
                    $rule->forceFill([
                        'status' => RelayRule::STATUS_BROKEN,
                        'last_error' => $endpointError,
                    ])->save();
                    RelayAuditLog::record($rule->machine_id, $rule->id, 'system', null, 'rule.broken', $rule->rule_code);
                }
                return null;
            }
            $host = $endpoint['host'];
            $port = $endpoint['port'];
            $hash = RelayRuleService::nodeContractHash($node);
            if ($rule->target_snapshot_host !== $host || (int) $rule->target_snapshot_port !== $port
                || $rule->target_contract_hash !== $hash) {
                $rule->forceFill([
                    'target_snapshot_host' => $host,
                    'target_snapshot_port' => $port,
                    'target_contract_hash' => $hash,
                ])->save();
            }
        }

        return [
            'rule_code' => $rule->rule_code,
            'name' => $rule->name,
            'transport' => $rule->transport,
            'listen_ip' => $rule->listen_ip,
            'listen_port' => (int) $rule->listen_port,
            'target_type' => $rule->target_type,
            'target_node_id' => $rule->target_node_id ? (int) $rule->target_node_id : null,
            'target_host' => $host,
            'target_port' => $port,
            'target_resolve_mode' => $rule->target_resolve_mode,
            'allowlist_cidrs' => $rule->allowlist_cidrs ?: [],
            'max_connections' => (int) $rule->max_connections,
            'udp_max_sessions' => (int) $rule->udp_max_sessions,
            'udp_idle_timeout_sec' => (int) $rule->udp_idle_timeout_sec,
            'drain_timeout_sec' => (int) $rule->drain_timeout_sec,
            'buffer_bytes' => (int) $rule->buffer_bytes,
            'rate_in_bps' => $rule->rate_in_bps !== null ? (int) $rule->rate_in_bps : null,
            'rate_out_bps' => $rule->rate_out_bps !== null ? (int) $rule->rate_out_bps : null,
            'burst_bytes' => $rule->burst_bytes !== null ? (int) $rule->burst_bytes : null,
        ];
    }

    /** Publish the current effective document as the next version. */
    public function publish(ServerMachine $machine, string $actorType = 'system', ?int $actorId = null): RelayConfigOutbox
    {
        return DB::transaction(function () use ($machine, $actorType, $actorId) {
            $machine = ServerMachine::where('id', $machine->id)->lockForUpdate()->first() ?? $machine;
            // R03: capture what the agent has confirmed it is serving
            // BEFORE buildDocument() rewrites statuses. Any of those
            // rules missing from the new document is a revocation the
            // agent has not confirmed yet — flag it pending until the
            // ACK of a document without it arrives (see handleAck()).
            $previouslyApplied = RelayRule::where('machine_id', $machine->id)
                ->where('status', RelayRule::STATUS_APPLIED)
                ->pluck('rule_code')->all();
            $document = $this->buildDocument($machine);
            $version = (int) $machine->relay_config_version + 1;
            $document['version'] = $version;
            $payload = json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $hash = hash('sha256', $payload);

            RelayConfigOutbox::where('machine_id', $machine->id)
                ->where('status', RelayConfigOutbox::STATUS_PENDING)
                ->update(['status' => RelayConfigOutbox::STATUS_SUPERSEDED]);

            $outbox = RelayConfigOutbox::create([
                'machine_id' => $machine->id,
                'version' => $version,
                'config_hash' => $hash,
                'payload' => $payload,
                'status' => RelayConfigOutbox::STATUS_PENDING,
                'created_by' => $actorId,
                'actor_type' => $actorType,
                'created_at' => now(),
            ]);

            $machine->forceFill([
                'relay_config_version' => $version,
                'relay_config_hash' => $hash,
            ])->save();

            $this->recordPublishEffects($machine, $document, $version, $hash, $previouslyApplied, $actorType, $actorId);
            RelayAuditLog::record($machine->id, null, $actorType, $actorId, 'config.publish', 'v' . $version . ' ' . $hash);
            return $outbox;
        });
    }

    /**
     * Shared publish bookkeeping (extracted for SB-ER-012 so rollback
     * runs the identical accounting as a normal publish): included
     * rules move to APPLYING under the new version, rules the agent
     * was serving that are absent from the document enter the
     * revocation-pending window, and obligations for rules that are
     * published again close. Must run inside the publish transaction,
     * after the outbox row and the machine version are written.
     *
     * @param array<int, string> $previouslyApplied rule codes whose
     *        rows were APPLIED before this publish (captured before
     *        any status rewrite).
     */
    private function recordPublishEffects(ServerMachine $machine, array $document, int $version, string $hash, array $previouslyApplied, string $actorType, ?int $actorId): void
    {
        $included = collect($document['rules'])->pluck('rule_code')->all();
        RelayRule::where('machine_id', $machine->id)->where('enabled', true)
            ->whereIn('rule_code', $included)
            ->where('status', '!=', RelayRule::STATUS_BROKEN)
            ->update([
                'status' => RelayRule::STATUS_APPLYING,
                'config_version' => $version,
                'config_hash' => $hash,
            ]);
        // R03 + B01: previously-serving rules excluded from this
        // document enter the revocation-pending window — the agent is
        // only known to have stopped serving them once it ACKs a
        // document without them. The revoked set is computed from the
        // DOCUMENTS, not only from rule-row statuses: the agent is
        // known to serve exactly the document it last ACKed as
        // applied (relay_applied_version), so any code in that
        // document but not in the new one is an unconfirmed
        // revocation — including rules whose row was flipped to
        // DISABLED before this publish ran (round 1's status-only
        // capture, kept below as a second net, missed those) and
        // rules whose row was deleted outright (no row remains to
        // carry a marker — the obligation table is the only record).
        $appliedDocCodes = [];
        if ((int) $machine->relay_applied_version > 0) {
            $appliedOutbox = RelayConfigOutbox::where('machine_id', $machine->id)
                ->where('version', (int) $machine->relay_applied_version)->first();
            if ($appliedOutbox) {
                $appliedDoc = json_decode($appliedOutbox->payload, true);
                $appliedDocCodes = collect($appliedDoc['rules'] ?? [])->pluck('rule_code')->all();
            }
        }
        $revoked = array_values(array_unique(array_merge(
            array_diff($previouslyApplied, $included),
            array_diff($appliedDocCodes, $included)
        )));
        foreach ($revoked as $code) {
            $rule = RelayRule::where('machine_id', $machine->id)->where('rule_code', $code)->first();
            $reason = match (true) {
                $rule === null => RelayRevocation::REASON_DELETED,
                $rule->status === RelayRule::STATUS_BROKEN => RelayRevocation::REASON_BROKEN,
                !$rule->enabled => RelayRevocation::REASON_DISABLED,
                default => RelayRevocation::REASON_EXCLUDED,
            };
            $wasOpen = RelayRevocation::openFor($machine->id, $code) !== null;
            RelayRevocation::record($machine->id, $code, $rule?->id, $reason, $version);
            if ($rule && $rule->revocation_pending_at === null) {
                $rule->forceFill(['revocation_pending_at' => now()])->save();
            }
            if (!$wasOpen) {
                RelayAuditLog::record($machine->id, $rule?->id, $actorType, $actorId, 'rule.revocation_pending', $code . ' excluded from v' . $version . ' (' . $reason . '); awaiting agent ack');
            }
        }
        // B01: a rule published again closes any open obligation for
        // it — the agent serving it is once more exactly what the
        // panel wants, so the revocation premise no longer exists.
        $republished = RelayRevocation::where('machine_id', $machine->id)
            ->whereNull('confirmed_at')
            ->whereIn('rule_code', $included)
            ->get();
        if ($republished->isNotEmpty()) {
            foreach ($republished as $obligation) {
                $obligation->forceFill([
                    'confirmed_at' => now(),
                    'confirmed_version' => $version,
                    'confirm_note' => 'rule published again in v' . $version,
                ])->save();
                RelayRule::where('machine_id', $machine->id)
                    ->where('rule_code', $obligation->rule_code)
                    ->whereNotNull('revocation_pending_at')
                    ->update(['revocation_pending_at' => null]);
            }
            RelayAuditLog::record($machine->id, null, $actorType, $actorId, 'rule.revocation_confirmed',
                'republished in v' . $version . ': ' . $republished->pluck('rule_code')->implode(','));
        }
    }

    /** Republish an older version's content under a new, higher version. */
    public function rollback(ServerMachine $machine, int $toVersion, string $actorType = 'admin', ?int $actorId = null): RelayConfigOutbox
    {
        $source = RelayConfigOutbox::where('machine_id', $machine->id)->where('version', $toVersion)->first();
        if (!$source) {
            throw new RelayValidationException('outbox version ' . $toVersion . ' not found for this machine');
        }
        // R12: a historical document is a snapshot, not a truth. Its
        // NODE targets were derived from the landing state of their
        // day — the node's machine address or landing port may have
        // moved since, and the node may have lost eligibility or been
        // deleted. Re-derive every NODE entry from CURRENT state and
        // refuse the rollback when a historical endpoint no longer
        // resolves: republishing it verbatim would resurrect a dead
        // endpoint (or a revoked rule) under a fresh version.
        $machine = $machine->fresh() ?? $machine;
        $document = $this->revalidateRollbackDocument($machine, json_decode($source->payload, true), (int) $source->version);
        // SB-ER-012: a rollback restores a historical RULESET, never a
        // historical machine state, and never resurrects a rule the
        // operator has since disabled. The old path republished the
        // stored document almost verbatim: its machine-level
        // relay_enabled/status came from the snapshot day, currently
        // disabled rules went back on the wire (and were then marked
        // APPLIED on ACK while their rows still said disabled), and
        // none of the normal publish bookkeeping (APPLYING flips,
        // revocation obligations for rules the rollback drops) ran.
        if (!$machine->relay_enabled
            || in_array($machine->relay_status, [ServerMachine::RELAY_STATUS_DRAINING, ServerMachine::RELAY_STATUS_DISABLED], true)) {
            throw new RelayValidationException(
                'rollback refused: machine relay is currently ' . ($machine->relay_enabled ? $machine->relay_status : 'DISABLED')
                . '; re-enable the machine first, then roll back'
            );
        }
        $droppedDisabled = [];
        $document['rules'] = array_values(array_filter(
            $document['rules'] ?? [],
            function (array $entry) use ($machine, &$droppedDisabled) {
                $code = $entry['rule_code'] ?? null;
                $rule = $code
                    ? RelayRule::where('machine_id', $machine->id)->where('rule_code', $code)->first()
                    : null;
                if ($rule && !$rule->enabled) {
                    $droppedDisabled[] = $code;
                    return false;
                }
                return true;
            }
        ));
        if ($droppedDisabled) {
            RelayAuditLog::record($machine->id, null, $actorType, $actorId, 'config.rollback_dropped_disabled',
                'from v' . $source->version . '; currently disabled, not restored: ' . implode(',', $droppedDisabled));
        }
        // Machine-level fields always describe the CURRENT machine,
        // derived exactly as buildDocument() derives them.
        $document['relay_enabled'] = (bool) ($machine->isRelayRole() && $machine->relay_enabled)
            && $machine->relay_status !== ServerMachine::RELAY_STATUS_DRAINING;
        $document['machine_status'] = $machine->relay_status;
        // B04: re-derivation proves an endpoint is well-formed, not that
        // it answers. When a prober is wired (the admin controller wires
        // the real TCP prober), every re-derived NODE target must accept
        // a TCP connection — the same all-targets standard as the
        // address-change precheck (B03), not a rollback-only mechanism —
        // or the rollback is refused before anything is published. The
        // validation runs outside the publish transaction so a refusal
        // leaves its audit row behind; the residual race (state moving
        // between validation and publish) is milliseconds wide, and the
        // publish-side BROKEN gates plus the reconcile loop still guard
        // the fleet afterwards.
        if ($this->tcpProber !== null) {
            $endpoints = [];
            foreach (($document['rules'] ?? []) as $entry) {
                if (($entry['target_type'] ?? null) === RelayRule::TARGET_NODE) {
                    $endpoints[] = [
                        'host' => (string) $entry['target_host'],
                        'port' => (int) $entry['target_port'],
                        'label' => ($entry['rule_code'] ?? '?') . ' -> ' . $entry['target_host'] . ':' . $entry['target_port'],
                    ];
                }
            }
            $failed = RelayTargetProbe::probeEndpoints($this->tcpProber, $endpoints);
            if ($failed) {
                $labels = collect($failed)->pluck('label')->all();
                RelayAuditLog::record($machine->id, null, $actorType, $actorId, 'config.rollback_precheck_failed',
                    'from v' . $source->version . '; TCP-unreachable: ' . implode(', ', $labels));
                throw new RelayValidationException(
                    'rollback refused: re-derived target(s) unreachable at TCP level: ' . implode(', ', $labels) . '; nothing was republished'
                );
            }
        }
        return DB::transaction(function () use ($machine, $source, $document, $actorType, $actorId) {
            $machine = ServerMachine::where('id', $machine->id)->lockForUpdate()->first() ?? $machine;
            // F-P-29-03: the enabled/status gate and the TCP probe ran
            // OUTSIDE this transaction (the probe must, so a refusal can
            // leave its audit row). Re-check the machine state gate
            // against the LOCKED row before writing: a machine drained
            // or disabled between the pre-check and here must not have
            // a rollback document published over its new state.
            if (!$machine->relay_enabled
                || in_array($machine->relay_status, [ServerMachine::RELAY_STATUS_DRAINING, ServerMachine::RELAY_STATUS_DISABLED], true)) {
                throw new RelayValidationException(
                    'rollback refused: machine relay state changed to ' . ($machine->relay_enabled ? $machine->relay_status : 'DISABLED')
                    . ' while the rollback was being validated; nothing was republished'
                );
            }
            // SB-ER-012: capture the serving set before the rollback
            // publish, then run the SAME bookkeeping as a normal
            // publish (recordPublishEffects): restored rules move to
            // APPLYING under the new version, and rules the agent was
            // serving that the rollback document omits enter the
            // revocation-pending window instead of vanishing silently.
            $previouslyApplied = RelayRule::where('machine_id', $machine->id)
                ->where('status', RelayRule::STATUS_APPLIED)
                ->pluck('rule_code')->all();
            $version = (int) $machine->relay_config_version + 1;
            $document['version'] = $version;
            $document['generated_at'] = now()->toIso8601String();
            $document['rolled_back_from'] = (int) $source->version;
            $payload = json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $hash = hash('sha256', $payload);

            RelayConfigOutbox::where('machine_id', $machine->id)
                ->where('status', RelayConfigOutbox::STATUS_PENDING)
                ->update(['status' => RelayConfigOutbox::STATUS_SUPERSEDED]);

            $outbox = RelayConfigOutbox::create([
                'machine_id' => $machine->id,
                'version' => $version,
                'config_hash' => $hash,
                'payload' => $payload,
                'status' => RelayConfigOutbox::STATUS_PENDING,
                'created_by' => $actorId,
                'actor_type' => $actorType,
                'created_at' => now(),
            ]);
            $machine->forceFill([
                'relay_config_version' => $version,
                'relay_config_hash' => $hash,
            ])->save();
            $this->recordPublishEffects($machine, $document, $version, $hash, $previouslyApplied, $actorType, $actorId);
            RelayAuditLog::record($machine->id, null, $actorType, $actorId, 'config.rollback', 'from v' . $source->version . ' republished as v' . $version);
            return $outbox;
        });
    }

    /**
     * R12 rollback gate: re-derive a historical document's NODE targets
     * from current state. Throws RelayValidationException — refusing the
     * rollback — when the machine is no longer a relay machine, when a
     * rule in the document no longer exists on this machine, or when a
     * NODE target's endpoint can no longer be derived (node deleted,
     * eligibility lost, landing address cleared). MANUAL entries pass
     * through untouched: their target is literal text the admin owns.
     */
    private function revalidateRollbackDocument(ServerMachine $machine, array $document, int $fromVersion): array
    {
        if (!$machine->isRelayRole()) {
            throw new RelayValidationException(
                'rollback refused: machine "' . $machine->name . '" is no longer a relay machine (role=' . $machine->role . ')'
            );
        }
        foreach (($document['rules'] ?? []) as $i => $entry) {
            $code = $entry['rule_code'] ?? null;
            $rule = $code
                ? RelayRule::where('machine_id', $machine->id)->where('rule_code', $code)->first()
                : null;
            if (!$rule) {
                throw new RelayValidationException(
                    'rollback refused: rule ' . ($code ?? '(unknown)') . ' from v' . $fromVersion . ' no longer exists on this machine; the historical ruleset cannot be restored as-is'
                );
            }
            if (($entry['target_type'] ?? null) !== RelayRule::TARGET_NODE) {
                continue;
            }
            $node = Server::find($entry['target_node_id'] ?? $rule->target_node_id);
            if (!$node || !ServerService::isRelayTargetEligible($node)) {
                throw new RelayValidationException(
                    'rollback refused: rule ' . $code . ' target node ' . ($entry['target_node_id'] ?? '?')
                    . ' is deleted or no longer agent-deliverable; the v' . $fromVersion . ' endpoint cannot be re-derived'
                );
            }
            [$endpoint, $endpointError] = RelayRuleService::nodeLandingEndpoint($node);
            if ($endpoint === null) {
                throw new RelayValidationException(
                    'rollback refused: rule ' . $code . ' landing endpoint cannot be re-derived (' . $endpointError . ')'
                );
            }
            $document['rules'][$i]['target_host'] = $endpoint['host'];
            $document['rules'][$i]['target_port'] = $endpoint['port'];
        }
        return $document;
    }

    /** Latest published document for the agent pull endpoint. */
    public function latestForAgent(ServerMachine $machine): ?array
    {
        $outbox = RelayConfigOutbox::where('machine_id', $machine->id)
            ->orderByDesc('version')->first();
        if (!$outbox) {
            return null;
        }
        return [
            'version' => (int) $outbox->version,
            'hash' => $outbox->config_hash,
            'config' => json_decode($outbox->payload, true),
        ];
    }

    /**
     * Agent ACK: the machine reports which version it applied (or failed).
     * Returns false when the ACK does not match any known version.
     */
    public function handleAck(ServerMachine $machine, int $version, ?string $hash, bool $applied, ?string $error = null): bool
    {
        $outbox = RelayConfigOutbox::where('machine_id', $machine->id)->where('version', $version)->first();
        if (!$outbox) {
            return false;
        }
        // F-P-29-01: the two failure branches below used to run OUTSIDE
        // the N01 monotonicity guard — no transaction, no machine row
        // lock, no version comparison — so a late failure ACK for an old
        // version overwrote relay_last_error and flipped that version's
        // rules to STATUS_UNKNOWN even after a newer version had been
        // applied, contradicting the stale-ack contract the applied
        // branch documents. Both failure branches now run in a
        // transaction under the machine row lock and apply the SAME
        // staleness rule as the applied branch (version < the locked
        // row's relay_applied_version): a stale failure ACK is
        // audit-recorded but moves nothing — not last-error, not rules.
        if ($hash !== null && $hash !== $outbox->config_hash) {
            return DB::transaction(function () use ($machine, $version) {
                $locked = ServerMachine::where('id', $machine->id)->lockForUpdate()->first() ?? $machine;
                $appliedVersion = (int) $locked->relay_applied_version;
                if ($version < $appliedVersion) {
                    RelayAuditLog::record($locked->id, null, 'agent', null, 'config.ack_hash_mismatch',
                        'v' . $version . ' (stale ack; applied stays v' . $appliedVersion . ')');
                    return false;
                }
                $locked->forceFill(['relay_last_error' => 'ack hash mismatch for v' . $version])->save();
                RelayAuditLog::record($locked->id, null, 'agent', null, 'config.ack_hash_mismatch', 'v' . $version);
                return false;
            });
        }
        if (!$applied) {
            return DB::transaction(function () use ($machine, $version, $error) {
                $locked = ServerMachine::where('id', $machine->id)->lockForUpdate()->first() ?? $machine;
                $appliedVersion = (int) $locked->relay_applied_version;
                if ($version < $appliedVersion) {
                    RelayAuditLog::record($locked->id, null, 'agent', null, 'config.ack_failed',
                        'v' . $version . ' (stale ack; applied stays v' . $appliedVersion . ') ' . ($error ?? ''));
                    return true;
                }
                $locked->forceFill(['relay_last_error' => $error ?? ('agent failed to apply v' . $version)])->save();
                RelayRule::where('machine_id', $locked->id)
                    ->where('config_version', $version)
                    ->update(['status' => RelayRule::STATUS_UNKNOWN, 'last_error' => $error ?? 'agent apply failed']);
                RelayAuditLog::record($locked->id, null, 'agent', null, 'config.ack_failed', 'v' . $version . ' ' . ($error ?? ''));
                return true;
            });
        }

        $document = json_decode($outbox->payload, true);
        $codes = collect($document['rules'] ?? [])->pluck('rule_code')->all();

        // N01 (GPT round 3): the machine's applied state is MONOTONIC.
        // Round 2 wrote relay_applied_version / relay_applied_hash from
        // whichever applied ACK arrived last, so a delayed ACK of an
        // older version rolled the panel's view of the agent backwards
        // (agent already on v20, a late v19 ACK rewrote applied to 19) —
        // and every consumer of that field (address-change convergence
        // in MachineRoleService, the reconcile loop) then reasoned from
        // a state the agent had already left. The applied-ACK
        // bookkeeping therefore runs in a transaction under the machine
        // row lock, comparing versions against the locked row: an ACK
        // older than the confirmed applied version is audit-recorded
        // but moves nothing — not the applied version/hash/time, not
        // the last-error field, not the rule statuses.
        //
        // Revocation confirmation below is deliberately NOT part of
        // that refusal: it is judged per rule against the document this
        // ACK actually carries, so a late ACK of an excluding document
        // still proves the agent stopped serving the rule. Refusing the
        // version rollback must not cancel a legitimate revocation
        // confirmation (N01 fix standard).
        DB::transaction(function () use ($machine, $version, $outbox, $codes) {
            $locked = ServerMachine::where('id', $machine->id)->lockForUpdate()->first() ?? $machine;
            $outbox->forceFill(['status' => RelayConfigOutbox::STATUS_ACKED])->save();
            $appliedVersion = (int) $locked->relay_applied_version;
            $stale = $version < $appliedVersion;
            if (!$stale) {
                $isLatest = $version === (int) $locked->relay_config_version;
                $locked->forceFill([
                    'relay_applied_version' => $version,
                    'relay_applied_hash' => $outbox->config_hash,
                    'relay_applied_at' => now(),
                    'relay_last_error' => null,
                ])->save();
                if ($isLatest) {
                    RelayRule::where('machine_id', $locked->id)->whereIn('rule_code', $codes)
                        ->update(['status' => RelayRule::STATUS_APPLIED]);
                    RelayRule::where('machine_id', $locked->id)->where('enabled', true)
                        ->whereNotIn('rule_code', $codes)
                        ->where('status', RelayRule::STATUS_APPLYING)
                        ->update(['status' => RelayRule::STATUS_NOT_APPLIED]);
                }
            }
            // B01: revocation confirmation is PER RULE, judged against
            // the document this ACK actually covers — never a blanket
            // clear. An obligation is confirmed only when the ACKed
            // applied document does not contain the rule AND the ACKed
            // version is at least the version that first excluded it.
            // An ACK whose document still contains the rule confirms
            // nothing about it; the obligation stays open for a later,
            // excluding ACK. This runs for every applied ACK, stale or
            // not: a late ACK of an excluding version is still the
            // agent's proof it stopped.
            $confirmed = [];
            RelayRevocation::where('machine_id', $locked->id)->whereNull('confirmed_at')->get()
                ->each(function (RelayRevocation $obligation) use ($codes, $version, &$confirmed) {
                    if (in_array($obligation->rule_code, $codes, true)) {
                        return;
                    }
                    if ((int) $obligation->since_version > 0 && $version < (int) $obligation->since_version) {
                        return;
                    }
                    $obligation->forceFill([
                        'confirmed_at' => now(),
                        'confirmed_version' => $version,
                        'confirm_note' => 'agent acked v' . $version . ' without the rule',
                    ])->save();
                    $confirmed[] = $obligation->rule_code;
                });
            if ($confirmed) {
                RelayRule::where('machine_id', $locked->id)->whereIn('rule_code', $confirmed)
                    ->whereNotNull('revocation_pending_at')
                    ->update(['revocation_pending_at' => null]);
                RelayAuditLog::record($locked->id, null, 'agent', null, 'rule.revocation_confirmed', 'v' . $version . ' acked; confirmed: ' . implode(',', $confirmed));
            }
            RelayAuditLog::record($locked->id, null, 'agent', null, 'config.ack',
                'v' . $version . ($stale ? ' (stale ack; applied stays v' . $appliedVersion . ')' : ''));
        });
        return true;
    }
}

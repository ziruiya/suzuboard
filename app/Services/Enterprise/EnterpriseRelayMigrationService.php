<?php

namespace App\Services\Enterprise;

use App\Models\EnterpriseEntryBinding;
use App\Models\EnterpriseInventoryKit;
use App\Models\EnterpriseInventoryNode;
use App\Models\EnterpriseInventoryRule;
use App\Models\EnterpriseKitContractSnapshot;
use App\Models\EnterpriseLegacyEntryRule;
use App\Models\EnterpriseMigrationStep;
use App\Models\EnterprisePurpose;
use App\Models\EnterpriseRecoveryAttempt;
use App\Models\Plan;
use App\Models\RelayRule;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use App\Models\Order;
use App\Services\Relay\RelayMachineService;
use App\Services\Relay\RelayRuleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * ENT-R2 executor: migrate the frozen enterprise kits 1-24 (48 nodes)
 * from the dead third-party entry (legacy provider) to our own SB-RELAY entries.
 *
 * GPT review ent-r2-review-20261129-r1 (NO-GO) rework M-01..M-08:
 *  - M-01 the migration set is a FIXED whitelist (kits 1-24) with a
 *    full eligibility audit before any write; the production CLI
 *    cannot widen it (tests inject a set at service level only).
 *  - M-02 phase order is enforced by service-level gates, not by the
 *    command: every phase validates the COMPLETE frozen set of the
 *    previous phase before writing anything. ACK additionally requires
 *    the machine's applied config version to cover each rule's config
 *    version (a rule is only "applied" when the agent confirmed the
 *    config document that contains it).
 *  - M-05 step ledger rows are append-only attempts: attempt 1 keeps
 *    the original old_value forever; retries add new attempt rows.
 *    The legacy ledger stores the complete original inventory row.
 *  - M-06 DNS writes are intent-ledgered before the API call; unknown
 *    or conflicting records are never overwritten or deleted; legacy
 *    CNAME deletion requires the frozen record identity (name + type
 *    + target + the record id frozen from the 2026-11-28 zone export).
 *  - M-07 verify() is the full acceptance truth table (frozen set,
 *    rules + applied versions, binding states, live DNS state,
 *    snapshots incl. SW1 fields, red-line fields, panel baselines).
 *
 * RECOVERY ORDER after the executor has written (M-08; schema rollback
 * is only valid BEFORE any executor write):
 *   1. DNS: delete the per-role A records (ids in the dns step rows),
 *      recreate the 24 legacy CNAMEs from the dns step old_values.
 *   2. Relay rules: delete the ENT-* rules via RelayRuleService
 *      (publishes a config without them); wait for agent ACK.
 *   3. Capacity: restore relay_rules_limit from the capacity step
 *      old_value via RelayMachineService::setTier.
 *   4. Database: undo data-level from the legacy ledger rows + step
 *      attempt-1 old_values (inventory rules, server host/port/
 *      protocol_settings/cert_config, node alias/port, minted
 *      snapshot versions, kit current_contract_version). A whole-DB
 *      restore from the pre-migration backup is allowed ONLY inside
 *      a maintenance window with protection for business data created
 *      after the migration (users/orders may have grown); when that
 *      protection cannot be guaranteed, data-level undo is the only
 *      permitted path (GPT R2 M-08-R1).
 *
 * RED LINES (ENT-R3's territory, never touched here): kit statuses,
 * quarantine_source registration, recovery episodes.
 */
class EnterpriseRelayMigrationService
{
    public const BATCH_DEFAULT = 'ent-r2-20261129';
    public const PORT_BASE = 21100; // kit k -> PORT_BASE + k (21101..21124)

    public const PRIMARY_MACHINE_ID = 22;   // LisaHost HK relay
    public const BACKUP_MACHINE_ID = 20;    // DMIT HK relay
    // Relay IPs are deployment-injected (config enterprise_relay, FIX2-F2).
    public static function primaryIp(): string
    {
        $ip = (string) (config('enterprise_relay.primary_ip') ?? '');
        if ($ip === '') {
            throw new RuntimeException('ENTERPRISE_RELAY_PRIMARY_IP is not configured; enterprise relay migration cannot run');
        }
        return $ip;
    }

    public static function backupIp(): string
    {
        $ip = (string) (config('enterprise_relay.backup_ip') ?? '');
        if ($ip === '') {
            throw new RuntimeException('ENTERPRISE_RELAY_BACKUP_IP is not configured; enterprise relay migration cannot run');
        }
        return $ip;
    }

    /** Frozen legacy CNAME name => record id map (deployment-injected). */
    public static function legacyRecordIds(): array
    {
        return (array) (config('enterprise_relay.legacy_record_ids') ?? []);
    }
    public const PRIMARY_RULE_LIMIT = 33;   // 9 existing + 24 ENT primaries
    public const BACKUP_RULE_LIMIT = 32;    // 8 existing + 24 ENT backups

    /**
     * Frozen legacy CNAME target (deployment-injected, DA-01): the real
     * shared entry hostname is operational data and must never be
     * hard-coded in the repository. Missing injection fails closed,
     * exactly like primaryIp()/backupIp() above.
     */
    public static function legacyCnameTarget(): string
    {
        $target = (string) (config('enterprise_relay.legacy_cname_target') ?? '');
        if ($target === '') {
            throw new RuntimeException('ENTERPRISE_RELAY_LEGACY_CNAME_TARGET is not configured; enterprise relay migration cannot run');
        }
        return $target;
    }


    /** Production panel baselines the migration must not move. */
    public const PROD_BASELINE = ['users' => 188, 'orders' => 385, 'servers' => 97, 'machines' => 13, 'plan6_hidden' => true];

    /**
     * R2-P3-064 F-P-20-10: the default verify baseline. The frozen
     * PROD_BASELINE counters are exact counts from migration day —
     * natural growth (new users/orders) would make a default verify
     * report phantom problems forever, so the default skips the
     * volatile counters (null = skip) and keeps only the plan-6
     * red line. Callers that need the frozen comparison pass
     * PROD_BASELINE explicitly.
     */
    public const VERIFY_DEFAULT_BASELINE = ['users' => null, 'orders' => null, 'servers' => null, 'machines' => null, 'plan6_hidden' => true];

    /** @var int[] kit ids this executor instance operates on */
    private array $kitIds;

    /** @var array<string, string> frozen legacy CNAME name => record id */
    private array $legacyRecordIds = [];

    public function __construct(
        private RelayMachineService $machines,
        private RelayRuleService $relayRules,
        private EnterpriseRelayDnsService $dns,
    ) {
        $this->kitIds = self::frozenKitIds();
        $this->legacyRecordIds = self::legacyRecordIds();
    }

    /** The frozen production migration set (M-01). */
    public static function frozenKitIds(): array
    {
        return range(1, 24);
    }

    /**
     * Test-only injection of a smaller migration set. The production
     * CLI exposes no equivalent option (M-01).
     */
    public function useKitSet(array $kitIds): self
    {
        $this->kitIds = array_values(array_map('intval', $kitIds));
        return $this;
    }

    public function kitIds(): array
    {
        return $this->kitIds;
    }

    /**
     * Test-only override of the frozen legacy record-id map. The
     * production path is fail-closed: a legacy name absent from the
     * map is REFUSED, never waved through (GPT R2 M-06-R1).
     */
    public function useLegacyRecordIds(array $map): self
    {
        $this->legacyRecordIds = $map;
        return $this;
    }

    /** @var null|\Closure(string): void */
    private ?\Closure $externalWriteGuard = null;

    /**
     * GPT R4 M-05-R3: the executor's mutual-exclusion owner (the CLI,
     * holding the MySQL named lock) installs a guard that is invoked
     * immediately before EVERY external write — relay rule creation,
     * Cloudflare record create/delete. A phase-boundary check alone
     * cannot prove the lock survived a whole phase: if the lock-holding
     * connection drops mid-phase, the named lock is released and a
     * second executor may start while the first (silently reconnected)
     * keeps writing. Re-verifying ownership at the last moment before
     * each write makes a lock-losing executor stop BEFORE its next
     * external side effect.
     */
    public function setExternalWriteGuard(callable $guard): self
    {
        $this->externalWriteGuard = \Closure::fromCallable($guard);
        return $this;
    }

    /**
     * F-P-20-02: fail-closed. The M-05-R3 lock-ownership re-verification
     * is part of the write itself, not an opt-in extra: when no guard
     * has been installed the external write is REFUSED instead of
     * silently proceeding unguarded. The guard can no longer be
     * uninstalled either — setExternalWriteGuard() takes a non-nullable
     * callable, so passing null is a TypeError, not a silent downgrade.
     * Any entry point that performs external writes must install the
     * guard first (the production CLI does, from its named lock).
     */
    private function guardExternalWrite(string $what): void
    {
        if ($this->externalWriteGuard === null) {
            throw new RuntimeException('external write guard is not installed; refusing external write without lock-ownership re-verification: ' . $what);
        }
        ($this->externalWriteGuard)($what);
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    /**
     * Append-only ledger (M-05): every call adds the next attempt row
     * for (batch, phase, subject); attempt 1's old_value is the
     * canonical pre-migration fact and is never overwritten.
     */
    private function step(string $batch, string $phase, string $subjectType, int $subjectId, ?array $old, ?array $new, string $result, ?string $detail = null, ?string $recovery = null, bool $dry = false): void
    {
        if ($dry) {
            return;
        }
        // R2-P3-064 F-P-20-05: a failed encode (e.g. invalid UTF-8 in a
        // protocol_settings blob) must abort loudly — writing the
        // false/empty value would silently destroy the original value
        // the data-level undo path depends on.
        $encode = static function (?array $value, string $field) use ($batch, $phase, $subjectType, $subjectId): ?string {
            if ($value === null) {
                return null;
            }
            $json = json_encode($value, JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                throw new RuntimeException("migration step {$field} is not JSON-encodable for {$batch}/{$phase}/{$subjectType}#{$subjectId}: " . json_last_error_msg());
            }
            return $json;
        };
        $oldJson = $encode($old, 'old_value');
        $newJson = $encode($new, 'new_value');
        // R2-P3-064 F-P-20-04: attempt_no is allocated inside a
        // transaction that locks the subject's existing ledger rows,
        // so two concurrent executors cannot read the same max and
        // mint duplicate attempt numbers for the append-only ledger.
        DB::transaction(function () use ($batch, $phase, $subjectType, $subjectId, $oldJson, $newJson, $result, $detail, $recovery) {
            $attempt = (int) EnterpriseMigrationStep::where('batch', $batch)
                ->where('phase', $phase)
                ->where('subject_type', $subjectType)
                ->where('subject_id', $subjectId)
                ->lockForUpdate()
                ->max('attempt_no') + 1;
            EnterpriseMigrationStep::create([
                'batch' => $batch,
                'phase' => $phase,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'attempt_no' => $attempt,
                'old_value' => $oldJson,
                'new_value' => $newJson,
                'result' => $result,
                'detail' => $detail,
                'recovery_action' => $recovery,
            ]);
        });
    }

    public static function ingressPort(int $kitId): int
    {
        return self::PORT_BASE + $kitId;
    }

    /** R2-P3-064 F-P-20-06: roles are a closed set — anything else is a caller bug, never "backup". */
    private static function assertKnownRole(string $role): void
    {
        if (!in_array($role, [EnterpriseInventoryNode::ROLE_PRIMARY, EnterpriseInventoryNode::ROLE_BACKUP], true)) {
            throw new RuntimeException("unknown relay role '{$role}'; refusing to fall back to the backup identity");
        }
    }

    /** ent-<region>-<purpose>-NNN.<zone> -> ...NNNa.<zone> (primary) / ...NNNb.<zone> (backup) */
    public static function roleAlias(string $baseAlias, string $suffix, string $role): string
    {
        self::assertKnownRole($role);
        $tail = '.' . $suffix;
        if (!str_ends_with($baseAlias, $tail)) {
            throw new RuntimeException("alias {$baseAlias} does not end with expected suffix {$suffix}");
        }
        $stem = substr($baseAlias, 0, -strlen($tail));
        return $stem . ($role === EnterpriseInventoryNode::ROLE_PRIMARY ? 'a' : 'b') . $tail;
    }

    public function machineIdForRole(string $role): int
    {
        self::assertKnownRole($role);
        return $role === EnterpriseInventoryNode::ROLE_PRIMARY ? self::PRIMARY_MACHINE_ID : self::BACKUP_MACHINE_ID;
    }

    public function ipForRole(string $role): string
    {
        self::assertKnownRole($role);
        return $role === EnterpriseInventoryNode::ROLE_PRIMARY ? self::primaryIp() : self::backupIp();
    }

    /**
     * M-01 frozen-set audit: every kit in the set must still be in the
     * exact frozen baseline state. Returns [kits, problems]; callers
     * must refuse to write when problems is non-empty.
     *
     * @return array{0: EnterpriseInventoryKit[], 1: string[]}
     */
    public function auditFrozenSet(): array
    {
        $kits = [];
        $problems = [];
        foreach ($this->kitIds as $kitId) {
            $kit = EnterpriseInventoryKit::find($kitId);
            if (!$kit) {
                $problems[] = "kit {$kitId}: missing";
                continue;
            }
            $kits[] = $kit;
            if ($kit->status !== EnterpriseInventoryKit::STATUS_QUARANTINED) {
                $problems[] = "kit {$kitId}: status {$kit->status} != QUARANTINED (frozen baseline)";
            }
            if ($kit->current_user_id !== null || $kit->current_order_id !== null || $kit->held_order_id !== null) {
                $problems[] = "kit {$kitId}: assigned or held (user/order not null)";
            }
            if ($kit->recovery_episode_id !== null) {
                $problems[] = "kit {$kitId}: recovery episode already open";
            }
            if (Schema::hasTable('suzu_enterprise_recovery_attempts')
                && EnterpriseRecoveryAttempt::where('kit_id', $kitId)->exists()) {
                $problems[] = "kit {$kitId}: recovery attempts already exist";
            }
            if ($kit->quarantine_source !== null) {
                $problems[] = "kit {$kitId}: quarantine_source no longer matches the frozen baseline (null)";
            }
            if (!$kit->purpose_id || !EnterprisePurpose::find($kit->purpose_id)) {
                $problems[] = "kit {$kitId}: purpose missing";
                continue;
            }
            // Exact role sets (GPT R2 M-01-R1): keyBy() would silently
            // overwrite duplicate roles, so count explicitly — each kit
            // must hold EXACTLY one primary and one backup node/rule.
            $nodesByRole = EnterpriseInventoryNode::where('kit_id', $kitId)->get()->groupBy('node_role');
            $rulesByRole = EnterpriseInventoryRule::where('kit_id', $kitId)->whereNotNull('node_role')->get()->groupBy('node_role');
            foreach ($nodesByRole as $role => $rows) {
                if (!in_array($role, [EnterpriseInventoryNode::ROLE_PRIMARY, EnterpriseInventoryNode::ROLE_BACKUP], true) || $rows->count() !== 1) {
                    $problems[] = "kit {$kitId}: node role set is not exactly one primary + one backup (role {$role} x{$rows->count()})";
                }
            }
            foreach ($rulesByRole as $role => $rows) {
                if (!in_array($role, [EnterpriseInventoryNode::ROLE_PRIMARY, EnterpriseInventoryNode::ROLE_BACKUP], true) || $rows->count() !== 1) {
                    $problems[] = "kit {$kitId}: rule role set is not exactly one primary + one backup (role {$role} x{$rows->count()})";
                }
            }
            $nodes = $nodesByRole->map->first();
            $rules = $rulesByRole->map->first();
            foreach ([EnterpriseInventoryNode::ROLE_PRIMARY, EnterpriseInventoryNode::ROLE_BACKUP] as $role) {
                $node = $nodes->get($role);
                $rule = $rules->get($role);
                if (!$node || !$node->server_id) {
                    $problems[] = "kit {$kitId} {$role}: node or server missing";
                    continue;
                }
                if (!$rule) {
                    $problems[] = "kit {$kitId} {$role}: inventory rule missing";
                    continue;
                }
                $server = Server::find($node->server_id);
                if (!$server) {
                    $problems[] = "kit {$kitId} {$role}: server {$node->server_id} missing";
                    continue;
                }
                // Role consistency: the rule of this role must target
                // exactly this role's node endpoint. Once a binding
                // exists for the kit the binding identity is the guard
                // (the server host legitimately changes at sync time).
                $binding = EnterpriseEntryBinding::where('kit_id', $kitId)->where('node_role', $role)->first();
                if ($binding) {
                    if ((int) $binding->inventory_rule_id !== (int) $rule->id || (int) $binding->inventory_node_id !== (int) $node->id) {
                        $problems[] = "kit {$kitId} {$role}: binding identity no longer matches node/rule";
                    }
                } else {
                    $machine = $server->machine_id ? ServerMachine::find($server->machine_id) : null;
                    $expectIp = $machine?->public_address ?: $server->host;
                    $expectPort = (int) ($server->direct_port ?? $server->server_port);
                    if ((string) $rule->target_ip !== (string) $expectIp || (int) $rule->target_port !== $expectPort) {
                        $problems[] = "kit {$kitId} {$role}: rule target {$rule->target_ip}:{$rule->target_port} != node endpoint {$expectIp}:{$expectPort} (role mixup?)";
                    }
                }
                if (!$node->dns_alias) {
                    $problems[] = "kit {$kitId} {$role}: node dns_alias empty";
                }
            }
        }
        return [$kits, $problems];
    }

    /**
     * Deterministic binding derivation from the frozen kits (used by
     * the bindings phase and by dry-run planning of later phases).
     *
     * @return array<int, array<string, mixed>> descriptors keyed by "kitId:role"
     */
    public function deriveBindings(array $kits): array
    {
        $out = [];
        foreach ($kits as $kit) {
            $purpose = EnterprisePurpose::find($kit->purpose_id);
            // R2-P3-064 F-P-20-07: fail closed — a missing purpose /
            // node / rule must stop derivation, not mint a descriptor
            // with null/0 identities that looks legitimate downstream.
            if (!$purpose) {
                throw new RuntimeException("deriveBindings: kit {$kit->id} has no purpose (purpose_id {$kit->purpose_id}); refusing to derive bindings");
            }
            $suffix = (string) $purpose->dns_alias_suffix;
            foreach ([EnterpriseInventoryNode::ROLE_PRIMARY, EnterpriseInventoryNode::ROLE_BACKUP] as $role) {
                $node = EnterpriseInventoryNode::where('kit_id', $kit->id)->where('node_role', $role)->first();
                $rule = EnterpriseInventoryRule::where('kit_id', $kit->id)->where('node_role', $role)->first();
                if (!$node || !$rule) {
                    throw new RuntimeException("deriveBindings: kit {$kit->id} {$role} is missing its inventory " . (!$node ? 'node' : 'rule') . '; refusing to derive bindings');
                }
                $existing = EnterpriseEntryBinding::where('kit_id', $kit->id)->where('node_role', $role)->first();
                // The base alias freezes with the binding: after sync
                // the node's dns_alias IS the role alias, so deriving
                // from it again would stack letters (001a -> 001aa).
                $baseAlias = $existing?->legacy_dns_alias ?: (string) $node->dns_alias;
                $out[$kit->id . ':' . $role] = [
                    'kit_id' => (int) $kit->id,
                    'node_role' => $role,
                    'inventory_node_id' => (int) $node->id,
                    'inventory_rule_id' => (int) $rule->id,
                    'server_id' => (int) $node->server_id,
                    'relay_machine_id' => $this->machineIdForRole($role),
                    'ingress_port' => self::ingressPort((int) $kit->id),
                    'dns_alias' => self::roleAlias($baseAlias, $suffix, $role),
                    'legacy_dns_alias' => $baseAlias,
                ];
            }
        }
        return $out;
    }

    /** Bindings belonging to the frozen set only (M-01: later phases never read the whole table). */
    private function scopedBindings()
    {
        return EnterpriseEntryBinding::whereIn('kit_id', $this->kitIds)
            ->orderBy('kit_id')->orderBy('node_role')->get();
    }

    private function expectedBindingCount(): int
    {
        return count($this->kitIds) * 2;
    }

    /**
     * GPT R2 M-01-R1: EVERY real write phase re-verifies the frozen
     * set before writing — red-line fields, exact role sets and (once
     * bindings exist) binding identity against the frozen derivation.
     * A kit whose protected fields changed after the bindings phase
     * (source registered, episode opened, assignment, drift) stops
     * the whole run at the next phase boundary. Production execution
     * additionally runs inside a maintenance window in which this
     * executor is the only writer of the frozen set.
     */
    private function guardWritePhase(bool $bindingsRequired): void
    {
        [$kits, $problems] = $this->auditFrozenSet();
        if ($problems !== []) {
            throw new RuntimeException('frozen set guard failed; nothing written: ' . implode('; ', $problems));
        }
        $bindings = $this->scopedBindings();
        if ($bindingsRequired && $bindings->count() !== $this->expectedBindingCount()) {
            throw new RuntimeException('frozen set guard: bindings incomplete (' . $bindings->count() . '/' . $this->expectedBindingCount() . ')');
        }
        if ($bindings->isNotEmpty()) {
            $byKit = $bindings->groupBy('kit_id');
            foreach ($this->kitIds as $kitId) {
                $roles = ($byKit->get($kitId) ?? collect())->pluck('node_role')->sort()->values()->all();
                if ($roles !== [EnterpriseInventoryNode::ROLE_BACKUP, EnterpriseInventoryNode::ROLE_PRIMARY]) {
                    throw new RuntimeException("frozen set guard: kit {$kitId} binding role set is not exactly primary+backup");
                }
            }
            $descriptors = $this->deriveBindings($kits);
            foreach ($bindings as $binding) {
                $d = $descriptors[$binding->kit_id . ':' . $binding->node_role] ?? null;
                if (!$d) {
                    throw new RuntimeException("frozen set guard: binding {$binding->id} has no frozen derivation");
                }
                foreach (['inventory_node_id', 'inventory_rule_id', 'server_id', 'relay_machine_id', 'ingress_port', 'dns_alias', 'legacy_dns_alias'] as $field) {
                    if ((string) $binding->{$field} !== (string) $d[$field]) {
                        throw new RuntimeException("frozen set guard: binding {$binding->id} field {$field} drifted from the frozen derivation");
                    }
                }
            }
        }
    }

    // ------------------------------------------------------------------
    // phase: capacity
    // ------------------------------------------------------------------

    public function phaseCapacity(string $batch, bool $dry = false): array
    {
        if (!$dry) {
            $this->guardWritePhase(false);
        }
        $plan = [
            self::PRIMARY_MACHINE_ID => self::PRIMARY_RULE_LIMIT,
            self::BACKUP_MACHINE_ID => self::BACKUP_RULE_LIMIT,
        ];
        $summary = [];
        foreach ($plan as $machineId => $target) {
            $machine = ServerMachine::find($machineId);
            if (!$machine) {
                throw new RuntimeException("relay machine {$machineId} not found");
            }
            $old = [
                'relay_tier' => $machine->relay_tier,
                'relay_rules_limit' => $machine->relay_rules_limit,
                'effective_rules_limit' => $machine->relayRulesLimit(),
            ];
            if ($machine->relayRulesLimit() >= $target) {
                $this->step($batch, 'capacity', 'server_machine', $machineId, $old, $old, EnterpriseMigrationStep::RESULT_SKIPPED, 'effective limit already >= frozen target', null, $dry);
                $summary[$machineId] = 'skipped';
                continue;
            }
            if (!$dry) {
                // R2-P3-064 F-P-20-03: setTier publishes relay config —
                // it is an external write and takes the same
                // lock-ownership re-verification as rules/DNS writes.
                $this->guardExternalWrite('relay machine tier/capacity write for machine ' . $machineId);
                $this->machines->setTier(
                    $machine,
                    (string) $machine->relay_tier,
                    $target,
                    $machine->relay_tcp_limit,
                    $machine->relay_udp_limit,
                    'system',
                    null
                );
                // R2-P3-064 F-P-20-08: read the machine back — the
                // ledger must record the limit that actually took
                // effect, not the requested target.
                $fresh = ServerMachine::find($machineId);
                $effective = $fresh ? $fresh->relayRulesLimit() : null;
                if ($effective === null || $effective < $target) {
                    $this->step($batch, 'capacity', 'server_machine', $machineId, $old,
                        ['relay_tier' => $machine->relay_tier, 'relay_rules_limit' => $fresh?->relay_rules_limit, 'effective_rules_limit' => $effective],
                        EnterpriseMigrationStep::RESULT_FAILED,
                        "capacity write did not take effect: effective limit {$effective} < frozen target {$target} after setTier",
                        'restore relay_rules_limit to ' . var_export($old['relay_rules_limit'], true) . ' via RelayMachineService::setTier', $dry);
                    throw new RuntimeException("capacity write for machine {$machineId} did not take effect: effective limit {$effective} < target {$target}");
                }
                $machine = $fresh;
            }
            $new = ['relay_tier' => $machine->relay_tier, 'relay_rules_limit' => $target, 'effective_rules_limit' => $dry ? $target : $machine->relayRulesLimit()];
            $this->step($batch, 'capacity', 'server_machine', $machineId, $old, $new, EnterpriseMigrationStep::RESULT_OK,
                'E-01 capacity provisioning: rules-limit override raised to the frozen post-migration count; tier class and tcp/udp limits unchanged',
                'restore relay_rules_limit to ' . var_export($old['relay_rules_limit'], true) . ' via RelayMachineService::setTier', $dry);
            $summary[$machineId] = $dry ? 'planned' : 'ok';
        }
        return $summary;
    }

    // ------------------------------------------------------------------
    // phase: bindings
    // ------------------------------------------------------------------

    public function phaseBindings(string $batch, bool $dry = false): array
    {
        [$kits, $problems] = $this->auditFrozenSet();
        if ($problems !== []) {
            throw new RuntimeException('frozen set audit failed; nothing written: ' . implode('; ', $problems));
        }
        $descriptors = $this->deriveBindings($kits);
        $created = 0;
        $verified = 0;
        foreach ($descriptors as $d) {
            $existing = EnterpriseEntryBinding::where('kit_id', $d['kit_id'])->where('node_role', $d['node_role'])->first();
            if ($existing) {
                // M-05: an existing binding is only VERIFIED against the
                // frozen derivation, never silently re-frozen onto
                // changed objects.
                foreach (['inventory_node_id', 'inventory_rule_id', 'server_id', 'relay_machine_id', 'ingress_port', 'dns_alias', 'legacy_dns_alias'] as $field) {
                    if ((string) $existing->{$field} !== (string) $d[$field]) {
                        throw new RuntimeException("binding kit {$d['kit_id']} {$d['node_role']}: frozen field {$field} drifted ({$existing->{$field}} != {$d[$field]}); refusing to re-freeze");
                    }
                }
                $verified++;
                continue;
            }
            if (!$dry) {
                EnterpriseEntryBinding::create($d);
                $node = EnterpriseInventoryNode::find($d['inventory_node_id']);
                $this->step($batch, 'bindings', 'inventory_node', $node->id,
                    null, $d, EnterpriseMigrationStep::RESULT_OK,
                    'binding frozen: kit ' . $d['kit_id'] . ' ' . $d['node_role'], 'delete the binding row to unfreeze', $dry);
            }
            $created++;
        }
        return ['kits' => count($kits), 'created' => $created, 'verified' => $verified, 'dry' => $dry];
    }

    // ------------------------------------------------------------------
    // phase: rules
    // ------------------------------------------------------------------

    public function ruleName(EnterpriseInventoryKit $kit, string $role): string
    {
        $purpose = EnterprisePurpose::find($kit->purpose_id);
        $code = strtoupper(str_replace('_', '-', (string) $purpose->code));
        return 'ENT-' . $code . '-K' . $kit->id . '-' . ($role === EnterpriseInventoryNode::ROLE_PRIMARY ? 'P' : 'B');
    }

    public function phaseRules(string $batch, bool $dry = false): array
    {
        if ($dry) {
            [$kits, $problems] = $this->auditFrozenSet();
            if ($problems !== []) {
                throw new RuntimeException('frozen set audit failed: ' . implode('; ', $problems));
            }
            return ['planned' => $this->expectedBindingCount(), 'dry' => true];
        }
        // M-02 gate + M-01-R1 guard: complete frozen binding set,
        // red lines and binding identity re-verified before any write.
        $this->guardWritePhase(true);
        $bindings = $this->scopedBindings();
        $summary = ['created' => 0, 'adopted' => 0, 'existing' => 0];
        foreach ($bindings as $binding) {
            if ($binding->relay_rule_id) {
                $summary['existing']++;
                continue;
            }
            $machine = ServerMachine::find($binding->relay_machine_id);
            $kit = EnterpriseInventoryKit::find($binding->kit_id);
            $invRule = EnterpriseInventoryRule::find($binding->inventory_rule_id);
            // Adopt a rule left by an interrupted run ONLY when its full
            // identity matches the frozen expectation (M-05) — never on
            // a partial target match.
            // R2-P3-064 F-P-20-09: examine EVERY candidate on this
            // machine+port+target, not an arbitrary first() — a
            // non-matching first row must not mask the true orphan,
            // and multiple full matches are ambiguous, never a coin
            // flip.
            $candidates = RelayRule::where('machine_id', $machine->id)
                ->where('listen_port', $binding->ingress_port)
                ->where('target_type', RelayRule::TARGET_NODE)
                ->where('target_node_id', $binding->server_id)
                ->orderBy('id')
                ->get();
            $matches = $candidates->filter(fn($candidate) => $candidate->name === $this->ruleName($kit, $binding->node_role)
                && (string) $candidate->listen_ip === '0.0.0.0'
                && (string) $candidate->transport === 'tcp'
                && (string) $candidate->target_host === (string) $invRule->target_ip
                && (int) $candidate->target_port === (int) $invRule->target_port)->values();
            if ($matches->count() > 1) {
                throw new RuntimeException("binding {$binding->id}: {$matches->count()} rules on machine {$machine->id} port {$binding->ingress_port} fully match the frozen expectation; refusing to adopt an arbitrary one");
            }
            $orphan = $matches->first();
            if (!$orphan && $candidates->isNotEmpty()) {
                throw new RuntimeException("binding {$binding->id}: a rule occupies machine {$machine->id} port {$binding->ingress_port} but its identity does not match the frozen expectation; refusing to adopt");
            }
            if ($orphan) {
                $binding->forceFill(['relay_rule_id' => $orphan->id, 'status' => EnterpriseEntryBinding::STATUS_RULE_CREATED])->save();
                $this->step($batch, 'rules', 'entry_binding', $binding->id, null,
                    ['relay_rule_id' => $orphan->id, 'rule_code' => $orphan->rule_code], EnterpriseMigrationStep::RESULT_OK,
                    'adopted identity-verified rule created by an interrupted run', 'delete relay rule ' . $orphan->rule_code . ' via RelayRuleService');
                $summary['adopted']++;
                continue;
            }
            $data = [
                'name' => $this->ruleName($kit, $binding->node_role),
                'transport' => 'tcp',
                'listen_ip' => '0.0.0.0',
                'listen_port' => $binding->ingress_port,
                'target_type' => RelayRule::TARGET_NODE,
                'target_node_id' => $binding->server_id,
            ];
            // M-05-R3: lock ownership re-verified immediately before
            // the external write, not only at the phase boundary.
            $this->guardExternalWrite('relay rule create for binding ' . $binding->id);
            try {
                $rule = $this->relayRules->create($machine, $data, 'system', null);
            } catch (\Throwable $e) {
                $this->step($batch, 'rules', 'entry_binding', $binding->id, null, $data, EnterpriseMigrationStep::RESULT_FAILED,
                    $e->getMessage(), 'fix the cause, then re-run the rules phase (re-entrant)');
                $binding->forceFill(['status' => EnterpriseEntryBinding::STATUS_FAILED, 'last_error' => $e->getMessage()])->save();
                throw new RuntimeException("rule creation failed for binding {$binding->id} (kit {$binding->kit_id} {$binding->node_role}): " . $e->getMessage(), 0, $e);
            }
            $binding->forceFill(['relay_rule_id' => $rule->id, 'status' => EnterpriseEntryBinding::STATUS_RULE_CREATED])->save();
            $this->step($batch, 'rules', 'entry_binding', $binding->id, null,
                ['relay_rule_id' => $rule->id, 'rule_code' => $rule->rule_code, 'target_host' => $rule->target_host, 'target_port' => $rule->target_port],
                EnterpriseMigrationStep::RESULT_OK, 'SB-RELAY NODE rule created', 'delete relay rule ' . $rule->rule_code . ' via RelayRuleService');
            $summary['created']++;
        }
        return $summary;
    }

    // ------------------------------------------------------------------
    // phase: ack
    // ------------------------------------------------------------------

    /**
     * ACK truth for one binding (M-02): the rule must be APPLIED, its
     * target must still be the inventory target, and the machine's
     * applied config version must cover the config version that
     * published the rule — a stale APPLIED flag from an older document
     * does not count.
     *
     * @return array{state: string, detail: string}
     */
    public function ruleAckState(EnterpriseEntryBinding $binding): array
    {
        $rule = $binding->relay_rule_id ? RelayRule::find($binding->relay_rule_id) : null;
        if (!$rule) {
            return ['state' => 'broken', 'detail' => 'rule missing'];
        }
        // Full frozen identity (GPT R2 M-02-R1): every field of the
        // frozen rule shape must match; a missing inventory rule is a
        // failure, never a skipped check.
        $invRule = EnterpriseInventoryRule::find($binding->inventory_rule_id);
        if (!$invRule) {
            return ['state' => 'broken', 'detail' => 'inventory rule missing'];
        }
        if ((int) $rule->machine_id !== (int) $binding->relay_machine_id
            || (int) $rule->listen_port !== (int) $binding->ingress_port
            || (int) $rule->target_node_id !== (int) $binding->server_id
            || (string) $rule->target_type !== RelayRule::TARGET_NODE
            || (string) $rule->transport !== 'tcp'
            || (string) $rule->listen_ip !== '0.0.0.0') {
            return ['state' => 'broken', 'detail' => 'rule identity drifted from binding'];
        }
        if ((string) $rule->target_host !== (string) $invRule->target_ip || (int) $rule->target_port !== (int) $invRule->target_port) {
            return ['state' => 'broken', 'detail' => 'rule target != inventory target'];
        }
        if (in_array($rule->status, [RelayRule::STATUS_BROKEN, RelayRule::STATUS_CONFLICT], true)) {
            return ['state' => 'broken', 'detail' => 'rule ' . $rule->status];
        }
        if ($rule->status !== RelayRule::STATUS_APPLIED) {
            return ['state' => 'pending', 'detail' => 'rule ' . $rule->status];
        }
        $machine = ServerMachine::find($binding->relay_machine_id);
        if ((int) $rule->config_version <= 0 || !$machine || (int) $machine->relay_applied_version < (int) $rule->config_version) {
            return ['state' => 'pending', 'detail' => 'applied version does not cover rule config version ' . $rule->config_version];
        }
        return ['state' => 'ok', 'detail' => 'applied at config v' . $rule->config_version];
    }

    public function phaseAck(string $batch, int $timeoutSec = 600, int $pollSec = 10, bool $dry = false): array
    {
        if ($dry) {
            return ['dry' => true, 'awaiting' => $this->expectedBindingCount()];
        }
        // M-02 gate: the FULL frozen set must carry rules before waiting.
        $this->guardWritePhase(true);
        $bindings = $this->scopedBindings();
        if ($bindings->count() !== $this->expectedBindingCount()) {
            throw new RuntimeException('ack gate: frozen bindings incomplete (' . $bindings->count() . '/' . $this->expectedBindingCount() . ')');
        }
        $missing = $bindings->filter(fn($b) => !$b->relay_rule_id);
        if ($missing->isNotEmpty()) {
            throw new RuntimeException('ack gate: ' . $missing->count() . ' bindings have no relay rule; run the rules phase first (bindings ' . $missing->pluck('id')->implode(',') . ')');
        }
        $deadline = time() + max(0, $timeoutSec);
        while (true) {
            $pending = [];
            $broken = [];
            foreach ($bindings as $binding) {
                $state = $this->ruleAckState($binding);
                if ($state['state'] === 'broken') {
                    $broken[] = $binding->id . ':' . $state['detail'];
                } elseif ($state['state'] !== 'ok') {
                    $pending[] = $binding->id . ':' . $state['detail'];
                }
            }
            if ($broken !== []) {
                $this->step($batch, 'ack', 'entry_binding', 0, null, ['broken' => $broken], EnterpriseMigrationStep::RESULT_FAILED,
                    'relay agent reported a terminal rule state', 'inspect the rule/agent, fix, then re-run ack');
                throw new RuntimeException('relay rules in terminal state: ' . implode(', ', $broken));
            }
            if ($pending === []) {
                foreach ($bindings as $binding) {
                    if ($binding->status === EnterpriseEntryBinding::STATUS_RULE_CREATED) {
                        $binding->forceFill(['status' => EnterpriseEntryBinding::STATUS_APPLIED])->save();
                    }
                }
                $this->step($batch, 'ack', 'entry_binding', 0, null, ['applied' => $bindings->count()], EnterpriseMigrationStep::RESULT_OK,
                    'all relay rules APPLIED with applied config versions covering their publish versions', null);
                return ['applied' => $bindings->count()];
            }
            if (time() >= $deadline) {
                $this->step($batch, 'ack', 'entry_binding', 0, null, ['pending' => $pending], EnterpriseMigrationStep::RESULT_FAILED,
                    'ACK wait timed out', 'check relay agents (config sync), then re-run ack');
                throw new RuntimeException('ACK wait timed out; still pending: ' . implode(', ', $pending));
            }
            sleep(max(1, $pollSec));
        }
    }

    // ------------------------------------------------------------------
    // phase: sync (legacy void + inventory/server/node re-pointing)
    // ------------------------------------------------------------------

    public function phaseSync(string $batch, bool $dry = false): array
    {
        if ($dry) {
            [$kits, $problems] = $this->auditFrozenSet();
            if ($problems !== []) {
                throw new RuntimeException('frozen set audit failed: ' . implode('; ', $problems));
            }
            $descriptors = $this->deriveBindings($kits);
            return ['planned' => count($descriptors), 'dry' => true, 'note' => 'APPLIED gate is enforced on the real run'];
        }
        $this->guardWritePhase(true);
        $bindings = $this->scopedBindings();
        // M-02 gate + GPT R2 M-02-R1: validate ALL bindings' ACK truth
        // BEFORE any write — including already-synced ones (a rule that
        // went BROKEN after its sync must still surface here, never be
        // skipped by its status). One bad rule blocks the whole phase
        // instead of leaving 47 bindings half-synced.
        $problems = [];
        foreach ($bindings as $binding) {
            $state = $this->ruleAckState($binding);
            if ($state['state'] !== 'ok') {
                $problems[] = "binding {$binding->id}: {$state['detail']}";
            }
        }
        if ($problems !== []) {
            throw new RuntimeException('sync gate: not all relay rules are ACK-confirmed; nothing written: ' . implode('; ', $problems));
        }
        $summary = ['synced' => 0];
        foreach ($bindings as $binding) {
            if (in_array($binding->status, [EnterpriseEntryBinding::STATUS_SYNCED, EnterpriseEntryBinding::STATUS_SNAPSHOT_DONE, EnterpriseEntryBinding::STATUS_COMPLETE], true)) {
                continue;
            }
            $relayRule = RelayRule::find($binding->relay_rule_id);
            $invRule = EnterpriseInventoryRule::find($binding->inventory_rule_id);
            $node = EnterpriseInventoryNode::find($binding->inventory_node_id);
            $server = Server::find($binding->server_id);
            $kit = EnterpriseInventoryKit::find($binding->kit_id);
            $purpose = EnterprisePurpose::find($kit->purpose_id);
            // GPT R2 M-05-R1: the ledger must carry the COMPLETE server
            // configuration the sync touches — for SW1 that includes
            // protocol_settings and cert_config, not only host/port —
            // or the promised data-level undo cannot be executed.
            $old = [
                'inventory_rule' => $invRule->only(['provider', 'public_entry_port', 'provider_rule_ref', 'relay_rule_id', 'target_ip', 'target_port']),
                'server' => [
                    'host' => $server->host, 'port' => $server->port,
                    'protocol_settings' => $server->protocol_settings,
                    'cert_config' => $server->cert_config,
                ],
                'node' => ['dns_alias' => $node->dns_alias, 'port' => $node->port],
            ];
            $new = [
                'inventory_rule' => [
                    'provider' => EnterprisePurpose::PROVIDER_RELAY,
                    'public_entry_port' => $binding->ingress_port,
                    'provider_rule_ref' => $relayRule->rule_code,
                    'relay_rule_id' => $relayRule->id,
                    'target_ip' => $invRule->target_ip,
                    'target_port' => $invRule->target_port,
                ],
                'server' => ['host' => $binding->dns_alias, 'port' => (string) $binding->ingress_port],
                'node' => ['dns_alias' => $binding->dns_alias, 'port' => $binding->ingress_port],
            ];
            DB::transaction(function () use ($batch, $binding, $invRule, $node, $server, $purpose, $old, $new) {
                // 1. Legacy copy BEFORE overwriting: typed columns PLUS
                // the complete original row + its original status (M-05).
                EnterpriseLegacyEntryRule::firstOrCreate(
                    ['inventory_rule_id' => $invRule->id],
                    [
                        'kit_id' => $invRule->kit_id,
                        'node_role' => $invRule->node_role,
                        'purpose_id' => $invRule->purpose_id,
                        'provider' => $invRule->provider,
                        'public_entry_port' => $invRule->public_entry_port,
                        'target_ip' => $invRule->target_ip,
                        'target_port' => $invRule->target_port,
                        'provider_rule_ref' => $invRule->provider_rule_ref,
                        'status' => EnterpriseLegacyEntryRule::STATUS_VOID,
                        'original_status' => $invRule->status,
                        'row_snapshot' => $invRule->getAttributes(),
                        'void_batch' => $batch,
                        'voided_at' => now(),
                    ]
                );
                // 2. Inventory rule -> own-relay facts (target untouched).
                $invRule->forceFill([
                    'provider' => EnterprisePurpose::PROVIDER_RELAY,
                    'public_entry_port' => $binding->ingress_port,
                    'provider_rule_ref' => $new['inventory_rule']['provider_rule_ref'],
                    'relay_rule_id' => $binding->relay_rule_id,
                ])->save();
                // 3. Server entry facts (+ SW1 SNI/Host/cert domain).
                $server->host = $binding->dns_alias;
                $server->port = (string) $binding->ingress_port;
                if ($purpose->protocol === EnterprisePurpose::PROTOCOL_SW1) {
                    $settings = $server->protocol_settings ?? [];
                    $settings['tls_settings']['server_name'] = $binding->dns_alias;
                    if (isset($settings['network_settings']) && is_array($settings['network_settings'])) {
                        $settings['network_settings']['headers']['Host'] = $binding->dns_alias;
                    }
                    $server->protocol_settings = $settings;
                    $cert = $server->cert_config ?? [];
                    $cert['domain'] = $binding->dns_alias;
                    $server->cert_config = $cert;
                }
                $server->save();
                // 4. Inventory node entry facts.
                $node->forceFill(['dns_alias' => $binding->dns_alias, 'port' => $binding->ingress_port])->save();
                // 5. Binding state + ledger (new server value completed
                // with the post-mutation settings/cert for SW1).
                $binding->forceFill(['status' => EnterpriseEntryBinding::STATUS_SYNCED])->save();
                $new['server']['protocol_settings'] = $server->protocol_settings;
                $new['server']['cert_config'] = $server->cert_config;
                $this->step($batch, 'sync', 'entry_binding', $binding->id, $old, $new, EnterpriseMigrationStep::RESULT_OK,
                    'legacy rule voided in ledger with the complete original row; inventory/server/node re-pointed at own-relay facts; target (expected exit) unchanged',
                    'restore from the legacy ledger row_snapshot + step attempt-1 old_value');
            });
            $summary['synced']++;
        }
        return $summary;
    }

    // ------------------------------------------------------------------
    // phase: snapshots
    // ------------------------------------------------------------------

    private function snapshotCarriesFacts(EnterpriseInventoryKit $kit): bool
    {
        $bindings = EnterpriseEntryBinding::where('kit_id', $kit->id)->get()->keyBy('server_id');
        $rows = EnterpriseKitContractSnapshot::where('kit_id', $kit->id)
            ->where('contract_version', (int) $kit->current_contract_version)->get()->keyBy('server_id');
        return $rows->count() === $bindings->count() && $bindings->every(function ($binding) use ($rows) {
            $row = $rows->get((int) $binding->server_id);
            return $row && $row->dns_alias === $binding->dns_alias && (int) $row->entry_port === (int) $binding->ingress_port;
        });
    }

    public function phaseSnapshots(string $batch, bool $dry = false): array
    {
        if ($dry) {
            return ['planned_kits' => count($this->kitIds), 'dry' => true];
        }
        // M-02 gate: all frozen bindings must be synced first.
        $this->guardWritePhase(true);
        $bindings = $this->scopedBindings();
        $unsynced = $bindings->filter(fn($b) => !in_array($b->status, [EnterpriseEntryBinding::STATUS_SYNCED, EnterpriseEntryBinding::STATUS_SNAPSHOT_DONE, EnterpriseEntryBinding::STATUS_COMPLETE], true));
        if ($bindings->count() !== $this->expectedBindingCount() || $unsynced->isNotEmpty()) {
            throw new RuntimeException('snapshots gate: ' . $unsynced->count() . ' frozen bindings are not synced; run the sync phase first');
        }
        $summary = ['kits' => 0, 'rows' => 0];
        foreach ($this->kitIds as $kitId) {
            $kit = EnterpriseInventoryKit::find($kitId);
            $kitBindings = EnterpriseEntryBinding::where('kit_id', $kitId)->get()->keyBy('server_id');
            $currentVersion = (int) $kit->current_contract_version;
            if ($this->snapshotCarriesFacts($kit)) {
                $this->step($batch, 'snapshots', 'kit', $kitId, null, ['contract_version' => $currentVersion], EnterpriseMigrationStep::RESULT_SKIPPED,
                    'current contract version already carries the own-relay entry facts', null, $dry);
                continue;
            }
            $currentMax = (int) EnterpriseKitContractSnapshot::where('kit_id', $kitId)->max('contract_version');
            $newVersion = $currentMax + 1;
            $rows = [];
            foreach ($kitBindings as $serverId => $binding) {
                $source = EnterpriseKitContractSnapshot::where('kit_id', $kitId)
                    ->where('server_id', $serverId)
                    ->orderByDesc('contract_version')
                    ->first();
                if (!$source) {
                    throw new RuntimeException("kit {$kitId} server {$serverId}: no source snapshot to carry forward");
                }
                $rows[] = [
                    'kit_id' => $kitId,
                    'server_id' => $serverId,
                    'contract_version' => $newVersion,
                    'entry_address' => $binding->dns_alias,
                    'entry_port' => $binding->ingress_port,
                    'protocol' => $source->protocol,
                    'uuid' => $source->uuid,
                    'short_id' => $source->short_id,
                    'sni' => $source->protocol === EnterprisePurpose::PROTOCOL_SW1 ? $binding->dns_alias : $source->sni,
                    'public_key' => $source->public_key,
                    'ws_path' => $source->ws_path,
                    'service_name' => $source->service_name,
                    'target_ip' => $source->target_ip,
                    'target_port' => $source->target_port,
                    'dns_alias' => $binding->dns_alias,
                    'revision' => $newVersion,
                ];
            }
            DB::transaction(function () use ($batch, $kit, $rows, $newVersion, $currentMax) {
                foreach ($rows as $row) {
                    EnterpriseKitContractSnapshot::firstOrCreate(
                        ['kit_id' => $row['kit_id'], 'server_id' => $row['server_id'], 'contract_version' => $newVersion],
                        [...$row, 'captured_at' => now()]
                    );
                }
                $kit->forceFill(['current_contract_version' => $newVersion])->save();
                foreach (EnterpriseEntryBinding::where('kit_id', $kit->id)->get() as $b) {
                    if ($b->status === EnterpriseEntryBinding::STATUS_SYNCED) {
                        $b->forceFill(['status' => EnterpriseEntryBinding::STATUS_SNAPSHOT_DONE])->save();
                    }
                }
                $this->step($batch, 'snapshots', 'kit', $kit->id,
                    ['contract_version' => $currentMax], ['contract_version' => $newVersion, 'rows' => count($rows)],
                    EnterpriseMigrationStep::RESULT_OK, 'new contract snapshot version written; old versions untouched',
                    'delete the v' . $newVersion . ' snapshot rows and restore current_contract_version');
            });
            $summary['kits']++;
            $summary['rows'] += count($rows);
        }
        return $summary;
    }

    // ------------------------------------------------------------------
    // phase: dns (M-06 strict identity handling)
    // ------------------------------------------------------------------

    /**
     * DNS record ownership from FIRST persisted evidence (GPT R3
     * M-06-R2). The classification is established once and is stable
     * across re-entries:
     *  - a prior dns outcome step is the immutable evidence: its
     *    ownership is reused verbatim, and a different current record
     *    id stops the run for manual review;
     *  - a record created by this run's API call is 'created';
     *  - otherwise the batch's EARLIEST intent step decides: if the
     *    record already existed at first intent it is 'pre_existing'
     *    forever; if the name was empty at first intent and a record
     *    appeared without any outcome (interrupted create or a third
     *    party), ownership is 'uncertain' and automated rollback must
     *    never delete it.
     */
    /**
     * First persisted DNS evidence for a binding:
     * [record_id, source('outcome'|'intent'|null), outcomeOwnership].
     * The first outcome step outranks every intent; the earliest intent
     * is the fallback evidence. Shared by the post-write classification
     * and the M-06-R3 pre-write guard so both read the SAME evidence.
     *
     * @return array{0: string, 1: ?string, 2: ?string}
     */
    private function firstDnsEvidence(string $batch, EnterpriseEntryBinding $binding): array
    {
        $firstOutcome = EnterpriseMigrationStep::where('batch', $batch)->where('phase', 'dns')
            ->where('subject_type', 'entry_binding')->where('subject_id', $binding->id)
            ->where('result', EnterpriseMigrationStep::RESULT_OK)
            ->orderBy('id')->first();
        if ($firstOutcome) {
            $evidence = json_decode((string) $firstOutcome->new_value, true) ?: [];
            return [(string) ($evidence['record_id'] ?? ''), 'outcome', (string) ($evidence['ownership'] ?? 'uncertain')];
        }
        $firstIntent = EnterpriseMigrationStep::where('batch', $batch)->where('phase', 'dns')
            ->where('subject_type', 'entry_binding')->where('subject_id', $binding->id)
            ->where('result', EnterpriseMigrationStep::RESULT_INTENT)
            ->orderBy('id')->first();
        if ($firstIntent) {
            $intentOld = json_decode((string) $firstIntent->old_value, true) ?: [];
            return [(string) ($intentOld['record']['id'] ?? ''), 'intent', null];
        }
        return ['', null, null];
    }

    /**
     * GPT R4 M-06-R3: first-evidence identity is verified BEFORE any
     * Cloudflare write. When the first persisted evidence names a
     * record id and that record is no longer the current one — above
     * all when it has DISAPPEARED — the run stops for manual review
     * instead of creating a replacement first and discovering the
     * drift afterwards (the R3 code created first and checked later,
     * leaving an external side effect on a name whose original
     * identity was already in doubt).
     */
    private function assertDnsEvidenceBeforeWrite(string $batch, EnterpriseEntryBinding $binding, ?array $existing): void
    {
        [$evidenceId, $source] = $this->firstDnsEvidence($batch, $binding);
        if ($source === null || $evidenceId === '') {
            return;
        }
        $currentId = $existing ? (string) ($existing['id'] ?? '') : null;
        if ($currentId !== $evidenceId) {
            $this->step($batch, 'dns', 'entry_binding', $binding->id,
                $existing ? ['record' => $existing] : null, null, EnterpriseMigrationStep::RESULT_FAILED,
                "first {$source} evidence names DNS record {$evidenceId} but the current record is " . ($currentId ?? 'ABSENT')
                    . '; stopping BEFORE any Cloudflare write for manual review (M-06-R3)',
                'inspect the zone manually against the first evidence, then re-run dns');
            throw new RuntimeException("binding {$binding->id}: first ownership evidence ({$source}) names DNS record {$evidenceId} but the current record is " . ($currentId ?? 'ABSENT') . '; stopping before any Cloudflare write for manual review');
        }
    }

    private function dnsOwnership(string $batch, EnterpriseEntryBinding $binding, array $record, string $action): string
    {
        $recordId = (string) $record['id'];
        // GPT R4 M-06-R3: a first intent naming a record id is checked
        // BEFORE the 'created' shortcut — a run whose create replaced
        // a vanished original must not skip the original identity
        // check (the pre-write guard normally stops such a run even
        // earlier; this ordering keeps the classification itself
        // correct). An intent with an EMPTY record id is different:
        // it is either this run's own intent (written moments before
        // its create — the create is genuinely 'created') or a
        // previous run's intent whose record appeared without an
        // outcome (interrupted create → 'uncertain' when adopted).
        [$evidenceId, $source, $outcomeOwnership] = $this->firstDnsEvidence($batch, $binding);
        if ($source === 'outcome') {
            if ($evidenceId !== $recordId) {
                throw new RuntimeException("binding {$binding->id}: current DNS record id {$recordId} differs from the first ownership evidence ({$evidenceId}); stopping for manual review");
            }
            return (string) $outcomeOwnership;
        }
        if ($source === 'intent' && $evidenceId !== '') {
            if ($evidenceId === $recordId) {
                return 'pre_existing';
            }
            throw new RuntimeException("binding {$binding->id}: DNS record id {$recordId} differs from the first intent evidence ({$evidenceId}); stopping for manual review");
        }
        if ($action === 'created') {
            return 'created';
        }
        if ($source === 'intent') {
            return 'uncertain';
        }
        return 'pre_existing';
    }

    private function dnsRecordMatches(array $record, string $name, string $ip): bool
    {
        return (string) ($record['type'] ?? '') === 'A'
            && (string) ($record['name'] ?? '') === $name
            && (string) ($record['content'] ?? '') === $ip
            && (int) ($record['ttl'] ?? 0) === 120
            && (bool) ($record['proxied'] ?? true) === false;
    }

    public function phaseDns(string $batch, bool $dry = false): array
    {
        if ($dry) {
            return ['planned_creates' => $this->expectedBindingCount(), 'planned_legacy_deletes' => count($this->kitIds), 'dry' => true];
        }
        // M-02 gate + GPT R2 M-02-R1: before ANY DNS write, re-verify
        // the whole truth — frozen red lines, binding identity, every
        // rule's ACK state and every kit's snapshot facts. Historical
        // phase markers alone are never trusted.
        $this->guardWritePhase(true);
        $bindings = $this->scopedBindings();
        $notReady = $bindings->filter(fn($b) => !in_array($b->status, [EnterpriseEntryBinding::STATUS_SNAPSHOT_DONE, EnterpriseEntryBinding::STATUS_COMPLETE], true));
        if ($notReady->isNotEmpty()) {
            throw new RuntimeException('dns gate: ' . $notReady->count() . ' frozen bindings are not snapshot-done; run sync + snapshots first');
        }
        foreach ($bindings as $binding) {
            $ack = $this->ruleAckState($binding);
            if ($ack['state'] !== 'ok') {
                throw new RuntimeException("dns gate: binding {$binding->id} ACK truth failed ({$ack['detail']}); refusing DNS writes");
            }
        }
        foreach ($this->kitIds as $kitId) {
            $kit = EnterpriseInventoryKit::find($kitId);
            if (!$kit || !$this->snapshotCarriesFacts($kit)) {
                throw new RuntimeException("dns gate: kit {$kitId} current snapshot does not carry the entry facts; refusing DNS writes");
            }
        }
        $summary = ['created' => 0, 'adopted' => 0, 'legacy_deleted' => 0, 'legacy_absent' => 0];
        $byKit = $bindings->groupBy('kit_id');
        foreach ($byKit as $kitId => $kitBindings) {
            // 1. Both role A records, each verified in THIS run.
            foreach ($kitBindings as $binding) {
                $ip = $this->ipForRole($binding->node_role);
                // Read the FULL name first (GPT R2 M-06-R1): any record
                // of another type on the alias name is a conflict, and
                // the intent row must carry the true pre-existing state
                // (ownership evidence), not a blanket null.
                $allRecords = $this->dns->findRecords($binding->dns_alias);
                $otherTypes = array_values(array_filter($allRecords, fn($r) => (string) ($r['type'] ?? '') !== 'A'));
                if ($otherTypes !== []) {
                    $this->step($batch, 'dns', 'entry_binding', $binding->id, ['records' => $allRecords], null, EnterpriseMigrationStep::RESULT_FAILED,
                        'records of other types exist on the alias name; refusing to proceed', 'resolve the zone conflict manually, then re-run dns');
                    throw new RuntimeException("DNS conflict: {$binding->dns_alias} carries non-A records");
                }
                $aRecords = array_values(array_filter($allRecords, fn($r) => (string) ($r['type'] ?? '') === 'A'));
                if (count($aRecords) > 1) {
                    $this->step($batch, 'dns', 'entry_binding', $binding->id, ['records' => $aRecords], null, EnterpriseMigrationStep::RESULT_FAILED,
                        'multiple A records exist for the alias; refusing to guess', 'resolve the zone conflict manually, then re-run dns');
                    throw new RuntimeException("DNS conflict: {$binding->dns_alias} has " . count($aRecords) . ' A records');
                }
                $existing = $aRecords[0] ?? null;
                // M-06-R3: first-evidence identity is checked BEFORE
                // any Cloudflare write for this binding — a vanished
                // or replaced original record stops the run here,
                // never after a replacement has been created.
                $this->assertDnsEvidenceBeforeWrite($batch, $binding, $existing);
                $this->step($batch, 'dns', 'entry_binding', $binding->id,
                    $existing ? ['record' => $existing] : null,
                    ['intent' => 'ensure A record', 'name' => $binding->dns_alias, 'content' => $ip, 'ttl' => 120, 'proxied' => false],
                    EnterpriseMigrationStep::RESULT_INTENT, 'intent persisted after reading the current state, before the external write (M-06)', null);
                if ($existing) {
                    if (!$this->dnsRecordMatches($existing, $binding->dns_alias, $ip)) {
                        $this->step($batch, 'dns', 'entry_binding', $binding->id, ['record' => $existing], null, EnterpriseMigrationStep::RESULT_FAILED,
                            'an A record with unexpected content/ttl/proxied exists; unknown ownership — never overwritten', 'inspect the zone manually, then re-run dns');
                        throw new RuntimeException("DNS conflict: {$binding->dns_alias} exists with unexpected values; refusing to overwrite");
                    }
                    $record = $existing;
                    $action = 'adopted';
                } else {
                    // M-05-R3: lock ownership re-verified immediately
                    // before the external write.
                    $this->guardExternalWrite('cloudflare createA ' . $binding->dns_alias);
                    $record = $this->dns->createA($binding->dns_alias, $ip);
                    $action = 'created';
                }
                // Read back BY ID and compare every field.
                $readback = $this->dns->getRecord((string) $record['id']);
                if (!$readback || !$this->dnsRecordMatches($readback, $binding->dns_alias, $ip)
                    || (string) $readback['id'] !== (string) $record['id']) {
                    $this->step($batch, 'dns', 'entry_binding', $binding->id,
                        $existing ? ['record' => $existing] : null, ['record' => $record], EnterpriseMigrationStep::RESULT_FAILED,
                        'A record readback-by-id mismatch after write', 'inspect the Cloudflare zone, fix the record, re-run dns');
                    throw new RuntimeException("DNS readback mismatch for {$binding->dns_alias}");
                }
                // Ownership (GPT R3 M-06-R2): ownership is established
                // ONCE from the first persisted evidence and NEVER
                // re-derived from the binding's current dns_record_id
                // (the R2 code flipped pre_existing -> adopted_own on
                // re-entry because the first run had saved the id).
                $ownership = $this->dnsOwnership($batch, $binding, $record, $action);
                $binding->forceFill(['dns_record_id' => (string) $record['id']])->save();
                $this->step($batch, 'dns', 'entry_binding', $binding->id,
                    $existing ? ['record' => $existing] : null,
                    ['record_id' => (string) $record['id'], 'name' => $binding->dns_alias, 'content' => $ip, 'ttl' => 120, 'proxied' => false, 'ownership' => $ownership],
                    EnterpriseMigrationStep::RESULT_OK, 'A record ' . $action . ' (ownership: ' . $ownership . ') and read back by id',
                    match ($ownership) {
                        'created' => 'delete A record ' . $record['id'] . ' in Cloudflare (created by this batch; first-evidence ownership)',
                        'pre_existing' => 'record pre-dated the migration: do NOT delete on rollback; report only',
                        default => 'ownership unproven (interrupted create): do NOT delete automatically; manual review required',
                    });
                $summary[$action]++;
            }
            // 2. Legacy shared CNAME of this kit: delete only on an
            // exact frozen-identity match, after both roles verified.
            $legacyName = (string) $kitBindings->first()->legacy_dns_alias;
            $legacyRecords = $this->dns->findRecords($legacyName);
            if (count($legacyRecords) > 1) {
                throw new RuntimeException("DNS conflict: legacy name {$legacyName} has multiple records; refusing to delete");
            }
            $legacy = $legacyRecords[0] ?? null;
            if (!$legacy) {
                $summary['legacy_absent']++;
            } else {
                // Fail-closed (GPT R2 M-06-R1): a legacy name that is
                // not in the frozen map is refused outright — there is
                // no branch that skips the record-id check.
                $expectedId = $this->legacyRecordIds[$legacyName] ?? null;
                if ($expectedId === null) {
                    $this->step($batch, 'dns', 'kit_legacy_dns', (int) $kitId, ['record' => $legacy], null, EnterpriseMigrationStep::RESULT_FAILED,
                        'legacy name is not in the frozen legacy set; refusing to touch it', 'inspect the zone manually');
                    throw new RuntimeException("legacy DNS name {$legacyName} is not in the frozen legacy set; refusing to delete");
                }
                $identityOk = (string) ($legacy['type'] ?? '') === 'CNAME'
                    && rtrim((string) ($legacy['content'] ?? ''), '.') === self::legacyCnameTarget()
                    && (string) $legacy['id'] === $expectedId;
                if (!$identityOk) {
                    $this->step($batch, 'dns', 'kit_legacy_dns', (int) $kitId, ['record' => $legacy], null, EnterpriseMigrationStep::RESULT_FAILED,
                        'legacy record identity mismatch (type/target/record id); refusing to delete a record that is not the frozen dead entry', 'inspect the zone manually');
                    throw new RuntimeException("legacy DNS record {$legacyName} does not match the frozen identity; refusing to delete");
                }
                $primary = $kitBindings->firstWhere('node_role', EnterpriseInventoryNode::ROLE_PRIMARY);
                if ($primary && empty($primary->legacy_dns_record_id)) {
                    $primary->forceFill(['legacy_dns_record_id' => (string) $legacy['id']])->save();
                }
                $this->step($batch, 'dns', 'kit_legacy_dns', (int) $kitId, ['record' => $legacy],
                    ['intent' => 'delete legacy CNAME'], EnterpriseMigrationStep::RESULT_INTENT,
                    'intent persisted before the external delete (M-06)', 'recreate the CNAME from the intent old_value if a rollback is required');
                // M-05-R3: lock ownership re-verified immediately
                // before the external write.
                $this->guardExternalWrite('cloudflare delete legacy ' . $legacyName);
                $this->dns->deleteRecord((string) $legacy['id']);
                if ($this->dns->findRecords($legacyName) !== []) {
                    throw new RuntimeException("legacy DNS record {$legacyName} still present after deletion");
                }
                $this->step($batch, 'dns', 'kit_legacy_dns', (int) $kitId,
                    ['record' => $legacy], null, EnterpriseMigrationStep::RESULT_OK,
                    'legacy shared CNAME deleted after both role A records verified in this run',
                    'recreate the CNAME from the step old_value if a rollback is ever required');
                $summary['legacy_deleted']++;
            }
            foreach ($kitBindings as $binding) {
                $binding->forceFill(['status' => EnterpriseEntryBinding::STATUS_COMPLETE])->save();
            }
        }
        return $summary;
    }

    // ------------------------------------------------------------------
    // phase: verify (read-only, M-07 truth table)
    // ------------------------------------------------------------------

    /**
     * @param array $baseline expected panel counters; null values skip a check
     */
    public function phaseVerify(array $baseline = self::VERIFY_DEFAULT_BASELINE): array
    {
        $checks = [];
        $problems = [];
        [$kits, $auditProblems] = $this->auditFrozenSetRedlineOnly();
        $problems = array_merge($problems, $auditProblems);
        $checks['frozen_kits'] = count($kits);

        $bindings = $this->scopedBindings();
        $checks['bindings_total'] = $bindings->count();
        if ($bindings->count() !== $this->expectedBindingCount()) {
            $problems[] = 'bindings ' . $bindings->count() . ' != frozen ' . $this->expectedBindingCount();
        }
        $seenRoles = [];
        foreach ($bindings as $binding) {
            $key = $binding->kit_id . ':' . $binding->node_role;
            if (isset($seenRoles[$key])) {
                $problems[] = "{$key}: duplicate binding role";
            }
            $seenRoles[$key] = true;
            $tag = "kit{$binding->kit_id}/{$binding->node_role}";
            if ($binding->status !== EnterpriseEntryBinding::STATUS_COMPLETE) {
                $problems[] = "{$tag}: binding status {$binding->status} != COMPLETE";
            }
            $ack = $this->ruleAckState($binding);
            if ($ack['state'] !== 'ok') {
                $problems[] = "{$tag}: relay rule ACK truth failed ({$ack['detail']})";
            }
            $invRule = EnterpriseInventoryRule::find($binding->inventory_rule_id);
            $node = EnterpriseInventoryNode::find($binding->inventory_node_id);
            $server = Server::find($binding->server_id);
            $legacy = EnterpriseLegacyEntryRule::where('inventory_rule_id', $binding->inventory_rule_id)->first();
            if (!$invRule || $invRule->provider !== EnterprisePurpose::PROVIDER_RELAY
                || (int) $invRule->public_entry_port !== (int) $binding->ingress_port
                || (int) $invRule->relay_rule_id !== (int) $binding->relay_rule_id) {
                $problems[] = "{$tag}: inventory rule not synced to relay facts";
            }
            if (!$legacy || empty($legacy->row_snapshot)) {
                $problems[] = "{$tag}: legacy void-ledger row (with full snapshot) missing";
            } elseif ($invRule && ((string) $legacy->target_ip !== (string) $invRule->target_ip || (int) $legacy->target_port !== (int) $invRule->target_port)) {
                $problems[] = "{$tag}: target (expected exit) changed vs legacy ledger";
            }
            if (!$server || $server->host !== $binding->dns_alias || (string) $server->port !== (string) $binding->ingress_port) {
                $problems[] = "{$tag}: server host/port not synced";
            }
            if (!$node || $node->dns_alias !== $binding->dns_alias || (int) $node->port !== (int) $binding->ingress_port) {
                $problems[] = "{$tag}: inventory node alias/port not synced";
            }
            // Snapshot truth: current version carries the entry facts
            // and preserves the previous version's contract material.
            $kit = EnterpriseInventoryKit::find($binding->kit_id);
            $snap = $kit ? EnterpriseKitContractSnapshot::where('kit_id', $binding->kit_id)
                ->where('server_id', $binding->server_id)
                ->where('contract_version', $kit->current_contract_version)
                ->first() : null;
            if (!$snap || $snap->dns_alias !== $binding->dns_alias || (int) $snap->entry_port !== (int) $binding->ingress_port
                || $snap->entry_address !== $binding->dns_alias) {
                $problems[] = "{$tag}: current contract snapshot does not carry the new entry facts";
            } else {
                $prev = EnterpriseKitContractSnapshot::where('kit_id', $binding->kit_id)
                    ->where('server_id', $binding->server_id)
                    ->where('contract_version', '<', (int) $kit->current_contract_version)
                    ->orderByDesc('contract_version')
                    ->first();
                // GPT R2 M-07-R1: a missing previous version is itself
                // a failure — material inheritance cannot be proven.
                if (!$prev) {
                    $problems[] = "{$tag}: no previous contract version exists to prove material inheritance";
                } else {
                    foreach (['uuid', 'short_id', 'public_key', 'ws_path', 'target_ip', 'target_port'] as $field) {
                        if ((string) $snap->{$field} !== (string) $prev->{$field}) {
                            $problems[] = "{$tag}: snapshot field {$field} drifted from the previous version";
                        }
                    }
                }
                $purpose = $kit ? EnterprisePurpose::find($kit->purpose_id) : null;
                if ($purpose && $purpose->protocol === EnterprisePurpose::PROTOCOL_SW1) {
                    $settings = $server?->protocol_settings ?? [];
                    if (($settings['tls_settings']['server_name'] ?? null) !== $binding->dns_alias
                        || (($settings['network_settings']['headers']['Host'] ?? null) !== $binding->dns_alias)
                        || (($server?->cert_config['domain'] ?? null) !== $binding->dns_alias)
                        || $snap->sni !== $binding->dns_alias) {
                        $problems[] = "{$tag}: SW1 SNI/Host/cert domain not aligned to the role alias";
                    }
                }
            }
            // Live DNS truth (read-only API checks).
            try {
                $records = $this->dns->findRecords($binding->dns_alias, 'A');
                if (count($records) !== 1 || !$this->dnsRecordMatches($records[0], $binding->dns_alias, $this->ipForRole($binding->node_role))) {
                    $problems[] = "{$tag}: live A record missing or wrong";
                }
                if ((string) ($records[0]['id'] ?? '') !== (string) $binding->dns_record_id) {
                    $problems[] = "{$tag}: live A record id != binding dns_record_id";
                }
            } catch (\Throwable $e) {
                $problems[] = "{$tag}: DNS check failed: " . $e->getMessage();
            }
        }
        // Exact per-kit role sets + frozen legacy-name set (M-07-R1).
        $bindingsByKit = $bindings->groupBy('kit_id');
        foreach ($this->kitIds as $kitId) {
            $roles = ($bindingsByKit->get($kitId) ?? collect())->pluck('node_role')->sort()->values()->all();
            if ($roles !== [EnterpriseInventoryNode::ROLE_BACKUP, EnterpriseInventoryNode::ROLE_PRIMARY]) {
                $problems[] = "kit{$kitId}: binding role set is not exactly primary+backup";
            }
        }
        $legacyNames = $bindings->pluck('legacy_dns_alias')->unique()->values();
        if ($legacyNames->count() !== count($this->kitIds)) {
            $problems[] = 'legacy DNS name set size ' . $legacyNames->count() . ' != frozen kits ' . count($this->kitIds);
        }
        foreach ($legacyNames as $legacyName) {
            if (!array_key_exists((string) $legacyName, $this->legacyRecordIds)) {
                $problems[] = "legacy DNS name {$legacyName} is not in the frozen legacy set";
            }
        }
        foreach ($kits as $kit) {
            $legacyName = EnterpriseEntryBinding::where('kit_id', $kit->id)->value('legacy_dns_alias');
            if ($legacyName) {
                try {
                    if ($this->dns->findRecords((string) $legacyName) !== []) {
                        $problems[] = "kit{$kit->id}: legacy DNS name {$legacyName} still resolves to a record";
                    }
                } catch (\Throwable $e) {
                    $problems[] = "kit{$kit->id}: legacy DNS check failed: " . $e->getMessage();
                }
            }
        }
        // Panel baselines.
        $counters = [
            'users' => class_exists(User::class) ? User::count() : null,
            'orders' => class_exists(Order::class) ? Order::count() : null,
            'servers' => Server::count(),
            'machines' => ServerMachine::count(),
        ];
        foreach ($counters as $name => $actual) {
            $expected = $baseline[$name] ?? null;
            $checks['baseline_' . $name] = $actual;
            if ($expected !== null && $actual !== null && $actual !== $expected) {
                $problems[] = "baseline {$name}: {$actual} != {$expected}";
            }
        }
        if (($baseline['plan6_hidden'] ?? false) === true) {
            $plan6 = Plan::find(6);
            if (!$plan6 || (int) $plan6->show !== 0 || (int) $plan6->sell !== 0) {
                $problems[] = 'RED LINE: plan 6 is not hidden (show/sell)';
            }
        }
        $checks['problems'] = $problems;
        $checks['bindings_complete'] = $bindings->where('status', EnterpriseEntryBinding::STATUS_COMPLETE)->count();
        $checks['relay_rules_by_machine'] = RelayRule::query()
            ->selectRaw('machine_id, count(*) as c')
            ->groupBy('machine_id')
            ->pluck('c', 'machine_id')
            ->all();
        $checks['ok'] = $problems === [];
        return $checks;
    }

    /**
     * Red-line-only variant of the frozen audit for verify(): after a
     * successful migration the role-consistency facts have legitimately
     * changed (rules now point at relay facts), so verify checks only
     * the protected fields — status, assignment, quarantine source,
     * recovery state — not the pre-migration topology.
     *
     * @return array{0: EnterpriseInventoryKit[], 1: string[]}
     */
    private function auditFrozenSetRedlineOnly(): array
    {
        $kits = [];
        $problems = [];
        foreach ($this->kitIds as $kitId) {
            $kit = EnterpriseInventoryKit::find($kitId);
            if (!$kit) {
                $problems[] = "kit {$kitId}: missing";
                continue;
            }
            $kits[] = $kit;
            if ($kit->status !== EnterpriseInventoryKit::STATUS_QUARANTINED) {
                $problems[] = "RED LINE kit {$kitId}: status {$kit->status} != QUARANTINED";
            }
            if ($kit->quarantine_source !== null) {
                $problems[] = "RED LINE kit {$kitId}: quarantine_source was registered";
            }
            if ($kit->current_user_id !== null || $kit->current_order_id !== null || $kit->held_order_id !== null) {
                $problems[] = "RED LINE kit {$kitId}: kit became assigned/held";
            }
            if ($kit->recovery_episode_id !== null) {
                $problems[] = "RED LINE kit {$kitId}: recovery episode opened";
            }
            if (Schema::hasTable('suzu_enterprise_recovery_attempts')
                && EnterpriseRecoveryAttempt::where('kit_id', $kitId)->exists()) {
                $problems[] = "RED LINE kit {$kitId}: recovery attempts exist";
            }
        }
        return [$kits, $problems];
    }
}

<?php

namespace App\Services\Enterprise;

use App\Models\EnterpriseInventoryAlert;
use App\Models\EnterpriseInventoryKit;
use App\Models\EnterpriseInventoryLog;
use App\Models\EnterpriseInventoryNode;
use App\Models\EnterpriseInventoryRule;
use App\Models\EnterpriseKitContractSnapshot;
use App\Models\EnterprisePurpose;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\SuzuNodeProfile;
use App\Services\Relay\MachineRoleService;
use App\Services\Machine\MachineExclusivityGuard;
use Illuminate\Support\Facades\DB;

/**
 * Builds one stock kit for a purpose: stock group, (once entry rules are
 * available) the two landing nodes, the DNS alias and the contract
 * snapshot. Entry rules are the scarce resource: for API-less providers
 * (legacy provider) ops pre-creates them and registers the stock; the builder
 * consumes one primary/backup pair per kit. Without a pair the kit waits
 * in BUILDING and an alert is raised (E13).
 */
class EnterpriseKitBuilderService
{
    /** Subscription sort for dedicated lines: ahead of the VIP block, primary before backup. */
    public const SORT_PRIMARY = 321;
    public const SORT_BACKUP = 322;

    public function __construct(
        private EnterpriseInventoryService $inventory,
        private EnterpriseDnsService $dns,
    ) {
    }

    public function buildKit(EnterprisePurpose $purpose, string $reason = 'replenish'): EnterpriseInventoryKit
    {
        $gate = app(EnterpriseBlueprintEvaluator::class)->buildGate($purpose);
        if (!$gate['passes']) {
            EnterpriseInventoryAlert::raise($purpose->id, null, EnterpriseInventoryAlert::TYPE_BLUEPRINT_INCOMPLETE,
                EnterpriseBlueprintEvaluator::summary($purpose, $gate));
            throw new \RuntimeException("Blueprint incomplete for purpose {$purpose->code}");
        }

        if (EnterpriseBlueprintEvaluator::purposeMigrated($purpose)) {
            return app(EnterpriseRelayKitBuilderService::class)->buildRelayKit($purpose, $reason);
        }

        $kit = DB::transaction(function () use ($purpose, $reason) {
            MachineRoleService::assertAssignableLocked((int) $purpose->machine_id);
            MachineExclusivityGuard::assertNotFulfillmentMachine((int) $purpose->machine_id, 'kit builder');
            $sequence = $this->inventory->nextSequence($purpose->id);
            // ServerGroup is fully guarded in this codebase: build it the
            // same way GroupController does.
            $group = new ServerGroup();
            $group->name = sprintf('[STOCK] ENT-%s-#%03d', $purpose->code, $sequence);
            $group->save();
            $kit = EnterpriseInventoryKit::create([
                'purpose_id' => $purpose->id,
                'stock_group_id' => $group->id,
                'sequence' => $sequence,
                'status' => EnterpriseInventoryKit::STATUS_BUILDING,
                'build_reason' => $reason,
            ]);
            EnterpriseInventoryLog::record($kit->id, 'kit.building', "group {$group->id} created");
            return $kit;
        });

        $pair = $this->consumeRulePair($purpose, $kit);
        if (!$pair) {
            $this->alertRuleStock($purpose);
            return $kit->fresh();
        }
        $this->materializeNodes($purpose, $kit, $pair);
        return $kit->fresh();
    }

    /**
     * Admin confirm flow: attach two registered READY rules to a BUILDING
     * kit that has no nodes yet, then build its nodes and verify.
     */
    public function attachRules(EnterpriseInventoryKit $kit, array $ruleIds): EnterpriseInventoryKit
    {
        // ENT-R2 M-08-R1: the admin confirm endpoint reaches this
        // method directly; a relay-migrated kit must be refused here
        // too, not only in rebuildKit.
        self::assertKitNotRelayMigrated($kit);
        // SB-ER-009: the whole confirm runs in ONE transaction with the
        // kit and both rules row-locked. Previously the lock was taken
        // outside any transaction (released immediately), the kit's
        // state and the rules' ownership were never validated — a
        // confirm could attach another SKU's rules, re-confirm an
        // already-built kit (duplicating its nodes), or leave rules
        // marked IN_USE when node creation failed.
        return DB::transaction(function () use ($kit, $ruleIds) {
            $kit = EnterpriseInventoryKit::lockForUpdate()->find($kit->id) ?? $kit;
            if ($kit->status !== EnterpriseInventoryKit::STATUS_BUILDING) {
                throw new \RuntimeException('kit is not awaiting rules (status ' . $kit->status . ')');
            }
            if ($kit->nodes()->whereNotNull('server_id')->exists()) {
                throw new \RuntimeException('kit already has nodes; rules cannot be confirmed twice');
            }
            $purpose = $kit->purpose;
            $rules = EnterpriseInventoryRule::whereIn('id', $ruleIds)
                ->where('status', EnterpriseInventoryRule::STATUS_READY)
                ->lockForUpdate()
                ->get();
            if ($rules->count() !== 2) {
                throw new \RuntimeException('Exactly two READY rules are required');
            }
            // F-P-19-11: whereIn() does not preserve the caller's order
            // and the query carried no ORDER BY, so claimPair() assigned
            // PRIMARY/BACKUP by undefined DB return order — the pair the
            // admin confirmed could be swapped in the database. The
            // caller's $ruleIds order is the confirmed order (primary
            // first, backup second, the same convention consumeRulePair's
            // orderBy('id') approximates): re-sort the locked rows by it
            // so role assignment is deterministic.
            $order = array_flip(array_values(array_unique(array_map('intval', $ruleIds))));
            $rules = $rules->sortBy(fn($rule) => $order[(int) $rule->id] ?? PHP_INT_MAX)->values();
            // A rule that already carries a node_role designation must
            // not be silently re-roled by position: a preset role that
            // contradicts the confirmed order refuses the confirm.
            foreach ($rules as $i => $rule) {
                $expectedRole = $i === 0
                    ? EnterpriseInventoryNode::ROLE_PRIMARY
                    : EnterpriseInventoryNode::ROLE_BACKUP;
                if ($rule->node_role !== null && $rule->node_role !== $expectedRole) {
                    throw new \RuntimeException('rule ' . $rule->id . ' is already designated ' . $rule->node_role . '; it cannot be confirmed as ' . $expectedRole);
                }
            }
            foreach ($rules as $rule) {
                if ((int) $rule->purpose_id !== (int) $kit->purpose_id) {
                    throw new \RuntimeException('rule ' . $rule->id . ' belongs to a different purpose than the kit');
                }
                if ($rule->provider !== $purpose->entry_provider) {
                    throw new \RuntimeException('rule ' . $rule->id . ' provider does not match the purpose entry provider');
                }
                if ($rule->kit_id !== null) {
                    throw new \RuntimeException('rule ' . $rule->id . ' is already claimed by another kit');
                }
            }
            if ($rules[0]->target_ip !== $rules[1]->target_ip) {
                throw new \RuntimeException('rule pair targets differ: a kit\'s primary and backup must land on the same machine');
            }
            $pair = $this->claimPair($kit, $rules->all());
            $this->materializeNodes($purpose, $kit, $pair);
            return $kit->fresh();
        });
    }

    /**
     * Own-relay kits cannot be rebuilt or re-matched by the legacy builder.
     */
    public static function assertKitNotRelayMigrated(EnterpriseInventoryKit $kit): void
    {
        if (EnterpriseBlueprintEvaluator::kitMigrated($kit)) {
            throw new \RuntimeException("kit {$kit->id} has been migrated to own-relay entries (ENT-R2); the legacy builder must not rebuild or re-match it");
        }
    }

    /**
     * Rebuild a quarantined kit: retire its old nodes/rules and build
     * fresh nodes from a new rule pair.
     */
    public function rebuildKit(EnterpriseInventoryKit $kit): EnterpriseInventoryKit
    {
        self::assertKitNotRelayMigrated($kit);
        if ($kit->status !== EnterpriseInventoryKit::STATUS_QUARANTINED) {
            throw new \RuntimeException('Only QUARANTINED kits can be rebuilt');
        }
        DB::transaction(function () use ($kit) {
            foreach ($kit->nodes as $invNode) {
                if ($invNode->server_id) {
                    Server::whereKey($invNode->server_id)->update([
                        'enabled' => false,
                        'show' => false,
                        'group_ids' => json_encode([]),
                    ]);
                }
            }
            EnterpriseInventoryRule::where('kit_id', $kit->id)
                ->update(['status' => EnterpriseInventoryRule::STATUS_DISABLED]);
            // ENT-R1-R3 M-2-R2: this transaction already performs
            // writes; the kit row is locked here and the state change
            // goes through the Locked entry — the Cache-lock-taking
            // transition() must not be called from inside a
            // transaction (uniform order: cache lock before row locks,
            // never the reverse).
            $locked = EnterpriseInventoryKit::lockForUpdate()->find($kit->id) ?? $kit;
            $this->inventory->transitionInLock($locked, EnterpriseInventoryKit::STATUS_BUILDING, 'kit.rebuild', 'admin rebuild');
        });
        $purpose = $kit->purpose;
        $pair = $this->consumeRulePair($purpose, $kit);
        if (!$pair) {
            $this->alertRuleStock($purpose);
            return $kit->fresh();
        }
        $this->materializeNodes($purpose, $kit, $pair, rebuild: true);
        return $kit->fresh();
    }

    /**
     * Consume one READY primary/backup rule pair for the purpose.
     *
     * @return array<int, EnterpriseInventoryRule>|null [primary, backup]
     */
    private function consumeRulePair(EnterprisePurpose $purpose, EnterpriseInventoryKit $kit): ?array
    {
        return DB::transaction(function () use ($purpose, $kit) {
            $rules = EnterpriseInventoryRule::where('purpose_id', $purpose->id)
                ->where('provider', $purpose->entry_provider)
                ->where('status', EnterpriseInventoryRule::STATUS_READY)
                ->whereNull('kit_id')
                ->orderBy('id')
                ->lockForUpdate()
                ->limit(2)
                ->get();
            if ($rules->count() < 2) {
                return null;
            }
            if ($rules[0]->target_ip !== $rules[1]->target_ip) {
                // A kit's primary and backup must land on the same machine.
                EnterpriseInventoryLog::record($kit->id, 'kit.rules_mismatch', 'rule pair targets differ: ' . $rules[0]->target_ip . ' vs ' . $rules[1]->target_ip);
                return null;
            }
            return $this->claimPair($kit, $rules->all());
        });
    }

    /** @param array<int, EnterpriseInventoryRule> $rules */
    private function claimPair(EnterpriseInventoryKit $kit, array $rules): array
    {
        $roles = [EnterpriseInventoryNode::ROLE_PRIMARY, EnterpriseInventoryNode::ROLE_BACKUP];
        foreach ($rules as $i => $rule) {
            $rule->kit_id = $kit->id;
            $rule->node_role = $roles[$i];
            $rule->status = EnterpriseInventoryRule::STATUS_IN_USE;
            $rule->save();
        }
        EnterpriseInventoryLog::record($kit->id, 'kit.rules_claimed', 'rules ' . implode(',', array_map(fn($r) => $r->id, $rules)));
        return $rules;
    }

    /** @param array<int, EnterpriseInventoryRule> $pair */
    private function materializeNodes(EnterprisePurpose $purpose, EnterpriseInventoryKit $kit, array $pair, bool $rebuild = false): void
    {
        $alias = sprintf(
            'ent-%s-%03d.%s',
            strtolower(str_replace('_', '-', $purpose->code)),
            $kit->sequence,
            $purpose->dns_alias_suffix
        );

        // F-P-19-13: a rebuild captures a NEW contract version
        // (max existing + 1, the same rule the assignment snapshot
        // rotation uses) instead of stamping version 1 again — multiple
        // v1 snapshot sets for one kit made "latest by contract_version
        // desc" nondeterministic. A first build still lands on v1.
        $contractVersion = (int) (EnterpriseKitContractSnapshot::where('kit_id', $kit->id)->max('contract_version') ?? 0) + 1;
        DB::transaction(function () use ($purpose, $kit, $pair, $alias, $rebuild, $contractVersion) {
            $roles = [EnterpriseInventoryNode::ROLE_PRIMARY, EnterpriseInventoryNode::ROLE_BACKUP];
            foreach ($pair as $i => $rule) {
                $role = $roles[$i];
                $server = $this->createNodeServer($purpose, $kit, $rule, $role, $alias);
                if ($rebuild) {
                    $invNode = EnterpriseInventoryNode::where('kit_id', $kit->id)->where('node_role', $role)->first();
                    if (!$invNode) {
                        // F-P-19-12: a missing node row is damaged
                        // data, not a code error — fail the build with
                        // a business-readable message instead of an
                        // Error on a null property write.
                        throw new EnterpriseKitBuildException("kit {$kit->id} is missing its {$role} inventory node row; cannot rebuild from incomplete data");
                    }
                    $invNode->server_id = $server->id;
                    $invNode->port = $rule->public_entry_port;
                    $invNode->landing_port = $rule->target_port;
                    $invNode->dns_alias = $alias;
                    $invNode->save();
                } else {
                    EnterpriseInventoryNode::create([
                        'kit_id' => $kit->id,
                        'server_id' => $server->id,
                        'node_role' => $role,
                        'port' => $rule->public_entry_port,
                        'landing_port' => $rule->target_port,
                        'dns_alias' => $alias,
                    ]);
                }
                $this->captureSnapshot($purpose, $kit, $server, $rule, $alias, $contractVersion);
            }
            $kit->current_contract_version = $contractVersion;
            $kit->save();
        });

        if (!$this->dns->ensureAlias($alias, (string) $purpose->entry_host)) {
            EnterpriseInventoryAlert::raise($purpose->id, $kit->id, EnterpriseInventoryAlert::TYPE_DNS_ALIAS_PENDING, "DNS alias {$alias} -> {$purpose->entry_host} is pending manual creation");
            EnterpriseInventoryLog::record($kit->id, 'kit.dns_pending', $alias);
        }

        // ENT-R1 deploy-gate condition (GPT R3): materializeNodes is
        // also called from inside open transactions that already hold
        // the kit row lock (attachRules' confirm transaction, and
        // buildKit nested in the replenishment transaction). In that
        // context the state change goes through the Locked entry —
        // the Cache-lock-taking transition() must never be reached
        // while a kit row lock is held.
        if (\Illuminate\Support\Facades\DB::transactionLevel() > 0) {
            $locked = EnterpriseInventoryKit::lockForUpdate()->find($kit->id) ?? $kit;
            $this->inventory->transitionInLock($locked, EnterpriseInventoryKit::STATUS_VERIFYING, 'kit.verifying', 'nodes materialized');
        } else {
            $this->inventory->transition($kit, EnterpriseInventoryKit::STATUS_VERIFYING, 'kit.verifying', 'nodes materialized');
        }
        $this->verifyKit($kit);
    }

    public function verifyKit(EnterpriseInventoryKit $kit): void
    {
        // READY requires three consecutive full passes (health service).
        // A failed attempt usually means the agent has not picked up the
        // brand-new nodes yet, not that the kit is bad: retry failures
        // with increasing backoff instead of abandoning the kit to the
        // patrol. Passing attempts are never delayed.
        $health = app(EnterpriseInventoryHealthService::class);
        $backoff = array_map('intval', (array) config('suzu_enterprise.build_verify_backoff_seconds', [15, 30, 45, 60]));
        $maxAttempts = count($backoff) + 1;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $result = $health->verifyKit($kit->fresh(), 'full');
            if (!empty($result['deferred'])) {
                // F-P-19-14: a probe-lock DEFERRAL is neither a pass nor
                // a failure (ENT-PROBE-01) — it must not burn the build
                // verification budget as backoff retries. Stop here;
                // the kit stays VERIFYING and the patrol re-verifies.
                EnterpriseInventoryLog::record($kit->id, 'kit.verify.deferred', "build verification deferred at attempt {$attempt}/{$maxAttempts} (probe identity busy); not counted as a failure");
                return;
            }
            if ($kit->fresh()->status === EnterpriseInventoryKit::STATUS_READY) {
                return;
            }
            if ($result['ok']) {
                continue;
            }
            if ($attempt < $maxAttempts) {
                $delay = (int) ($backoff[$attempt - 1] ?? 0);
                EnterpriseInventoryLog::record($kit->id, 'kit.verify.retry', "build verification attempt {$attempt}/{$maxAttempts} failed; retrying in {$delay}s (agent sync may lag)");
                if ($delay > 0) {
                    sleep($delay);
                }
            }
        }
        // F-P-19-15: the loop ended without READY — write the terminal
        // conclusion (log + alert) instead of leaving only per-attempt
        // retry lines for the patrol to trip over.
        if ($kit->fresh()->status !== EnterpriseInventoryKit::STATUS_READY) {
            EnterpriseInventoryLog::record($kit->id, 'kit.verify.failed', "build verification exhausted {$maxAttempts} attempts without reaching READY; kit remains VERIFYING for patrol");
            EnterpriseInventoryAlert::raise($kit->purpose_id, $kit->id, EnterpriseInventoryAlert::TYPE_KIT_VERIFY_FAILED, "Kit #{$kit->id} did not reach READY after {$maxAttempts} build verification attempts; left VERIFYING for patrol");
        }
    }

    /** Materialize a stock server with the entry alias selected by the caller. */
    public function createNodeServer(EnterprisePurpose $purpose, EnterpriseInventoryKit $kit, EnterpriseInventoryRule $rule, string $role, string $alias): Server
    {
        // R05: kit nodes are a node-assignment write path. The purpose's
        // configured machine must still be a landing machine at build
        // time — checked under the machine row lock (this runs inside
        // buildKit()'s transaction), so a purpose pointing at a machine
        // that has since become a relay machine fails the build loudly
        // instead of silently parking stock nodes on a relay machine.
        MachineRoleService::assertAssignableLocked((int) $purpose->machine_id);
        MachineExclusivityGuard::assertNotFulfillmentMachine((int) $purpose->machine_id, 'kit builder');

        $isPrimary = $role === EnterpriseInventoryNode::ROLE_PRIMARY;
        $name = sprintf('[STOCK] %s %s #%03d', $purpose->name, $isPrimary ? '主线' : '备线', $kit->sequence);
        $settings = $purpose->protocol === EnterprisePurpose::PROTOCOL_SW1
            ? $this->sw1Settings($alias)
            : $this->realitySettings();

        $server = Server::create([
            'type' => Server::TYPE_VLESS,
            'name' => $name,
            'host' => $alias,
            'port' => (string) $rule->public_entry_port,
            'server_port' => $rule->target_port,
            'group_ids' => [(string) $kit->stock_group_id],
            'machine_id' => $purpose->machine_id,
            'show' => false,
            'enabled' => true,
            'rate' => 1,
            'sort' => $isPrimary ? self::SORT_PRIMARY : self::SORT_BACKUP,
            'protocol_settings' => $settings,
            'cert_config' => $purpose->protocol === EnterprisePurpose::PROTOCOL_SW1
                ? $this->sw1CertConfig($alias)
                : null,
        ]);

        if ($purpose->protocol === EnterprisePurpose::PROTOCOL_SW1) {
            SuzuNodeProfile::create([
                'server_id' => $server->id,
                'profile_code' => 'sw1',
                'schema_version' => 1,
                'relay_policy' => 'required',
                'rollout_stage' => 'production',
                'client_policy' => 'standard',
                'udp_enabled' => false,
            ]);
        }
        return $server;
    }

    private function realitySettings(): array
    {
        $keypair = sodium_crypto_box_keypair();
        $encode = fn(string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        return [
            'tls' => 2,
            'flow' => 'xtls-rprx-vision',
            'network' => 'tcp',
            'network_settings' => null,
            'tls_settings' => ['server_name' => null, 'allow_insecure' => false],
            'reality_settings' => [
                // F-P-19-16: camouflage target + uTLS fingerprint are
                // deployment parameters (config suzu_enterprise.*), so
                // every kit of a deployment no longer has to share one
                // source-frozen Reality fingerprint.
                'server_name' => (string) config('suzu_enterprise.reality_server_name', 'www.icloud.com'),
                'server_port' => '443',
                'public_key' => $encode(sodium_crypto_box_publickey($keypair)),
                'private_key' => $encode(sodium_crypto_box_secretkey($keypair)),
                'short_id' => bin2hex(random_bytes(8)),
                'allow_insecure' => false,
            ],
            'utls' => ['enabled' => true, 'fingerprint' => (string) config('suzu_enterprise.reality_utls_fingerprint', 'chrome')],
            'multiplex' => ['enabled' => false],
            'encryption' => null,
        ];
    }

    /**
     * Production-shaped SW1 cert_config. The agent's DNS-01 issuance
     * reads domain / dns_provider / dns_env / email; the shape this
     * builder used to emit (['cert_mode' => 'dns', 'domain_name' => …])
     * was silently unusable — the first TRADE kits only got working
     * certificates after their configs were repaired by hand.
     *
     * D-P1-03: the credential is no longer cloned from other nodes.
     * BF-B: CertCredentialReference::newNodeCertConfig picks the
     * flow — with central issuance enabled the kit gets a centrally
     * managed content config with no DNS-01 credential at all (the
     * panel issues and delivers the certificate); otherwise the
     * D-P1-03 per-node minted token shape (or no dns_env at all
     * when minting is unavailable — never another node's credential).
     */
    private function sw1CertConfig(string $alias): array
    {
        return \App\Services\CertCredentialReference::newNodeCertConfig($alias);
    }

    private function sw1Settings(string $alias): array
    {
        return [
            'tls' => 1,
            'flow' => null,
            'network' => 'ws',
            'network_settings' => [
                // F-P-19-17: the SW1 WS path comes from the single
                // configured value shared with the health check and
                // the snapshot (config suzu_enterprise.sw1_ws_path).
                'path' => (string) config('suzu_enterprise.sw1_ws_path', '/SuzuWebSocket'),
                'headers' => ['Host' => $alias],
            ],
            'tls_settings' => ['server_name' => $alias, 'allow_insecure' => false],
            'reality_settings' => null,
            'utls' => ['enabled' => true, 'fingerprint' => 'chrome'],
            'multiplex' => ['enabled' => false],
            'encryption' => null,
        ];
    }

    public function captureSnapshot(EnterprisePurpose $purpose, EnterpriseInventoryKit $kit, Server $server, EnterpriseInventoryRule $rule, string $alias, ?int $contractVersion = null): void
    {
        $settings = $server->protocol_settings ?? [];
        $isSw1 = $purpose->protocol === EnterprisePurpose::PROTOCOL_SW1;
        // F-P-19-13: callers that materialize a kit pass the version
        // they computed for the whole build; a standalone capture keeps
        // the historical v1 behaviour.
        EnterpriseKitContractSnapshot::create([
            'kit_id' => $kit->id,
            'server_id' => $server->id,
            'contract_version' => $contractVersion ?? 1,
            'entry_address' => $alias,
            'entry_port' => $rule->public_entry_port,
            'protocol' => $purpose->protocol,
            // F-P-19-18: '' is the NOT-NULL column's explicit
            // "not yet bound" sentinel (the uuid column is string NOT
            // NULL in the creating migration, so null is not storable
            // without a schema change); the per-user credential is
            // bound at assignment (contract v2). Readers must treat
            // '' as UNBOUND, never as a real credential value.
            'uuid' => '', // per-user credential by panel design; bound at assignment (contract v2)
            'short_id' => $isSw1 ? null : ($settings['reality_settings']['short_id'] ?? null),
            'sni' => $isSw1 ? ($settings['tls_settings']['server_name'] ?? null) : ($settings['reality_settings']['server_name'] ?? null),
            'public_key' => $isSw1 ? null : ($settings['reality_settings']['public_key'] ?? null),
            'ws_path' => $isSw1 ? (string) config('suzu_enterprise.sw1_ws_path', '/SuzuWebSocket') : null,
            'service_name' => null,
            'target_ip' => $rule->target_ip,
            'target_port' => $rule->target_port,
            'dns_alias' => $alias,
            'revision' => 1,
            'captured_at' => now(),
        ]);
    }

    private function alertRuleStock(EnterprisePurpose $purpose): void
    {
        $remaining = EnterpriseInventoryRule::where('purpose_id', $purpose->id)
            ->where('provider', $purpose->entry_provider)
            ->where('status', EnterpriseInventoryRule::STATUS_READY)
            ->whereNull('kit_id')
            ->count();
        if ($remaining === 0) {
            EnterpriseInventoryAlert::raise($purpose->id, null, EnterpriseInventoryAlert::TYPE_RULE_STOCK_EMPTY, "Purpose {$purpose->code} has no READY entry rules left; instant delivery paused for this SKU");
        } else {
            EnterpriseInventoryAlert::raise($purpose->id, null, EnterpriseInventoryAlert::TYPE_RULE_STOCK_LOW, "Purpose {$purpose->code} has only {$remaining} READY entry rule(s) left; a kit needs a pair");
        }
        EnterpriseInventoryLog::record(null, 'kit.rules_unavailable', "purpose {$purpose->code} remaining READY rules: {$remaining}");
    }
}

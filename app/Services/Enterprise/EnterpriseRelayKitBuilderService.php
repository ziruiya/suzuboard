<?php

namespace App\Services\Enterprise;

use App\Models\EnterpriseEntryBinding as Binding;
use App\Models\EnterpriseInventoryKit as Kit;
use App\Models\EnterpriseInventoryLog;
use App\Models\EnterpriseInventoryNode as Node;
use App\Models\EnterpriseInventoryRule as InventoryRule;
use App\Models\EnterpriseKitContractSnapshot as Snapshot;
use App\Models\EnterprisePurpose;
use App\Models\RelayRule;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\ServerMachine;
use App\Services\Relay\RelayRuleService;
use App\Services\Relay\RelayValidationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class EnterpriseRelayKitBuilderService
{
    private const TERMINAL = [Binding::STATUS_COMPLETE, Binding::STATUS_FAILED];

    public function __construct(
        private EnterpriseRelayTemplateResolver $templates,
        private EnterpriseInventoryService $inventory,
        private EnterpriseKitBuilderService $builder,
        private EnterpriseRelayMigrationService $migration,
        private RelayRuleService $relayRules,
        private EnterpriseRelayDnsService $dns,
    ) {
    }

    public function buildRelayKit(EnterprisePurpose $purpose, string $reason = 'replenish'): Kit
    {
        try {
            return DB::transaction(fn () => $this->createKit($purpose, $reason));
        } catch (RelayValidationException $e) {
            throw new EnterpriseKitBuildException($e->getMessage(), 0, $e);
        }
    }

    private function createKit(EnterprisePurpose $purpose, string $reason): Kit
    {
        $purpose = EnterprisePurpose::lockForUpdate()->findOrFail($purpose->id);
        $template = $this->templates->forPurpose($purpose);
        if (!$template) {
            throw new EnterpriseKitBuildException("No consistent relay template for {$purpose->code}");
        }

        $relayIds = array_column($template, 'machine_id');
        // Lock the landing and relay machines in a stable order across purposes.
        $machines = ServerMachine::whereIn('id', [...$relayIds, $purpose->machine_id])
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $target = trim((string) $machines->get($purpose->machine_id)?->public_address);
        if ($target === '') {
            throw new EnterpriseKitBuildException("Missing landing public address for {$purpose->code}");
        }
        $targets = InventoryRule::where('purpose_id', $purpose->id)->where('provider', 'relay')
            ->distinct()->pluck('target_ip')->all();
        if ($targets !== [] && $targets !== [$target]) {
            throw new EnterpriseKitBuildException("Relay inventory targets disagree with the landing address for {$purpose->code}");
        }
        foreach ($relayIds as $id) {
            $machine = $machines->get($id);
            if (!$machine || (int) $machine->relay_rules_limit - RelayRule::where('machine_id', $id)->count() < 2) {
                throw new EnterpriseKitBuildException("Relay machine {$id} has fewer than two free rule slots");
            }
        }

        $sequence = $this->inventory->nextSequence($purpose->id);
        // F-P-19-30: same [STOCK] naming system as the legacy builder —
        // zero-padded #%03d there and here.
        $groupName = sprintf('[STOCK] ENT-%s-#%03d', $purpose->code, $sequence);
        if (ServerGroup::where('name', $groupName)->exists()) {
            throw new EnterpriseKitBuildException("Stock group already exists: {$groupName}");
        }
        $group = new ServerGroup();
        $group->name = $groupName;
        $group->save();
        $kit = Kit::create([
            'purpose_id' => $purpose->id,
            'stock_group_id' => $group->id,
            'sequence' => $sequence,
            'status' => Kit::STATUS_BUILDING,
            'build_reason' => $reason,
        ]);
        $ingress = EnterpriseRelayMigrationService::ingressPort($kit->id);
        if ($ingress > 65535
            || RelayRule::whereIn('machine_id', $relayIds)->where('listen_port', $ingress)->exists()
            || Binding::whereIn('relay_machine_id', $relayIds)->where('ingress_port', $ingress)->exists()) {
            throw new EnterpriseKitBuildException("Ingress port {$ingress} is unavailable for kit {$kit->id}");
        }

        $backupPort = $this->nextLandingPair((int) $purpose->machine_id);
        $stem = sprintf('ent-%s-%03d', strtolower(str_replace('_', '-', $purpose->code)), $sequence);
        foreach ($template as $role => $identity) {
            $alias = $stem . $identity['alias_letter'] . '.' . $purpose->dns_alias_suffix;
            $primary = $role === Node::ROLE_PRIMARY;
            $landing = $backupPort + (int) $primary;
            $inventoryRule = InventoryRule::create([
                'purpose_id' => $purpose->id,
                'kit_id' => $kit->id,
                'node_role' => $role,
                'provider' => 'relay',
                // F-P-19-28 (clarified): rule_slot is NOT the pair
                // discriminator — the pair is distinguished by
                // node_role (primary/backup), and rule_slot keeps its
                // schema default (1) for both relay rules, matching
                // the migration default and the existing test
                // contract. No consumer reads rule_slot to tell the
                // pair apart.
                'rule_slot' => 1,
                'public_entry_port' => $ingress,
                'target_ip' => $target,
                'target_port' => $landing,
                'status' => InventoryRule::STATUS_IN_USE,
            ]);
            $server = $this->builder->createNodeServer($purpose, $kit, $inventoryRule, $role, $alias);
            $node = Node::create([
                'kit_id' => $kit->id,
                'server_id' => $server->id,
                'node_role' => $role,
                'port' => $ingress,
                'landing_port' => $landing,
                'dns_alias' => $alias,
            ]);
            $binding = Binding::create([
                'kit_id' => $kit->id,
                'node_role' => $role,
                'inventory_node_id' => $node->id,
                'inventory_rule_id' => $inventoryRule->id,
                'server_id' => $server->id,
                'relay_machine_id' => $identity['machine_id'],
                'ingress_port' => $ingress,
                'dns_alias' => $alias,
                'legacy_dns_alias' => $stem . '.' . $purpose->dns_alias_suffix,
                'status' => Binding::STATUS_PENDING,
            ]);
            $rule = $this->relayRules->create($machines[$identity['machine_id']], [
                'name' => $this->migration->ruleName($kit, $role),
                'transport' => 'tcp',
                'listen_ip' => '0.0.0.0',
                'listen_port' => $ingress,
                'target_type' => RelayRule::TARGET_NODE,
                'target_node_id' => $server->id,
            ], 'system', null);
            $binding->update(['relay_rule_id' => $rule->id, 'status' => Binding::STATUS_RULE_CREATED]);
            $inventoryRule->update(['relay_rule_id' => $rule->id, 'provider_rule_ref' => $rule->rule_code]);
            $this->builder->captureSnapshot($purpose, $kit, $server, $inventoryRule, $alias);
        }
        $kit->update(['current_contract_version' => 1]);
        EnterpriseInventoryLog::record($kit->id, 'kit.built',
            "Relay machines " . implode('/', $relayIds) . ", ingress {$ingress}, landing {$backupPort}/" . ($backupPort + 1));
        return $kit;
    }

    private function nextLandingPair(int $machineId): int
    {
        $servers = Server::where('machine_id', $machineId);
        $entPorts = Node::whereIn('server_id', (clone $servers)->select('id'))->pluck('landing_port');
        $used = array_fill_keys($servers->pluck('server_port')->merge($entPorts)->map(fn ($port) => (int) $port)->all(), true);
        // F-P-19-29: the landing port window is a deployment
        // parameter (config suzu_enterprise.relay_landing_port_*);
        // the defaults reproduce the historical 8501-9999 odd-pair
        // window exactly.
        $portBase = (int) config('suzu_enterprise.relay_landing_port_base', 8500);
        $portMax = (int) config('suzu_enterprise.relay_landing_port_max', 10000);
        $backup = (int) ($entPorts->max() ?? $portBase) + 1;
        if ($backup % 2 === 0) {
            $backup++;
        }
        for (; $backup + 1 < $portMax; $backup += 2) {
            if (!isset($used[$backup]) && !isset($used[$backup + 1])) {
                return $backup;
            }
        }
        throw new EnterpriseKitBuildException("No enterprise landing port pair available on machine {$machineId}");
    }

    public function advanceKit(Kit $kit): array
    {
        // Serialize DNS lookup/create and lifecycle progress across callers.
        $lock = Cache::lock("enterprise-relay-advance-{$kit->id}", 300);
        if (!$lock->acquire()) {
            return ['state' => 'busy'];
        }
        try {
            $result = $this->advanceBindings($kit->refresh());
        } finally {
            $lock->release();
        }
        if ($result['state'] === 'verifying') {
            try {
                $this->builder->verifyKit($kit);
                $this->inventory->refreshLevel($kit->purpose_id);
            } catch (\Throwable $e) {
                // F-P-19-31: catch \Throwable, not only \Exception —
                // an \Error from verifyKit previously escaped with no
                // kit-log trace for direct advanceKit() callers.
                EnterpriseInventoryLog::record($kit->id, 'kit.advance_error', $e->getMessage());
            }
            $result['state'] = $kit->refresh()->status === Kit::STATUS_READY ? 'ready' : 'verifying';
        }
        return $result;
    }

    private function advanceBindings(Kit $kit): array
    {
        $bindings = Binding::where('kit_id', $kit->id)->orderBy('id')->get();
        $outcomes = [];
        if ($bindings->isEmpty()) {
            return ['state' => 'noop', 'bindings' => []];
        }
        if ($bindings->contains('status', Binding::STATUS_FAILED)) {
            return ['state' => 'failed', 'bindings' => []];
        }
        if ($bindings->every(fn (Binding $binding) => $binding->status === Binding::STATUS_COMPLETE)) {
            if ($kit->status === Kit::STATUS_BUILDING) {
                // F-P-19-27: a BUILDING kit whose bindings are all
                // COMPLETE used to fall into 'noop' here — and the sweep
                // (advanceInFlightKits) never selected it either, so the
                // kit was a dead state outside every self-healing path
                // (the BUILDING -> VERIFYING transition in advanceDns
                // only fires inside the call that completes the LAST
                // binding; any state skew after that was permanent).
                // Heal it exactly the way advanceDns commits a final
                // completion: under a row lock, re-checked, in one
                // transaction with the transition.
                DB::transaction(function () use ($kit) {
                    $locked = Kit::lockForUpdate()->findOrFail($kit->id);
                    if ($locked->status === Kit::STATUS_BUILDING
                        && !Binding::where('kit_id', $kit->id)->where('status', '!=', Binding::STATUS_COMPLETE)->exists()) {
                        $this->inventory->transitionInLock($locked, Kit::STATUS_VERIFYING, 'kit.verifying', 'relay bindings complete (advance self-heal)');
                    }
                });
                $kit->refresh();
                return ['state' => $kit->status === Kit::STATUS_VERIFYING ? 'verifying' : 'noop', 'bindings' => []];
            }
            $state = match (true) {
                $kit->status === Kit::STATUS_READY => 'ready',
                $kit->status === Kit::STATUS_VERIFYING => 'verifying',
                default => 'noop',
            };
            return ['state' => $state, 'bindings' => []];
        }
        if (!in_array($kit->status, [Kit::STATUS_BUILDING, Kit::STATUS_VERIFYING], true)) {
            return ['state' => 'noop', 'bindings' => []];
        }

        $newFailure = false;
        foreach ($bindings as $binding) {
            $outcome = $this->advanceToDns($kit, $binding);
            $outcomes[$binding->node_role] = $outcome;
            $newFailure = $newFailure || $outcome === 'failed';
        }
        // Report new ACK/fact failures before any DNS writes this pass.
        if ($newFailure) {
            return ['state' => 'failed', 'bindings' => $outcomes];
        }
        foreach ($bindings->where('status', Binding::STATUS_SNAPSHOT_DONE) as $binding) {
            $outcomes[$binding->node_role] = $this->advanceDns($kit, $binding);
            if ($outcomes[$binding->node_role] === 'failed') {
                return ['state' => 'failed', 'bindings' => $outcomes];
            }
        }

        $state = match (true) {
            in_array('waiting_dns', $outcomes, true) => 'waiting_dns',
            in_array('waiting_ack', $outcomes, true) => 'waiting_ack',
            default => 'verifying',
        };
        return ['state' => $state, 'bindings' => $outcomes];
    }

    private function advanceToDns(Kit $kit, Binding $binding): string
    {
        if ($binding->status === Binding::STATUS_PENDING) {
            if (!$binding->relay_rule_id) {
                return 'waiting_ack';
            }
            $binding->update(['status' => Binding::STATUS_RULE_CREATED]);
        }
        if ($binding->status === Binding::STATUS_RULE_CREATED) {
            $ack = $this->migration->ruleAckState($binding);
            if ($ack['state'] === 'broken') {
                return $this->failBinding($binding, $ack['detail']);
            }
            if ($ack['state'] === 'pending') {
                return 'waiting_ack';
            }
            $binding->update(['status' => Binding::STATUS_APPLIED]);
        }
        // Check all bindings before the DNS phase, including those resuming a retry.
        if (in_array($binding->status, [Binding::STATUS_APPLIED, Binding::STATUS_SYNCED, Binding::STATUS_SNAPSHOT_DONE], true)
            && ($detail = $this->assertBindingFacts($kit, $binding)) !== null) {
            return $this->failBinding($binding, $detail);
        }
        if ($binding->status === Binding::STATUS_APPLIED) {
            $binding->update(['status' => Binding::STATUS_SYNCED]);
        }
        if ($binding->status === Binding::STATUS_SYNCED) {
            $binding->update(['status' => Binding::STATUS_SNAPSHOT_DONE]);
        }
        return match ($binding->status) {
            Binding::STATUS_COMPLETE => 'complete',
            Binding::STATUS_SNAPSHOT_DONE => 'waiting_dns',
            default => $this->failBinding($binding, 'Unrecognized relay binding status'),
        };
    }

    private function assertBindingFacts(Kit $kit, Binding $binding): ?string
    {
        $node = Node::find($binding->inventory_node_id);
        if (!$node || $node->kit_id !== (int) $kit->id || $node->node_role !== $binding->node_role
            || $node->server_id !== $binding->server_id || $node->dns_alias !== $binding->dns_alias
            || $node->port !== $binding->ingress_port || $node->landing_port <= 0) {
            return 'Inventory node disagrees with binding';
        }

        $purpose = $kit->purpose()->first();
        $target = trim((string) ServerMachine::find($purpose?->machine_id)?->public_address);
        $inventoryRule = InventoryRule::find($binding->inventory_rule_id);
        if (!$inventoryRule || $inventoryRule->kit_id !== (int) $kit->id || $inventoryRule->purpose_id !== $kit->purpose_id
            || $inventoryRule->node_role !== $binding->node_role || $inventoryRule->provider !== 'relay'
            || $inventoryRule->public_entry_port !== $binding->ingress_port
            || $inventoryRule->relay_rule_id !== $binding->relay_rule_id || $target === ''
            || $inventoryRule->target_ip !== $target || $inventoryRule->target_port !== $node->landing_port) {
            return 'Inventory rule disagrees with binding or landing machine';
        }

        $server = Server::find($binding->server_id);
        if (!$server || $server->host !== $binding->dns_alias || (int) $server->port !== $binding->ingress_port
            || (int) $server->server_port !== $node->landing_port || $server->machine_id !== $purpose->machine_id) {
            return 'Server disagrees with binding or landing node';
        }

        $relayRule = RelayRule::find($binding->relay_rule_id);
        if (!$relayRule || (int) $relayRule->machine_id !== $binding->relay_machine_id
            || (int) $relayRule->listen_port !== $binding->ingress_port || $relayRule->target_type !== RelayRule::TARGET_NODE
            || (int) $relayRule->target_node_id !== $binding->server_id
            || $relayRule->target_host !== $inventoryRule->target_ip
            || (int) $relayRule->target_port !== (int) $inventoryRule->target_port) {
            return 'Relay rule disagrees with binding';
        }

        $snapshot = Snapshot::where('kit_id', $kit->id)->where('contract_version', $kit->current_contract_version)
            ->where('server_id', $binding->server_id)->first();
        if (!$snapshot || $snapshot->entry_address !== $binding->dns_alias || $snapshot->entry_port !== $binding->ingress_port
            || $snapshot->dns_alias !== $binding->dns_alias || $snapshot->target_ip !== $inventoryRule->target_ip
            || $snapshot->target_port !== $inventoryRule->target_port) {
            return 'Current contract snapshot disagrees with binding or inventory rule';
        }

        return null;
    }

    private function advanceDns(Kit $kit, Binding $binding): string
    {
        if (($detail = $this->assertBindingFacts($kit, $binding)) !== null) {
            return $this->failBinding($binding, $detail);
        }

        try {
            $ip = $this->dnsTarget($binding);
            if ($ip === null) {
                return $this->failBinding($binding, 'No consistent relay A record target');
            }
            $records = $this->dns->findRecords($binding->dns_alias);
            if (count($records) > 1) {
                return $this->failBinding($binding, 'Multiple DNS records occupy the binding alias');
            }
            $record = $records[0] ?? null;
            if ($record === null) {
                $created = $this->dns->createA($binding->dns_alias, $ip);
                $record = $this->dns->getRecord($created['id']);
                if (($record['id'] ?? null) !== $created['id']) {
                    return $this->failBinding($binding, 'Created DNS record could not be confirmed by ID');
                }
            }
            if (empty($record['id']) || ($record['type'] ?? null) !== 'A'
                || ($record['name'] ?? null) !== $binding->dns_alias || ($record['content'] ?? null) !== $ip) {
                return $this->failBinding($binding, 'DNS record conflicts with the expected binding A record');
            }
        } catch (ConnectionException | RuntimeException $e) {
            $binding->update(['last_error' => $e->getMessage()]);
            return 'waiting_dns';
        }

        // Commit the last completion and the kit transition together so a
        // restarted sweep cannot miss a BUILDING kit with completed DNS.
        DB::transaction(function () use ($kit, $binding, $record) {
            $locked = Kit::lockForUpdate()->findOrFail($kit->id);
            $binding->update(['status' => Binding::STATUS_COMPLETE, 'dns_record_id' => $record['id'], 'last_error' => null]);
            if ($locked->status === Kit::STATUS_BUILDING
                && !Binding::where('kit_id', $kit->id)->where('status', '!=', Binding::STATUS_COMPLETE)->exists()) {
                $this->inventory->transitionInLock($locked, Kit::STATUS_VERIFYING, 'kit.verifying', 'relay bindings complete');
            }
        });
        return 'complete';
    }

    private function dnsTarget(Binding $binding): ?string
    {
        $configured = trim((string) $binding->relayMachine?->public_address);
        $references = Binding::where('node_role', $binding->node_role)
            ->where('relay_machine_id', $binding->relay_machine_id)
            ->where('dns_alias', '!=', $binding->dns_alias)
            ->where('status', Binding::STATUS_COMPLETE)
            ->whereHas('kit', fn ($query) => $query->where('status', '!=', Kit::STATUS_RETIRED))
            ->orderBy('id')->pluck('dns_alias')->unique();
        $ips = [];
        $malformed = false;
        foreach ($references as $alias) {
            $record = $this->dns->findRecord($alias, 'A');
            if ($record === null) {
                continue;
            }
            $ip = $record['content'] ?? null;
            if (($record['name'] ?? null) !== $alias || ($record['type'] ?? null) !== 'A'
                || !is_string($ip) || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $malformed = true;
                continue;
            }
            $ips[$ip] = $ip;
        }

        if ($references->isEmpty()) {
            // Bootstrap (F-P-19-35): this is the first binding for this
            // machine+role, so no COMPLETE reference exists yet. The relay
            // machine's own configured public address is the only
            // authoritative source; use it directly when it is a valid
            // IPv4 address, otherwise fail (advanceDns reports it as
            // "No consistent relay A record target").
            return filter_var($configured, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? $configured : null;
        }

        if ($malformed || count($ips) !== 1) {
            return null;
        }
        $ip = reset($ips);
        return $configured === '' || $configured === $ip ? $ip : null;
    }

    private function failBinding(Binding $binding, string $detail): string
    {
        $binding->update(['status' => Binding::STATUS_FAILED, 'last_error' => $detail]);
        return 'failed';
    }

    public function advanceInFlightKits(int $limit = 5): array
    {
        $counts = array_fill_keys(['ready', 'verifying', 'waiting_ack', 'waiting_dns', 'failed', 'busy', 'noop', 'error'], 0);
        $kits = Kit::whereIn('status', [Kit::STATUS_BUILDING, Kit::STATUS_VERIFYING])
            ->where(function ($query) {
                $query->whereIn('id', Binding::whereNotIn('status', self::TERMINAL)->select('kit_id'))
                    ->orWhere(function ($query) {
                        // F-P-19-27: the all-COMPLETE branch must also
                        // select BUILDING kits, not only VERIFYING ones —
                        // a BUILDING kit with every binding COMPLETE was
                        // never picked up by the sweep and could never
                        // reach VERIFYING.
                        $query->whereIn('status', [Kit::STATUS_BUILDING, Kit::STATUS_VERIFYING])
                            ->whereIn('id', Binding::where('status', Binding::STATUS_COMPLETE)->select('kit_id'))
                            ->whereNotIn('id', Binding::where('status', '!=', Binding::STATUS_COMPLETE)->select('kit_id'));
                    });
            })
            ->orderBy('created_at')->orderBy('id')->limit($limit)->get();
        foreach ($kits as $kit) {
            try {
                $counts[$this->advanceKit($kit)['state']]++;
            } catch (\Throwable $e) {
                EnterpriseInventoryLog::record($kit->id, 'kit.advance_error', $e->getMessage());
                $counts['error']++;
            }
        }
        return $counts;
    }
}

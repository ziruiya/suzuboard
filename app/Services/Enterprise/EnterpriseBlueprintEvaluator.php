<?php

namespace App\Services\Enterprise;

use App\Models\EnterpriseEntryBinding as Binding;
use App\Models\EnterpriseInventoryKit as Kit;
use App\Models\EnterpriseInventoryNode as Node;
use App\Models\EnterpriseInventoryRule as InventoryRule;
use App\Models\EnterpriseKitContractSnapshot;
use App\Models\EnterpriseMigrationStep;
use App\Models\EnterprisePurpose;
use App\Models\RelayRule;
use App\Models\Server;
use App\Models\ServerMachine;
use Illuminate\Support\Collection;

class EnterpriseBlueprintEvaluator
{
    public const COMPLETE = 'COMPLETE';
    public const IN_PROGRESS = 'IN_PROGRESS';
    public const INCOMPLETE = 'INCOMPLETE';

    private const ROLES = [Node::ROLE_PRIMARY, Node::ROLE_BACKUP];

    private const INTERMEDIATE = [
        Binding::STATUS_PENDING, Binding::STATUS_RULE_CREATED, Binding::STATUS_APPLIED,
        Binding::STATUS_SYNCED, Binding::STATUS_SNAPSHOT_DONE,
    ];

    public function __construct(
        private EnterpriseInventoryService $inventory,
        private EnterpriseRelayMigrationService $migration,
        private ?EnterpriseRelayTemplateResolver $templates = null,
    ) {
    }

    public static function kitMigrated(Kit $kit): bool
    {
        return Binding::where('kit_id', $kit->id)->exists()
            || EnterpriseMigrationStep::where('subject_type', 'kit')
                ->where('subject_id', $kit->id)->exists();
    }

    public static function purposeMigrated(EnterprisePurpose $purpose): bool
    {
        // F-P-18-25: constant query count (kit ids + two exists probes)
        // instead of 2 exists queries PER kit (N+1).
        $kitIds = $purpose->kits()->pluck('id');
        if ($kitIds->isEmpty()) {
            return false;
        }

        return Binding::whereIn('kit_id', $kitIds)->exists()
            || EnterpriseMigrationStep::where('subject_type', 'kit')
                ->whereIn('subject_id', $kitIds)->exists();
    }

    public function evaluate(EnterprisePurpose $purpose): array
    {
        $kits = Kit::where('purpose_id', $purpose->id)->orderBy('id')->get();
        $allBindings = Binding::whereIn('kit_id', $kits->modelKeys())->get();
        $migrated = self::purposeMigrated($purpose);
        $kitsById = $kits->keyBy('id');
        $bindings = $allBindings->filter(
            fn (Binding $binding) => $kitsById[$binding->kit_id]->status !== Kit::STATUS_RETIRED
        );
        $byKit = $bindings->groupBy('kit_id');
        $conflictedKits = $this->kitsReferencedByForeignBindings($kits->modelKeys());

        $stock = array_fill_keys([
            'ready', 'ready_nominal', 'held_reserved', 'assigned', 'in_transit',
            'in_transit_legal', 'in_transit_stale', 'in_transit_illegal',
            'quarantined', 'retired_excluded',
        ], 0);
        $details = [];
        $reasons = [];
        if (!$purpose->machine_id || !$purpose->protocol || !$purpose->entry_provider || !$purpose->dns_alias_suffix) {
            $reasons[] = 'PURPOSE_FIELDS_MISSING';
        }
        $verdict = $reasons ? self::INCOMPLETE : self::COMPLETE;
        $staleBefore = now()->subHours(24);

        foreach ($kits as $kit) {
            $bindingConflict = isset($conflictedKits[$kit->id]);
            if ($kit->status === Kit::STATUS_RETIRED) {
                $stock['retired_excluded']++;
                if ($bindingConflict) {
                    $reasons[] = 'KIT_BINDING_CONFLICT';
                    $verdict = self::INCOMPLETE;
                }
                continue;
            }

            // Purpose migration includes any migrated kit, including this one.
            $kitBindings = $byKit->get($kit->id, collect());
            $detail = $this->evaluateKit($purpose, $kit, $migrated, $kitBindings, $bindingConflict);
            $details[$kit->id] = $detail;

            $bucket = match ($kit->status) {
                Kit::STATUS_READY => 'ready_nominal',
                Kit::STATUS_HELD, Kit::STATUS_RESERVED => 'held_reserved',
                Kit::STATUS_ASSIGNED, Kit::STATUS_ASSIGNED_LEGACY, Kit::STATUS_GRACE_HELD => 'assigned',
                Kit::STATUS_BUILDING, Kit::STATUS_VERIFYING => 'in_transit',
                Kit::STATUS_QUARANTINED => 'quarantined',
                default => null,
            };
            if ($bucket !== null) {
                $stock[$bucket]++;
            }
            if ($bucket === 'ready_nominal' && $detail['verdict'] === self::COMPLETE) {
                $stock['ready']++;
            }
            if ($bucket === 'in_transit') {
                $transitBucket = match (true) {
                    (bool) $kit->created_at?->lt($staleBefore) => 'in_transit_stale',
                    $detail['verdict'] === self::INCOMPLETE => 'in_transit_illegal',
                    default => 'in_transit_legal',
                };
                $stock[$transitBucket]++;
            }
            array_push($reasons, ...$detail['reasons']);
            if ($detail['verdict'] === self::INCOMPLETE || $verdict === self::COMPLETE) {
                $verdict = $detail['verdict'];
            }
        }

        if ($details === []) {
            $verdict = self::INCOMPLETE;
            $reasons[] = 'NO_EFFECTIVE_KITS';
        }
        $reasons = array_values(array_unique($reasons));
        sort($reasons, SORT_STRING);

        return [
            'purpose_id' => (int) $purpose->id,
            'code' => (string) $purpose->code,
            'structure' => ['verdict' => $verdict, 'reasons' => $reasons, 'kits' => $details],
            'stock' => $stock,
            'eligibility' => $this->eligibility($purpose, $verdict, $migrated, $bindings, $stock),
        ];
    }

    /** @return array<int, true> */
    private function kitsReferencedByForeignBindings(array $kitIds): array
    {
        $nodeOwners = Node::whereIn('kit_id', $kitIds)->pluck('kit_id', 'id');
        $ruleOwners = InventoryRule::whereIn('kit_id', $kitIds)->pluck('kit_id', 'id');
        $foreignBindings = Binding::whereNotIn('kit_id', $kitIds)
            ->where(fn ($query) => $query->whereIn('inventory_node_id', $nodeOwners->keys())
                ->orWhereIn('inventory_rule_id', $ruleOwners->keys()))
            ->get(['inventory_node_id', 'inventory_rule_id']);

        $conflicts = [];
        foreach ($foreignBindings as $binding) {
            foreach ([$nodeOwners->get($binding->inventory_node_id), $ruleOwners->get($binding->inventory_rule_id)] as $kitId) {
                if ($kitId !== null) {
                    $conflicts[$kitId] = true;
                }
            }
        }

        return $conflicts;
    }

    public function buildGate(EnterprisePurpose $purpose): array
    {
        $structure = $this->evaluate($purpose)['structure'];

        return [
            'passes' => !in_array('PURPOSE_FIELDS_MISSING', $structure['reasons'], true)
                && !in_array(self::INCOMPLETE, array_column($structure['kits'], 'verdict'), true),
            'verdict' => $structure['verdict'],
            'reasons' => $structure['reasons'],
        ];
    }

    public static function summary(EnterprisePurpose $purpose, array $structure): string
    {
        return "Purpose {$purpose->code} blueprint {$structure['verdict']}: " . implode(', ', $structure['reasons']);
    }

    /** @param Collection<int, Binding> $bindings */
    private function evaluateKit(EnterprisePurpose $purpose, Kit $kit, bool $migrated, Collection $bindings, bool $bindingConflict): array
    {
        $building = $kit->status === Kit::STATUS_BUILDING;
        $nodes = Node::where('kit_id', $kit->id)->get();
        $nodesByRole = $nodes->keyBy('node_role');
        $rolesValid = $nodes->count() === $nodesByRole->count()
            && $nodes->every(fn (Node $node) => in_array($node->node_role, self::ROLES, true));
        $nodesComplete = $rolesValid && $nodes->count() === 2;
        $serverIds = $nodes->pluck('server_id');
        $serversValid = !$serverIds->contains(fn ($id) => !$id)
            && $serverIds->unique()->count() === $nodes->count()
            && Server::whereIn('id', $serverIds)->count() === $nodes->count();

        $checks = [];
        $hard = [];
        $progress = [];
        if (!$migrated) {
            $ruleRoles = $kit->rules()->pluck('node_role');
            $nodesHaveRules = $nodes->every(fn (Node $node) => $ruleRoles->containsStrict($node->node_role));
            if (!$rolesValid || !$serversValid || !$nodesHaveRules || (!$building && !$nodesComplete)) {
                $hard[] = 'LEGACY_STRUCTURE_INCOMPLETE';
            }
        } else {
            $checks = [
                'C-01' => (int) $kit->purpose_id === (int) $purpose->id && (int) $kit->id > 0,
                'C-02' => $nodesComplete,
                'C-03' => $nodes->count() === 2 && $serversValid,
                'C-04' => $bindings->count() === 2 && $bindings->pluck('node_role')->unique()->count() === 2,
                'C-05' => $bindings->count() === 2,
                'C-06' => $bindings->count() === 2,
                'C-07' => $bindings->count() === 2,
                'C-08' => $bindings->count() === 2,
                'C-09' => $bindings->count() === 2,
                'C-10' => $bindings->count() <= 2,
                // F-P-18-23: target-port drift gets its OWN check bit
                // (C-11); it previously overwrote the C-08 alias bit.
                'C-11' => $bindings->count() === 2,
            ];
            if (!$checks['C-01']) {
                $hard[] = 'KIT_IDENTITY';
            }
            if (!$rolesValid || (!$building && !$nodesComplete)) {
                $hard[] = 'KIT_NODE_ROLES';
            }
            if (!$serversValid || (!$building && !$checks['C-03'])) {
                $hard[] = 'KIT_SERVER_INVALID';
            }
            if ($bindings->isEmpty() || (!$building && $bindings->count() < 2)) {
                $hard[] = 'KIT_BINDING_MISSING';
            }

            $referencedNodes = Node::whereIn('id', $bindings->pluck('inventory_node_id'))->get()->keyBy('id');
            $rules = InventoryRule::whereIn('id', $bindings->pluck('inventory_rule_id'))->get()->keyBy('id');
            $relayRules = RelayRule::whereIn('id', $bindings->pluck('relay_rule_id')->filter())->get()->keyBy('id');
            $snapshots = EnterpriseKitContractSnapshot::where('kit_id', $kit->id)
                ->where('contract_version', $kit->current_contract_version)->get()->keyBy('server_id');

            foreach ($bindings as $binding) {
                $node = $nodesByRole->get($binding->node_role);
                $referencedNode = $referencedNodes->get($binding->inventory_node_id);
                $rule = $rules->get($binding->inventory_rule_id);
                $relayRule = $relayRules->get($binding->relay_rule_id);
                $snapshot = $snapshots->get($binding->server_id);

                if (!$node || (int) $node->id !== (int) $binding->inventory_node_id) {
                    $checks['C-04'] = false;
                    $hard[] = 'KIT_BINDING_NODE_MISMATCH';
                }
                if ((string) $binding->status !== Binding::STATUS_COMPLETE) {
                    $checks['C-05'] = false;
                    if (in_array($binding->status, self::INTERMEDIATE, true)) {
                        $progress[] = 'KIT_BINDING_IN_PROGRESS';
                    } else {
                        $hard[] = 'KIT_BINDING_FAILED';
                    }
                }
                if (!$rule || (int) $rule->kit_id !== (int) $kit->id || (int) $rule->purpose_id !== (int) $purpose->id
                    || (string) $rule->node_role !== (string) $binding->node_role
                    || !$node || (int) $binding->server_id !== (int) $node->server_id) {
                    $checks['C-06'] = false;
                    $hard[] = 'KIT_BINDING_ATTRIBUTION';
                }
                if (!$relayRule) {
                    $checks['C-07'] = false;
                    if (!$building || $binding->relay_rule_id || $binding->status !== Binding::STATUS_PENDING) {
                        $hard[] = 'KIT_RULE_MISSING';
                    }
                } elseif (!$this->ruleMatches($kit, $binding, $relayRule, $rule)) {
                    $checks['C-07'] = false;
                    $hard[] = 'KIT_RULE_IDENTITY';
                }
                if (!$binding->dns_alias || !$node
                    || !in_array($node->dns_alias, [$binding->dns_alias, $binding->legacy_dns_alias], true)) {
                    $checks['C-08'] = false;
                    $hard[] = 'KIT_ALIAS_DRIFT';
                }
                if (!$rule || !$referencedNode || (int) $rule->target_port !== (int) $referencedNode->landing_port) {
                    $checks['C-11'] = false;
                    $hard[] = 'KIT_TARGET_PORT_DRIFT';
                }
                if (!$snapshot || (string) $snapshot->entry_address !== (string) $binding->dns_alias || (int) $snapshot->entry_port !== (int) $binding->ingress_port) {
                    $checks['C-09'] = false;
                    if (!$building || in_array($binding->status, [Binding::STATUS_SNAPSHOT_DONE, Binding::STATUS_COMPLETE], true)) {
                        $hard[] = 'KIT_SNAPSHOT_DRIFT';
                    }
                }
                if (!$referencedNode || !$rule || $referencedNode->kit_id !== (int) $kit->id || $rule->kit_id !== (int) $kit->id) {
                    $checks['C-10'] = false;
                }
            }
            if ($bindings->count() === 2 && $snapshots->count() !== 2) {
                $checks['C-09'] = false;
                if (!$building || $snapshots->count() > 2) {
                    $hard[] = 'KIT_SNAPSHOT_DRIFT';
                }
            }
            if (!$checks['C-10'] || $bindings->pluck('node_role')->unique()->count() !== $bindings->count()
                || $bindings->pluck('inventory_node_id')->unique()->count() !== $bindings->count()) {
                $checks['C-10'] = false;
                $hard[] = 'KIT_BINDING_CONFLICT';
            }
        }

        if ($bindingConflict) {
            $checks['C-10'] = false;
            $hard[] = 'KIT_BINDING_CONFLICT';
        }

        if ($building) {
            $progress[] = 'KIT_IN_TRANSIT';
        }
        $reasons = array_values(array_unique([...$hard, ...$progress]));
        sort($reasons, SORT_STRING);

        return [
            'status' => $kit->status,
            'track' => $migrated ? 'migrated' : 'legacy',
            'verdict' => $hard ? self::INCOMPLETE : ($progress ? self::IN_PROGRESS : self::COMPLETE),
            'checks' => $checks,
            'reasons' => $reasons,
        ];
    }

    private function ruleMatches(Kit $kit, Binding $binding, RelayRule $rule, ?InventoryRule $inventoryRule): bool
    {
        return $inventoryRule !== null
            && (int) $rule->machine_id === $binding->relay_machine_id
            && (int) $rule->listen_port === (int) $binding->ingress_port
            && (int) $rule->target_node_id === (int) $binding->server_id
            && $rule->target_type === RelayRule::TARGET_NODE
            && $rule->transport === 'tcp'
            && $rule->listen_ip === '0.0.0.0'
            && $rule->name === $this->migration->ruleName($kit, $binding->node_role)
            && $rule->target_host === $inventoryRule->target_ip
            && (int) $rule->target_port === $inventoryRule->target_port;
    }

    /** @param Collection<int, Binding> $bindings */
    private function eligibility(EnterprisePurpose $purpose, string $verdict, bool $migrated, Collection $bindings, array $stock): array
    {
        $capacity = !$migrated || $bindings->isNotEmpty();
        if ($migrated) {
            $hasPath = ($this->templates ?? app(EnterpriseRelayTemplateResolver::class))->forPurpose($purpose) !== null;
            foreach ($bindings->pluck('relay_machine_id')->unique() as $machineId) {
                $limit = (int) ServerMachine::find($machineId)?->relay_rules_limit;
                if ($limit <= 0 || $limit - RelayRule::where('machine_id', $machineId)->count() < 2) {
                    $capacity = false;
                    break;
                }
            }
        } else {
            $pair = InventoryRule::where('purpose_id', $purpose->id)
                ->where('provider', $purpose->entry_provider)
                ->where('status', InventoryRule::STATUS_READY)
                ->whereNull('kit_id')
                ->orderBy('id')->limit(2)->get();
            $hasPath = $pair->count() === 2 && (string) $pair[0]->target_ip === (string) $pair[1]->target_ip;
        }
        $factors = [
            'B' => $verdict === self::COMPLETE,
            'D' => $this->inventory->targetLevel((int) $purpose->id) - $stock['ready'] - $stock['in_transit_legal'] > 0,
            'C' => $capacity,
            'R' => $hasPath,
            'L' => $stock['in_transit_stale'] === 0,
            'A' => (bool) $purpose->is_active,
        ];
        $reasons = [
            'B' => 'STRUCTURE_NOT_COMPLETE',
            'D' => 'NO_GAP',
            'C' => $bindings->isEmpty() ? 'CAPACITY_UNPROVEN' : 'CAPACITY_FULL',
            'R' => $migrated ? 'NO_LEGAL_PATH' : 'NO_RULE_PAIR',
            'L' => 'STALE_IN_FLIGHT',
            'A' => 'PURPOSE_INACTIVE',
        ];
        $failed = array_diff_key($reasons, array_filter($factors));

        return [
            'allowed' => $failed === [],
            'factors' => $factors,
            'reasons' => $migrated ? array_values($failed) : [...array_values($failed), 'LEGACY_PROVIDER_EXTERNAL_CAPACITY'],
        ];
    }
}

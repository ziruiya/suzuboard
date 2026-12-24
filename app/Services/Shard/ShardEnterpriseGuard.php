<?php

namespace App\Services\Shard;

use App\Models\Server;
use App\Models\ServerMachine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Shard B4 (design §1.2 / §8.2): the enterprise-dependency guard.
 *
 * Group 1 carries enterprise traffic on shared machines today
 * (decision D4: 共用保持现状 + 标识与退役保护). Any operation that
 * would take an enterprise-carrying machine or node out of service
 * or move it — 停用 (disable), 删除 (delete), 退役 (retire),
 * 改归属 (shard re-assignment) — is refused while enterprise
 * dependencies exist, and the refusal carries the concrete list.
 *
 * The enterprise determination is the SAME one the B1 backfill and
 * the daily shard:inspect use, so the three surfaces can never
 * disagree about what "enterprise" means:
 *   - enterprise server groups = ENTERPRISE_PLAN_IDS group_id
 *       ∪ suzu_enterprise_inventory_kits.stock_group_id
 *       ∪ suzu_machine_fulfillments.group_id
 *     (ShardBackfill::enterpriseGroups, structured sources only);
 *   - a server carries enterprise when its group_ids hit that set
 *     or it is registered in suzu_enterprise_inventory_nodes;
 *   - a machine carries enterprise when its carries_enterprise
 *     flag is 1 OR it currently hosts an enterprise server (the
 *     flag is the operator-visible marker from B1; the live check
 *     keeps the guard honest if the flag ever drifts).
 *
 * Enforcement is dual-layer by design (contract C18): the admin
 * pages hide/disable these operations with the dependency list
 * shown, and the write paths themselves call the assert* methods
 * (see MachineController / ManageController hooks) so a crafted
 * request meets the same refusal.
 */
final class ShardEnterpriseGuard
{
    public const OP_DISABLE = 'disable';
    public const OP_DELETE = 'delete';
    public const OP_RETIRE = 'retire';
    public const OP_REASSIGN = 'reassign';
    public const OP_ROLE_CHANGE = 'role_change';

    public const OPERATIONS = [self::OP_DISABLE, self::OP_DELETE, self::OP_RETIRE, self::OP_REASSIGN, self::OP_ROLE_CHANGE];

    /**
     * F-P-31-02: the plan ids designated as enterprise plans by
     * deployment policy live in this single named constant instead
     * of being scattered as literals through the queries below;
     * a plan-system change updates exactly one place.
     */
    public const ENTERPRISE_PLAN_IDS = [6, 7];

    /**
     * R2-P2-069 / F-P-31-01 (fail-closed): a missing structured
     * enterprise source table must NEVER silently shrink the
     * enterprise set (that made disable/delete/retire/reassign
     * guards fail open when a migration had not run or a table was
     * dropped). Missing source = loud refusal, not an empty set.
     */
    private function requireEnterpriseSourceTables(array $tables): void
    {
        foreach ($tables as $table) {
            if (!Schema::hasTable($table)) {
                Log::error('shard.enterprise_source_missing', ['table' => $table]);
                throw new ShardException('enterprise_source_missing',
                    "enterprise source table {$table} is missing; enterprise determination is unavailable and the guard fails closed");
            }
        }
    }

    /** @return int[] enterprise server-group ids (structured sources). */
    public function enterpriseGroupIds(): array
    {
        $this->requireEnterpriseSourceTables(['suzu_enterprise_inventory_kits', 'suzu_machine_fulfillments']);
        $fromPlans = DB::table('v2_plan')->whereIn('id', [6, 7])->whereNotNull('group_id')
        $fromPlans = DB::table('v2_plan')->whereIn('id', self::ENTERPRISE_PLAN_IDS)->whereNotNull('group_id')
            ->pluck('group_id')->map(fn ($v) => (int) $v)->all();
        $fromKits = DB::table('suzu_enterprise_inventory_kits')->whereNotNull('stock_group_id')
            ->pluck('stock_group_id')->map(fn ($v) => (int) $v)->all();
        $fromFulfil = DB::table('suzu_machine_fulfillments')->whereNotNull('group_id')
            ->pluck('group_id')->map(fn ($v) => (int) $v)->all();
        $set = array_values(array_unique(array_merge($fromPlans, $fromKits, $fromFulfil)));
        sort($set);
        return $set;
    }

    /** @return int[] v2_server ids registered as enterprise inventory nodes. */
    public function enterpriseInventoryServerIds(): array
    {
        $this->requireEnterpriseSourceTables(['suzu_enterprise_inventory_nodes']);
        return DB::table('suzu_enterprise_inventory_nodes')->whereNotNull('server_id')
            ->pluck('server_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
    }

    /** @return int[] the enterprise groups this server's group_ids hit. */
    public function serverEnterpriseGroupHits(Server $server): array
    {
        $groups = array_map('intval', array_values($server->group_ids ?? []));
        return array_values(array_intersect($groups, $this->enterpriseGroupIds()));
    }

    public function serverCarriesEnterprise(Server $server): bool
    {
        if ($this->serverEnterpriseGroupHits($server) !== []) {
            return true;
        }
        return in_array((int) $server->id, $this->enterpriseInventoryServerIds(), true);
    }

    /** @return Server[] enterprise servers currently hosted on the machine. */
    public function enterpriseServersOnMachine(ServerMachine $machine): array
    {
        // F-P-31-03: the enterprise sets are loaded ONCE per call
        // and each server is judged against them in memory, instead
        // of re-running the full source queries for every server
        // (O(N) query groups per machine). No cross-call caching:
        // a guard instance must keep seeing later writes.
        $groupIds = $this->enterpriseGroupIds();
        $inventoryIds = $this->enterpriseInventoryServerIds();
        $out = [];
        foreach ($machine->servers()->get() as $server) {
            $groups = array_map('intval', array_values($server->group_ids ?? []));
            if (array_intersect($groups, $groupIds) !== []
                || in_array((int) $server->id, $inventoryIds, true)) {
                $out[] = $server;
            }
        }
        return $out;
    }

    public function machineCarriesEnterprise(ServerMachine $machine): bool
    {
        if ((int) ($machine->carries_enterprise ?? 0) === 1) {
            return true;
        }
        if ($this->enterpriseServersOnMachine($machine) !== []) {
            return true;
        }
        // Enterprise build purposes designate their landing machine
        // (suzu_enterprise_purpose.machine_id): kits are built on it.
        return $this->enterprisePurposeIdsForMachine((int) $machine->id) !== [];
    }

    /**
     * @return list<int> suzu_enterprise_purpose ids whose landing
     * machine is the given machine.
     */
    private function enterprisePurposeIdsForMachine(int $machineId): array
    {
        $this->requireEnterpriseSourceTables(['suzu_enterprise_purpose']);
        return DB::table('suzu_enterprise_purpose')
            ->where('machine_id', $machineId)->pluck('id')
            ->map(static fn ($id) => (int) $id)->all();
    }

    /**
     * Concrete dependency list for a machine (design §8.2: the
     * refusal must enumerate what blocks the operation).
     *
     * @return list<array{type: string, id: int, label: string, detail: string}>
     */
    public function machineDependencies(ServerMachine $machine): array
    {
        $deps = [];
        if ((int) ($machine->carries_enterprise ?? 0) === 1) {
            $deps[] = [
                'type' => 'carries_enterprise_flag',
                'id' => (int) $machine->id,
                'label' => (string) ($machine->name ?? ''),
                'detail' => 'carries_enterprise=1（B1 回填标记的企业承载机）',
            ];
        }
        foreach ($this->enterpriseServersOnMachine($machine) as $server) {
            $deps[] = [
                'type' => 'enterprise_server',
                'id' => (int) $server->id,
                'label' => (string) ($server->name ?? ''),
                'detail' => $this->serverDependencyDetail($server),
            ];
        }
        foreach ($this->enterprisePurposeIdsForMachine((int) $machine->id) as $purposeId) {
            $deps[] = [
                'type' => 'enterprise_purpose_landing',
                'id' => $purposeId,
                'label' => 'purpose#' . $purposeId,
                'detail' => '企业库存蓝图指定本机为落地机（suzu_enterprise_purpose.machine_id）',
            ];
        }
        return $deps;
    }

    /**
     * Concrete dependency list for a single server.
     *
     * @return list<array{type: string, id: int, label: string, detail: string}>
     */
    public function serverDependencies(Server $server): array
    {
        $deps = [];
        foreach ($this->serverEnterpriseGroupHits($server) as $groupId) {
            $name = DB::table('v2_server_group')->where('id', $groupId)->value('name');
            $deps[] = [
                'type' => 'enterprise_group',
                'id' => $groupId,
                'label' => (string) ($name ?? ''),
                'detail' => '节点 group_ids 命中企业组',
            ];
        }
        if (Schema::hasTable('suzu_enterprise_inventory_nodes')
            && in_array((int) $server->id, $this->enterpriseInventoryServerIds(), true)) {
            $nodeId = DB::table('suzu_enterprise_inventory_nodes')
                ->where('server_id', (int) $server->id)->value('id');
            $deps[] = [
                'type' => 'enterprise_inventory_node',
                'id' => (int) $nodeId,
                'label' => (string) ($server->name ?? ''),
                'detail' => '登记为企业库存节点 (suzu_enterprise_inventory_nodes)',
            ];
        }
        return $deps;
    }

    private function serverDependencyDetail(Server $server): string
    {
        $hits = $this->serverEnterpriseGroupHits($server);
        if ($hits !== []) {
            return 'group_ids 含企业组 [' . implode(',', $hits) . ']';
        }
        return '登记为企业库存节点 (suzu_enterprise_inventory_nodes)';
    }

    /**
     * Refuse a dangerous operation on a machine that still carries
     * enterprise dependencies (design §8.2). Callers: machine
     * disable/delete/retire/reassign/role-change write paths.
     */
    public function assertMachineOperationAllowed(ServerMachine $machine, string $operation): void
    {
        $this->assertKnownOperation($operation);
        if (!$this->machineCarriesEnterprise($machine)) {
            return;
        }
        throw new EnterpriseDependencyException($this->machineDependencies($machine), $operation);
    }

    /**
     * Refuse a dangerous operation on a server that itself carries
     * enterprise traffic.
     */
    public function assertServerOperationAllowed(Server $server, string $operation): void
    {
        $this->assertKnownOperation($operation);
        if (!$this->serverCarriesEnterprise($server)) {
            return;
        }
        throw new EnterpriseDependencyException($this->serverDependencies($server), $operation);
    }

    /** F-P-31-04: a misspelled operation must fail loudly at the
     *  guard, not flow into the exception as a phantom category. */
    private function assertKnownOperation(string $operation): void
    {
        if (!in_array($operation, self::OPERATIONS, true)) {
            throw new \InvalidArgumentException("unknown shard enterprise operation: {$operation}");
        }
    }
}

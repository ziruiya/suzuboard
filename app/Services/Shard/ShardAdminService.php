<?php

namespace App\Services\Shard;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\ServerShard;
use DomainException;

/**
 * Shard B4 (design §8.1): server/machine shard-assignment writes
 * for the admin shard pages.
 *
 * Scope discipline: this service writes ONLY v2_server.shard_id,
 * v2_server_machine.shard_id and v2_server_machine.carries_enterprise
 * (plus the shard row's own display fields). User attribution
 * (v2_user.shard_id / shard_kind) is never written here — it stays
 * behind ShardAttributionService, the unique entry (INV-01); the
 * static guard test pins that property for this file.
 *
 * Assignment rules enforced here:
 *   - an enterprise-carrying server keeps shard_id NULL (design
 *     §1.2) and cannot be assigned or re-assigned (design §8.2
 *     改归属 protection, dependency list attached);
 *   - agent-infrastructure servers (plugin channel, C11) and the
 *     BF staging server keep shard_id NULL (B1/B3 classifications);
 *   - an enterprise-carrying machine cannot change shard
 *     (design §8.2), and its carries_enterprise flag can only be
 *     cleared once no enterprise server is hosted on it any more —
 *     clearing the flag is never a way to launder a live dependency.
 */
final class ShardAdminService
{
    public function __construct(
        private ShardEnterpriseGuard $guard,
    ) {
    }

    public function assignServerShard(int $serverId, ?int $shardId): Server
    {
        $server = Server::findOrFail($serverId);
        if ($this->guard->serverCarriesEnterprise($server)) {
            throw new EnterpriseDependencyException(
                $this->guard->serverDependencies($server),
                ShardEnterpriseGuard::OP_REASSIGN
            );
        }
        if ($shardId !== null) {
            if (in_array($serverId, ShardBackfillClassifier::AGENT_INFRA_SERVER_IDS, true)) {
                throw new DomainException('插件/agent 基础设施节点不进组别分片 (C11 通道), shard_id 必须保持 NULL');
            }
            if (in_array($serverId, ShardBackfillClassifier::STAGING_SERVER_IDS, true)) {
                throw new DomainException('演练节点按 B3 裁定排除在分片之外, shard_id 必须保持 NULL');
            }
            ServerShard::findOrFail($shardId);
        }
        $server->shard_id = $shardId;
        $server->save();
        return $server->refresh();
    }

    public function assignMachineShard(int $machineId, ?int $shardId): ServerMachine
    {
        $machine = ServerMachine::findOrFail($machineId);
        $this->guard->assertMachineOperationAllowed($machine, ShardEnterpriseGuard::OP_REASSIGN);
        if ($shardId !== null) {
            ServerShard::findOrFail($shardId);
        }
        $machine->shard_id = $shardId;
        $machine->save();
        return $machine->refresh();
    }

    public function setMachineCarriesEnterprise(int $machineId, bool $value): ServerMachine
    {
        $machine = ServerMachine::findOrFail($machineId);
        if (!$value) {
            $live = $this->guard->enterpriseServersOnMachine($machine);
            if ($live !== []) {
                $deps = [];
                foreach ($live as $server) {
                    $deps[] = [
                        'type' => 'enterprise_server',
                        'id' => (int) $server->id,
                        'label' => (string) ($server->name ?? ''),
                        'detail' => '仍挂在本机上的企业节点; 先迁走或处置后才能解除承载标记',
                    ];
                }
                throw new EnterpriseDependencyException($deps, 'clear carries_enterprise');
            }
        }
        $machine->carries_enterprise = $value ? 1 : 0;
        $machine->save();
        return $machine->refresh();
    }

    /**
     * Display-field edits on the shard row itself (name / subscribe
     * hosts). Capacity and status deliberately do NOT go through
     * here: capacity is ShardAttributionService::setShardCapacity
     * and status is ShardLifecycleService::changeStatus, so each
     * invariant keeps exactly one enforcement point.
     */
    public function updateShardFields(int $shardId, array $fields): ServerShard
    {
        $shard = ServerShard::findOrFail($shardId);
        if (array_key_exists('name', $fields)) {
            $name = trim((string) $fields['name']);
            if ($name === '') {
                throw new DomainException('name 不能为空');
            }
            $shard->name = $name;
        }
        if (array_key_exists('subscribe_hosts', $fields)) {
            $hosts = $fields['subscribe_hosts'];
            if (is_string($hosts)) {
                $hosts = preg_split('/[\s,]+/', $hosts) ?: [];
            }
            $clean = [];
            foreach ((array) $hosts as $host) {
                $host = strtolower(trim((string) $host));
                if ($host !== '') {
                    $clean[$host] = $host;
                }
            }
            $shard->subscribe_hosts = array_values($clean);
        }
        $shard->save();
        return $shard->refresh();
    }

    public function createShard(string $displayName): ServerShard
    {
        $name = trim($displayName);
        if ($name === '') {
            throw new DomainException('name 不能为空');
        }
        $shard = new ServerShard();
        $shard->name = $name;
        // code is the shard's stable unique identifier (design
        // §2.1); generated here, operator-renamable later only via
        // a dedicated change (codes feed subscription hostnames).
        $shard->code = 'shard-' . strtolower(\Illuminate\Support\Str::random(10));
        $shard->status = ServerShard::STATUS_PREPARING;
        $shard->capacity = null;
        $shard->subscribe_hosts = [];
        $shard->save();
        return $shard->refresh();
    }
}

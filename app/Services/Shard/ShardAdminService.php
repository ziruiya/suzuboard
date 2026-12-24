<?php

namespace App\Services\Shard;

use App\Models\AdminAuditLog;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\ServerShard;
use DomainException;
use Illuminate\Support\Facades\DB;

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
 *
 * F-P-30-13: every write below takes an $actor and records an
 * AdminAuditLog row (old -> new values) in the SAME transaction as
 * the write itself, so a topology change can never land without
 * its operator attribution — the audit failure rolls the write
 * back. (User-attribution audit rows stay in
 * ShardAttributionService / UserShardLog; this surface never
 * writes user attribution, see the static guard test.)
 */
final class ShardAdminService
{
    public function __construct(
        private ShardEnterpriseGuard $guard,
    ) {
    }

    public function assignServerShard(int $serverId, ?int $shardId, ?string $actor = null): Server
    {
        return DB::transaction(function () use ($serverId, $shardId, $actor) {
            $server = Server::findOrFail($serverId);
            if ($this->guard->serverCarriesEnterprise($server)) {
                throw new EnterpriseDependencyException(
                    $this->guard->serverDependencies($server),
                    ShardEnterpriseGuard::OP_REASSIGN
                );
            }
            if ($shardId !== null) {
                if (in_array($serverId, ShardBackfillClassifier::agentInfraServerIds(), true)) {
                    throw new DomainException('插件/agent 基础设施节点不进组别分片 (C11 通道), shard_id 必须保持 NULL');
                }
                if (in_array($serverId, ShardBackfillClassifier::stagingServerIds(), true)) {
                    throw new DomainException('演练节点按 B3 裁定排除在分片之外, shard_id 必须保持 NULL');
                }
                ServerShard::findOrFail($shardId);
            }
            $oldShardId = $server->shard_id === null ? null : (int) $server->shard_id;
            $server->shard_id = $shardId;
            $server->save();
            $this->audit($actor, 'shard.assign_server_shard', [
                'server_id' => $serverId,
                'old_shard_id' => $oldShardId,
                'new_shard_id' => $shardId,
            ]);
            return $server->refresh();
        });
    }

    public function assignMachineShard(int $machineId, ?int $shardId, ?string $actor = null): ServerMachine
    {
        return DB::transaction(function () use ($machineId, $shardId, $actor) {
            $machine = ServerMachine::findOrFail($machineId);
            $this->guard->assertMachineOperationAllowed($machine, ShardEnterpriseGuard::OP_REASSIGN);
            if ($shardId !== null) {
                ServerShard::findOrFail($shardId);
            }
            // F-P-30-16: refuse to move a machine to a shard while
            // servers hosted on it carry a different shard_id — that
            // would persist a machine/server attribution contradiction
            // and every later reader would derive a different topology
            // depending on which side it reads. Servers with a NULL
            // shard (enterprise / agent-infra / staging, which must
            // stay NULL) do not block the move. Reassign or clear the
            // hosted servers first.
            $conflicting = Server::query()
                ->where('machine_id', $machine->id)
                ->whereNotNull('shard_id')
                ->when($shardId !== null, fn ($q) => $q->where('shard_id', '!=', $shardId))
                ->pluck('id')
                ->all();
            if ($conflicting !== []) {
                throw new DomainException(
                    'machine ' . $machine->id . ' hosts servers whose shard attribution conflicts with the target shard: '
                    . implode(',', $conflicting) . '; reassign those servers first');
            }
            $oldShardId = $machine->shard_id === null ? null : (int) $machine->shard_id;
            $machine->shard_id = $shardId;
            $machine->save();
            $this->audit($actor, 'shard.assign_machine_shard', [
                'machine_id' => $machineId,
                'old_shard_id' => $oldShardId,
                'new_shard_id' => $shardId,
            ]);
            return $machine->refresh();
        });
    }

    public function setMachineCarriesEnterprise(int $machineId, bool $value, ?string $actor = null): ServerMachine
    {
        return DB::transaction(function () use ($machineId, $value, $actor) {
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
            $oldValue = (int) $machine->carries_enterprise === 1;
            $machine->carries_enterprise = $value ? 1 : 0;
            $machine->save();
            $this->audit($actor, 'shard.set_machine_carries_enterprise', [
                'machine_id' => $machineId,
                'old_value' => $oldValue,
                'new_value' => $value,
            ]);
            return $machine->refresh();
        });
    }

    /**
     * Display-field edits on the shard row itself (name / subscribe
     * hosts). Capacity and status deliberately do NOT go through
     * here: capacity is ShardAttributionService::setShardCapacity
     * and status is ShardLifecycleService::changeStatus, so each
     * invariant keeps exactly one enforcement point.
     */
    public function updateShardFields(int $shardId, array $fields, ?string $actor = null): ServerShard
    {
        return DB::transaction(function () use ($shardId, $fields, $actor) {
            $shard = ServerShard::findOrFail($shardId);
            $old = [
                'name' => (string) $shard->name,
                'subscribe_hosts' => array_values((array) ($shard->subscribe_hosts ?? [])),
            ];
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
                    if ($host === '') {
                        continue;
                    }
                    // F-P-30-14: these values feed subscription
                    // hostnames, so this service is the last gate before
                    // they reach the subscription surface. Only plain
                    // hostnames are accepted: no URLs (scheme/port/path),
                    // no wildcards, no bare IPs, no leading/trailing
                    // dots or hyphens per label.
                    if (!self::isValidSubscribeHostname($host)) {
                        throw new DomainException("subscribe_hosts entry is not a valid hostname: {$host}");
                    }
                    $clean[$host] = $host;
                }
                $shard->subscribe_hosts = array_values($clean);
            }
            $shard->save();
            $this->audit($actor, 'shard.update_shard_fields', [
                'target_shard_id' => $shardId,
                'old_name' => $old['name'],
                'new_name' => (string) $shard->name,
                'old_subscribe_hosts' => $old['subscribe_hosts'],
                'new_subscribe_hosts' => array_values((array) ($shard->subscribe_hosts ?? [])),
            ]);
            return $shard->refresh();
        });
    }

    public function createShard(string $displayName, ?string $actor = null): ServerShard
    {
        $name = trim($displayName);
        if ($name === '') {
            throw new DomainException('name 不能为空');
        }
        return DB::transaction(function () use ($name, $actor) {
            $shard = new ServerShard();
            $shard->name = $name;
            // code is the shard's stable unique identifier (design
            // §2.1); generated here, operator-renamable later only via
            // a dedicated change (codes feed subscription hostnames).
            // F-P-30-15: check for a code collision before saving and
            // retry with a fresh code instead of letting the DB unique
            // constraint surface as an unhandled exception. The retry
            // bound (5 attempts) is a build-time choice pending
            // chief-review confirmation; exhausting it fails with a
            // DomainException naming the real cause.
            $code = null;
            for ($attempt = 0; $attempt < 5; $attempt++) {
                $candidate = 'shard-' . strtolower(\Illuminate\Support\Str::random(10));
                if (!ServerShard::query()->where('code', $candidate)->exists()) {
                    $code = $candidate;
                    break;
                }
            }
            if ($code === null) {
                throw new DomainException('could not generate a unique shard code after 5 attempts');
            }
            $shard->code = $code;
            $shard->status = ServerShard::STATUS_PREPARING;
            $shard->capacity = null;
            $shard->subscribe_hosts = [];
            $shard->save();
            $this->audit($actor, 'shard.create_shard', [
                'target_shard_id' => (int) $shard->id,
                'name' => $name,
                'code' => (string) $shard->code,
            ]);
            return $shard->refresh();
        });
    }

    /**
     * F-P-30-13 audit sink: one AdminAuditLog row per successful
     * write, inserted inside the write's own transaction. A purely
     * numeric actor string is the admin's user id and lands in
     * admin_id; any other actor label is kept verbatim in
     * request_data with admin_id 0 (the system-actor convention of
     * EmailVerifyGuardService).
     */
    private function audit(?string $actor, string $action, array $data): void
    {
        $actorLabel = $actor === null || trim($actor) === '' ? 'unknown' : trim($actor);
        AdminAuditLog::insert([
            'admin_id' => ctype_digit($actorLabel) ? (int) $actorLabel : 0,
            'action' => $action,
            'method' => 'SERVICE',
            'uri' => 'shard-admin',
            'request_data' => json_encode(['actor' => $actorLabel] + $data, JSON_UNESCAPED_UNICODE),
            'ip' => null,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }
    /**
     * Plain-hostname gate for subscribe_hosts (F-P-30-14): labels of
     * letters/digits with interior hyphens, at least one dot, total
     * length within the DNS limit; IP literals are rejected because
     * a subscription hostname must be a name, not an address.
     */
    private static function isValidSubscribeHostname(string $host): bool
    {
        if (strlen($host) > 253 || !str_contains($host, '.')) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return false;
        }
        foreach (explode('.', $host) as $label) {
            if (!preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $label)) {
                return false;
            }
        }
        return true;
    }
}

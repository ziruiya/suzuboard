<?php

namespace App\Services\Shard;

use App\Models\Order;
use App\Models\ServerMachine;
use App\Models\ServerShard;
use Illuminate\Support\Facades\DB;

/**
 * Shard B4 (design §10.3): the shard lifecycle operation layer.
 *
 * ShardAttributionService::changeShardStatus is the coordination
 * mechanism for status writes, but its own preconditions for
 * DISABLED only cover two of the §10.3 items (attributed users = 0,
 * in-flight moves = 0 — B2 chief review F-B2-02). This layer is
 * where the FULL §10.3 precondition set is enforced before a shard
 * may be disabled:
 *
 *   1. 有效用户 = 0      (kind=1 attribution, not yet expired)
 *   2. 存量归属用户 = 0  (any attribution row still pointing here)
 *   3. 未履约订单 = 0    (PENDING/PROCESSING orders of attributed users)
 *   4. 异常队列 = 0      (open fulfilment exceptions of attributed users)
 *   5. 在途迁组 = 0      (prepared moves in either direction)
 *   6. 订阅主机名在役引用摘除 (the shard's subscribe_hosts list is
 *      empty in the DB; the file-based issuance allowlist on the
 *      edge is an operations artefact outside this layer's reach
 *      and is called out in the check detail)
 *   7. 机器企业承载 = 0  (no machine of this shard carries
 *      enterprise, flag or live-hosted, incl. STOCK kit leftovers
 *      via ShardEnterpriseGuard::machineDependencies)
 *   8. 审计保留方案已定  (the plan is fixed: v2_user_shard_log rows
 *      are never deleted, INV-07; the check reports the row count
 *      that will be retained verbatim)
 *
 * Enforcement shape: changeStatus() to DISABLED runs the preflight
 * and the delegated status write inside one transaction holding
 * the shard row lock. Items 2 and 5 are additionally re-verified by
 * the coordination service itself under the same lock, so the two
 * hard invariants hold even against a concurrent attribution/move
 * write; the remaining items are read at preflight time inside
 * the same transaction after locking the attributed-user and
 * in-flight-move rows (F-P-31-09), so writers taking those row
 * locks cannot interleave. All other transitions delegate straight
 * to the coordination service (its transition map and the
 * capacity-calibration rule for ->SERVING stay the single source).
 */
final class ShardLifecycleService
{
    public function __construct(
        private ShardAttributionService $attribution,
        private ShardEnterpriseGuard $enterpriseGuard,
    ) {
    }

    /**
     * The full §10.3 preflight for disabling a shard. Pure read:
     * safe to call for display (the detail page renders exactly
     * this checklist next to the disable button).
     *
     * @return list<array{key: string, label: string, ok: bool, count: int|null, detail: string}>
     */
    public function disablePreflight(int $shardId, ?int $now = null): array
    {
        $now ??= time();
        $shard = ServerShard::findOrFail($shardId);
        $checks = [];

        $activeUsers = DB::table('v2_user')
            ->where('shard_id', $shardId)
            ->where('shard_kind', ShardAttributionService::KIND_FORMAL)
            ->where('expired_at', '>', $now)
            ->count();
        $checks[] = [
            'key' => 'active_users',
            'label' => '有效用户 = 0',
            'ok' => $activeUsers === 0,
            'count' => $activeUsers,
            'detail' => 'kind=1 正式归属且未过期的用户数',
        ];

        $attributedUsers = DB::table('v2_user')->where('shard_id', $shardId)->count();
        $checks[] = [
            'key' => 'attributed_users',
            'label' => '存量归属用户 = 0',
            'ok' => $attributedUsers === 0,
            'count' => $attributedUsers,
            'detail' => 'shard_id 仍指向本组的全部用户（含已过期与企业归属）; 协调服务在锁内复核同一口径',
        ];

        $pendingOrders = DB::table('v2_order as o')
            ->join('v2_user as u', 'u.id', '=', 'o.user_id')
            ->where('u.shard_id', $shardId)
            ->whereIn('o.status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING])
            ->count();
        $checks[] = [
            'key' => 'unfulfilled_orders',
            'label' => '未履约订单 = 0',
            'ok' => $pendingOrders === 0,
            'count' => $pendingOrders,
            'detail' => '归属本组用户的 PENDING/PROCESSING 订单数',
        ];

        $openExceptions = DB::table('v2_shard_fulfillment_exception as e')
            ->join('v2_user as u', 'u.id', '=', 'e.user_id')
            ->where('u.shard_id', $shardId)
            ->where('e.state', 'open')
            ->count();
        $checks[] = [
            'key' => 'open_exceptions',
            'label' => '异常队列 = 0',
            'ok' => $openExceptions === 0,
            'count' => $openExceptions,
            'detail' => '归属本组用户的 open 履约异常数',
        ];

        $inFlightMoves = DB::table('v2_shard_move')
            ->whereIn('state', ['prepared', 'committed'])
            ->where(fn ($q) => $q->where('from_shard_id', $shardId)->orWhere('to_shard_id', $shardId))
            ->count();
        $checks[] = [
            'key' => 'in_flight_moves',
            'label' => '在途迁组 = 0',
            'ok' => $inFlightMoves === 0,
            'count' => $inFlightMoves,
            'detail' => 'state∈{prepared, committed} 且迁出或迁入本组的单数; 协调服务在锁内复核同一口径',
        ];

        // F-P-31-08: normalize defensively — a JSON string coming
        // back from a driver/cast-less path must be decoded, never
        // fed to count()/implode() as a string.
        $hostsRaw = $shard->subscribe_hosts ?? [];
        if (is_string($hostsRaw)) {
            $decoded = json_decode($hostsRaw, true);
            $hosts = is_array($decoded) ? $decoded : ($hostsRaw === '' ? [] : [$hostsRaw]);
        } elseif (is_array($hostsRaw)) {
            $hosts = array_values($hostsRaw);
        } else {
            $hosts = [$hostsRaw];
        }
        $hosts = array_map(static fn ($h) => (string) $h, $hosts);
        $checks[] = [
            'key' => 'subscribe_hosts_detached',
            'label' => '订阅主机名在役引用已摘除',
            'ok' => $hosts === [],
            'count' => count($hosts),
            'detail' => 'DB 侧判据: 本组 subscribe_hosts 已清空'
                . ($hosts === [] ? '' : '（仍登记: ' . implode(',', $hosts) . '）')
                . '; 边缘侧文件型发放名单不在 DB 范围, 摘除由域名轮换规程在运维侧执行',
        ];

        $enterpriseMachines = [];
        foreach (ServerMachine::where('shard_id', $shardId)->get() as $machine) {
            if ($this->enterpriseGuard->machineCarriesEnterprise($machine)) {
                $enterpriseMachines[] = (int) $machine->id;
            }
        }
        $checks[] = [
            'key' => 'machine_enterprise_free',
            'label' => '机器企业承载 = 0',
            'ok' => $enterpriseMachines === [],
            'count' => count($enterpriseMachines),
            'detail' => '本组机器中仍承载企业（标记或现挂企业节点, 含 STOCK 套件残留）的台数'
                . ($enterpriseMachines === [] ? '' : ': 机器 [' . implode(',', $enterpriseMachines) . ']'),
        ];

        $auditRows = DB::table('v2_user_shard_log')
            ->where(fn ($q) => $q->where('from_shard_id', $shardId)->orWhere('to_shard_id', $shardId))
            ->count();
        // F-P-31-07: this check used to be ok=true unconditionally,
        // i.e. not a check at all. Its real判据 is that the retention
        // target actually exists: if the audit table is missing the
        // INV-07 retention plan cannot be honoured and disabling
        // must be refused.
        $auditTableExists = \Illuminate\Support\Facades\Schema::hasTable('v2_user_shard_log');
        $checks[] = [
            'key' => 'audit_retention_decided',
            'label' => '审计保留方案已定',
            'ok' => $auditTableExists,
            'count' => $auditRows,
            'detail' => '方案已定: v2_user_shard_log 原样保留、永不删除 (INV-07); 本组相关审计行 ' . $auditRows . ' 条随组别停用一并留存'
                . ($auditTableExists ? '' : '; 但审计表 v2_user_shard_log 不存在, 保留方案无法执行'),
        ];

        return $checks;
    }

    public function canDisable(int $shardId, ?int $now = null): bool
    {
        foreach ($this->disablePreflight($shardId, $now) as $check) {
            if (!$check['ok']) {
                return false;
            }
        }
        return true;
    }

    /**
     * Enforced status transition. DISABLED goes through the full
     * §10.3 preflight (above) before the coordination service is
     * allowed to write; every other target delegates directly.
     *
     * @throws ShardLifecycleException when the disable preflight fails
     * @throws \DomainException        when the coordination service refuses
     *                                 (illegal transition, uncalibrated
     *                                 capacity, its own §10.3 re-checks)
     */
    public function changeStatus(int $shardId, int $to, string $actor): void
    {
        if ($to !== ServerShard::STATUS_DISABLED) {
            $this->attribution->changeShardStatus($shardId, $to, $actor);
            return;
        }

        DB::transaction(function () use ($shardId, $to, $actor) {
            ServerShard::query()->lockForUpdate()->findOrFail($shardId);
            // F-P-31-09 (TOCTOU narrowing): the preflight items that
            // are not re-verified by the coordination service are
            // driven by the attributed-user set and the move rows;
            // lock those rows inside the same transaction before
            // reading, so a concurrent attribution/move write that
            // takes the same row locks cannot slip between the
            // preflight and the status write. (Writers that do not
            // take these locks remain an operational residual, now
            // documented instead of silent.)
            DB::table('v2_user')->where('shard_id', $shardId)->lockForUpdate()->pluck('id');
            DB::table('v2_shard_move')
                ->where(fn ($q) => $q->where('from_shard_id', $shardId)->orWhere('to_shard_id', $shardId))
                ->lockForUpdate()->pluck('id');
            $checks = $this->disablePreflight($shardId);
            foreach ($checks as $check) {
                if (!$check['ok']) {
                    throw new ShardLifecycleException($checks);
                }
            }
            $this->attribution->changeShardStatus($shardId, $to, $actor);
        });
    }
}

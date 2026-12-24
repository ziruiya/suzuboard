<?php

namespace App\Services;

use App\Models\EnterpriseInventoryNode;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\ServerRoute;
use App\Models\SuzuNodeProfile;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Services\Shard\ShardBoundaryScope;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Collection;

class ServerService
{

    /**
     * 获取所有服务器列表
     * @return Collection
     */
    public static function getAllServers(): Collection
    {
        // F-P-30-03: read in chunks so the peak memory of a full-table
        // read stays bounded as the node count grows, instead of
        // materialising every node (plus its nine appended accessor
        // attributes) in one ->get(). The appended accessors still
        // resolve per node (they live on the Server model and read
        // the cache store individually); chunking bounds the working
        // set, it does not batch those cache reads. Chunk size is a
        // build-time choice (200), pending chief-review confirmation.
        // The secondary id order only stabilises ties on `sort`,
        // which the previous single ORDER BY left to the storage
        // engine (chunking over an unstable order could skip or
        // repeat rows).
        $servers = new Collection();
        Server::orderBy('sort', 'ASC')->orderBy('id', 'ASC')
            ->chunk(200, function (Collection $chunk) use ($servers) {
                $chunk->append([
                    'last_check_at',
                    'last_push_at',
                    'online',
                    'is_online',
                    'available_status',
                    'cache_key',
                    'load_status',
                    'metrics',
                    'online_conn'
                ]);
                foreach ($chunk as $server) {
                    $servers->push($server);
                }
            });

        return $servers;
    }

    /**
     * 获取机器下所有已启用节点（仅含可向该机器 agent 下发的节点）
     *
     * 这里用的是机器口径（isMachineDeliverable）：库存节点必须出现在
     * 所属机器的清单里，agent 才会真正把落地跑起来；订阅不可见由
     * show=false 与 getAvailableServers 的 show 门单独保证，与下发无关。
     */
    public static function getMachineNodes(ServerMachine $machine): Collection
    {
        return Server::where('machine_id', $machine->id)
            ->where('enabled', true)
            ->orderBy('sort', 'ASC')
            ->get()
            ->filter(fn(Server $node) => self::isMachineDeliverable($node))
            ->values();
    }

    /** 节点是否为企业库存节点（suzu_enterprise_inventory_nodes 有登记）。 */
    public static function isEnterpriseInventoryNode(Server $node): bool
    {
        return EnterpriseInventoryNode::query()
            ->where('server_id', $node->id)
            ->exists();
    }

    /** 节点挂有 Suzu 协议档案且其 rollout_stage 未到 production。 */
    private static function hasNonProductionProfile(Server $node): bool
    {
        return SuzuNodeProfile::query()
            ->where('server_id', $node->id)
            ->where('rollout_stage', '!=', 'production')
            ->exists();
    }

    /**
     * 节点是否可向 agent 下发配置与用户列表（AUD-010 / AUD-011，严口径）。
     *
     * 三个条件缺一不可：
     * 1. 节点已启用（enabled）；
     * 2. 若节点挂有 Suzu 协议档案，其 rollout_stage 必须为 production；
     * 3. 企业库存节点在分配前不得下发：库存节点由建造器以 show=false 建入
     *    suzu_enterprise_inventory_nodes，分配时才翻 show=true、回收时翻回。
     *    非库存的订阅隐藏节点（如浏览器插件 http 节点）不在此列，保持原有下发。
     *
     * 本口径用于「无机器归属证明」的通道：全局 server_token（V1 中间件、
     * ServerV2 token 认证、WS 单节点认证经 getServer）与中转 NODE 目标
     * 资格——E11 的本意是未授权方拉不到库存节点，这条不变。
     */
    public static function isAgentDeliverable(Server $node): bool
    {
        if (!$node->enabled) {
            return false;
        }

        if (self::hasNonProductionProfile($node)) {
            return false;
        }

        if (!$node->show && self::isEnterpriseInventoryNode($node)) {
            return false;
        }

        return true;
    }

    /**
     * 节点是否可下发给「节点所属机器」的 agent（机器口径）。
     *
     * 与 isAgentDeliverable 的唯一差别：不应用库存 show 门。理由：
     * 机器通道以 machine token 认证且调用方已核验节点归属该机器
     * （ServerV2::authenticateByMachine / WS 机器认证 / getMachineNodes），
     * 不存在未授权拉取；库存节点若连配置都下发不了，agent 根本不会在
     * 落地端口监听，库存即为假库存（2026-11-25 实证：48 个库存节点
     * 全部未下发、落地端口无监听）。
     *
     * 库存节点的用户面收敛不靠这道门，而靠分组隔离：库存节点
     * group_ids 恒为其 kit 专属组（AUD-015），组内只有企业探针身份
     * （验活时临时入组）与分配后的客户，getAvailableUsers 按组取人
     * 天然只给出这两类。enabled 与 rollout 两道门与严口径一致保留。
     */
    public static function isMachineDeliverable(Server $node): bool
    {
        if (!$node->enabled) {
            return false;
        }

        if (self::hasNonProductionProfile($node)) {
            return false;
        }

        return true;
    }

    /**
     * 节点是否可作为中转（SB-RELAY）NODE 型规则的目标（ENT-R2 口径）。
     *
     * 中转规则由面板管理员/系统创建、配置只下发给自有中转 agent，agent
     * 拨的是落地端点（落地机公网地址＋落地端口）——不涉及向未授权方下发
     * 库存节点的配置或用户列表，E11 的防泄漏目的（token 通道严口径
     * isAgentDeliverable）不受影响。企业库存节点虽被 show 门挡在用户面
     * 下发之外，却真实下发给其落地机 agent 并在落地端口监听（见
     * isMachineDeliverable 的 2026-11-25 实证），因此以机器口径判定位
     * 资格：enabled 与 production profile 两道门与严口径完全一致，非
     * 库存节点仍走严口径原判。
     */
    public static function isRelayTargetEligible(Server $node): bool
    {
        if (self::isAgentDeliverable($node)) {
            return true;
        }

        return self::isEnterpriseInventoryNode($node)
            && self::isMachineDeliverable($node);
    }

    /**
     * 获取指定用户可用的服务器列表
     * @param User $user
     * @return array
     */
    public static function getAvailableServers(User $user): array
    {
        // Shard B3 dual-match (design §1.2/§1.3): while
        // shard_boundary_enabled = 1 the tier predicate below is
        // intersected with the service-scope predicate resolved by
        // ShardBoundaryScope; an illegal attribution state refuses
        // generation outright (INV-03, fail-closed). While the
        // switch is off the scope is null and this method is the
        // legacy behaviour byte for byte.
        $shardScope = ShardBoundaryScope::resolve($user);
        if ($shardScope === false) {
            return [];
        }

        $servers = Server::whereJsonContains('group_ids', (string) $user->group_id)
            ->when($shardScope !== null, function ($query) use ($shardScope) {
                $query->where('shard_id', $shardScope);
            })
            ->where('enabled', true)
            ->where('show', true)
            ->whereNotIn('id', SuzuNodeProfile::query()
                ->where('rollout_stage', '!=', 'production')
                ->pluck('server_id'))
            ->when(!$user->hasUnlimitedTraffic(), function ($query) {
                $query->where(function ($traffic) {
                    $traffic->whereNull('transfer_enable')
                        ->orWhere('transfer_enable', 0)
                        ->orWhereRaw('u + d < transfer_enable');
                });
            })
            ->orderBy('sort', 'ASC')
            ->get()
            // F-P-30-05: 'server_key' is the SS2022 server key
            // material — an internal node secret that is not part
            // of the subscription-facing field set and must not
            // ride along into the user-facing array (protocol
            // builders read what they need from the model, and the
            // per-user password is attached below as 'password').
            // 'cache_key' deliberately stays: it is a non-secret
            // digest (type-id-updated_at-is_online) that the user
            // server-list endpoint consumes for its ETag and
            // NodeResource — removing it broke that endpoint
            // (caught in this batch's full pairing, PanelETest).
            ->append(['last_check_at', 'last_push_at', 'online', 'is_online', 'available_status', 'cache_key']);

        $suzuProfiles = SuzuNodeProfile::whereIn('server_id', $servers->pluck('id'))
            ->get(['server_id', 'udp_enabled', 'profile_code'])->keyBy('server_id');
        $servers = collect($servers)->map(function ($server) use ($user, $suzuProfiles) {
            if ($profile = $suzuProfiles->get($server->id)) {
                $server->setAttribute('suzu_udp_enabled', (bool) $profile->udp_enabled);
                $server->setAttribute('suzu_profile_code', $profile->profile_code);
            }
            // 判断动态端口
            if (str_contains($server->port, '-')) {
                $port = $server->port;
                $server->port = (int) Helper::randomPort($port);
                $server->ports = $port;
            } else {
                $server->port = (int) $server->port;
            }
            $server->rate = $server->getCurrentRate();
            return $server->toArray() + ['password' => $server->generateServerPassword($user)];
        })->all();

        return $servers;
    }

    /**
     * 根据权限组获取可用的用户列表
     * @param array $groupIds
     * @return Collection
     */
    public static function getAvailableUsers(Server $node)
    {
        // 机器口径：库存节点要把 kit 组内用户（探针 + 已分配客户）交给
        // 所属机器的 agent，否则隧道无人可验、客户分配后也连不上。
        // 全局 token 通道在中间件层经 getServer() 严口径先行拦截，
        // 到不了这里；disabled / 非 production 档案节点在此仍返回空。
        if (!self::isMachineDeliverable($node)) {
            return collect();
        }
        $groupIds = $node->group_ids ?? [];
        if (empty($groupIds)) {
            return collect();
        }
        $users = User::toBase()
            ->whereIn('v2_user.group_id', $groupIds)
            ->leftJoin('v2_plan', 'v2_plan.id', '=', 'v2_user.plan_id')
            ->where(function ($query) {
                // F-P-30-01: traffic predicate aligned with the
                // getAvailableServers口径 — a NULL or 0
                // transfer_enable means unlimited, not "never
                // deliverable". Without these branches an unlimited
                // user whose plan is not machine-region scoped could
                // see the servers in the subscription yet never be
                // handed to the node agent.
                $query->whereRaw('v2_plan.machine_region_required = 1')
                    ->orWhereNull('v2_user.transfer_enable')
                    ->orWhere('v2_user.transfer_enable', 0)
                    ->orWhereRaw('v2_user.u + v2_user.d < v2_user.transfer_enable');
            })
            ->where(function ($query) {
                $query->where('v2_user.expired_at', '>=', time())
                    ->orWhereNull('v2_user.expired_at');
            })
            ->where('v2_user.banned', 0)
            ->select([
                'v2_user.id',
                'v2_user.uuid',
                'v2_user.speed_limit',
                'v2_user.device_limit'
            ])
            ->get();
        self::attachGovernanceSpeedLimits($users);
        return HookManager::filter('server.users.get', $users, $node);
    }

    /**
     * SB-GOV G1: for users under an active governance override, attach
     * speed_limit_bps (bytes/sec) = min(governance limit, plan limit).
     * The plan conversion matches the agent's existing Mbps semantics
     * (Mbps * 1,000,000 / 8). User.speed_limit itself is never written.
     * The governance master switch gates this too, so disabling
     * enforcement also stops dispatching governance limits.
     *
     * G1-R1 P0-02: assembly keys off status = LIMITED alone, NOT
     * expires_at. The only exits from LIMITED are the state machine's
     * own decisions (extend with a new expiry, or release). An
     * expired-but-not-yet-reevaluated row therefore keeps governing
     * at sync time — there is no window in which the node falls back
     * to the plan speed merely because the re-evaluation round has
     * not run yet, and a Q2-skipped round simply leaves the decision
     * (and the limit) in place rather than silently releasing.
     */
    private static function attachGovernanceSpeedLimits($users): void
    {
        if ($users->isEmpty() || !config('gov.enforcement_enabled')) {
            return;
        }
        if (!Schema::hasTable('suzu_gov_speed_overrides')) {
            return;
        }
        $overrides = DB::table('suzu_gov_speed_overrides')
            ->whereIn('user_id', $users->pluck('id'))
            ->where('status', 'LIMITED')
            ->pluck('limit_bps', 'user_id');
        if ($overrides->isEmpty()) {
            return;
        }
        foreach ($users as $user) {
            if (!isset($overrides[$user->id])) {
                continue;
            }
            $effective = (int) $overrides[$user->id];
            if ($user->speed_limit !== null && (int) $user->speed_limit > 0) {
                $effective = min($effective, intdiv((int) $user->speed_limit * 1000000, 8));
            }
            $user->speed_limit_bps = $effective;
        }
    }

    // 获取路由规则
    public static function getRoutes(array $routeIds)
    {
        $routes = ServerRoute::select(['id', 'match', 'action', 'action_value'])->whereIn('id', $routeIds)->get();
        return $routes;
    }

    /**
     * 处理节点流量数据汇报
     *
     * @throws \App\Exceptions\TrafficBatchConflictException SB-TA-B01: an
     *         identified batch id was re-sent with different content.
     * @throws \Throwable SB-TA-B01: for identified batches, a durable
     *         inbox receipt failure propagates; callers must answer an
     *         HTTP error so the agent keeps the batch. (The conflict
     *         exception cannot occur for legacy reports without an
     *         envelope — they keep the AUD-022 queue path untouched.)
     */
    public static function processTraffic(Server $node, array $traffic, ?array $batchMeta = null): void
    {
        $data = array_filter($traffic, fn($item) =>
            is_array($item) && count($item) === 2
            && is_numeric($item[0] ?? null) && is_numeric($item[1] ?? null)
        );

        if (empty($data) && $batchMeta === null) {
            return;
        }

        $nodeType = strtoupper($node->type);
        $nodeId = $node->id;

        Cache::put(CacheKey::get("SERVER_{$nodeType}_ONLINE_USER", $nodeId), count($data), 3600);
        Cache::put(CacheKey::get("SERVER_{$nodeType}_LAST_PUSH_AT", $nodeId), time(), 3600);

        // SB-TA-003 validation (bounds + group authorization) runs
        // centrally inside trafficFetch; the batch envelope
        // (SB-TA-001/002/004) is forwarded untouched.
        (new UserService())->trafficFetch($node, $node->type, $batchMeta === null ? $data : $traffic, $batchMeta);
    }

    /**
     * 处理节点在线设备汇报
     */
    public static function processAlive(int $nodeId, array $alive, bool $complete = false): void
    {
        app(DeviceStateService::class)->reportDevices($nodeId, $alive, $complete);
    }

    /**
     * 处理节点连接数汇报
     */
    public static function processOnline(Server $node, array $online): void
    {
        $cacheTime = max(300, (int) admin_setting('server_push_interval', 60) * 3);
        $nodeType = $node->type;
        $nodeId = $node->id;

        foreach ($online as $uid => $conn) {
            // F-P-30-04: the array keys are node-controlled input.
            // Anything that is not a positive integer user id is
            // dropped instead of being interpolated into the
            // USER_ONLINE_CONN cache-key space, where an arbitrary
            // string key could pollute other entries.
            if (!is_numeric($uid) || (int) $uid <= 0) {
                continue;
            }
            $uid = (int) $uid;
            $cacheKey = CacheKey::get("USER_ONLINE_CONN_{$nodeType}_{$nodeId}", $uid);
            Cache::put($cacheKey, (int) $conn, $cacheTime);
        }
    }

    /**
     * 处理节点负载状态汇报
     */
    public static function processStatus(Server $node, array $status): void
    {
        $nodeType = strtoupper($node->type);
        $nodeId = $node->id;

        $statusData = [
            'cpu' => (float) ($status['cpu'] ?? 0),
            'mem' => [
                'total' => (int) ($status['mem']['total'] ?? 0),
                'used' => (int) ($status['mem']['used'] ?? 0),
            ],
            'swap' => [
                'total' => (int) ($status['swap']['total'] ?? 0),
                'used' => (int) ($status['swap']['used'] ?? 0),
            ],
            'disk' => [
                'total' => (int) ($status['disk']['total'] ?? 0),
                'used' => (int) ($status['disk']['used'] ?? 0),
            ],
            'updated_at' => now()->timestamp,
            'kernel_status' => $status['kernel_status'] ?? null,
        ];

        $cacheTime = max(300, (int) admin_setting('server_push_interval', 60) * 3);
        cache([
            CacheKey::get("SERVER_{$nodeType}_LOAD_STATUS", $nodeId) => $statusData,
            CacheKey::get("SERVER_{$nodeType}_LAST_LOAD_AT", $nodeId) => now()->timestamp,
        ], $cacheTime);
    }

    /**
     * 标记节点心跳
     */
    public static function touchNode(Server $node): void
    {
        Cache::put(
            CacheKey::get('SERVER_' . strtoupper($node->type) . '_LAST_CHECK_AT', $node->id),
            time(),
            3600
        );
    }

    /**
     * Update node metrics and load status
     */
    public static function updateMetrics(Server $node, array $metrics): void
    {
        $nodeType = strtoupper($node->type);
        $nodeId = $node->id;
        $cacheTime = max(300, (int) admin_setting('server_push_interval', 60) * 3);

        $metricsData = [
            'uptime' => (int) ($metrics['uptime'] ?? 0),
            'goroutines' => (int) ($metrics['goroutines'] ?? 0),
            'active_connections' => (int) ($metrics['active_connections'] ?? 0),
            'total_connections' => (int) ($metrics['total_connections'] ?? 0),
            'total_users' => (int) ($metrics['total_users'] ?? 0),
            'active_users' => (int) ($metrics['active_users'] ?? 0),
            'inbound_speed' => (int) ($metrics['inbound_speed'] ?? 0),
            'outbound_speed' => (int) ($metrics['outbound_speed'] ?? 0),
            'cpu_per_core' => $metrics['cpu_per_core'] ?? [],
            'load' => $metrics['load'] ?? [],
            'speed_limiter' => $metrics['speed_limiter'] ?? [],
            'gc' => $metrics['gc'] ?? [],
            'api' => $metrics['api'] ?? [],
            'ws' => $metrics['ws'] ?? [],
            'limits' => $metrics['limits'] ?? [],
            'updated_at' => now()->timestamp,
            'kernel_status' => (bool) ($metrics['kernel_status'] ?? false),
        ];

        Cache::put(
            CacheKey::get('SERVER_' . $nodeType . '_METRICS', $nodeId),
            $metricsData,
            $cacheTime
        );
    }

    /**
     * 根据协议类型和标识获取服务器
     * @param int $serverId
     * @param string $serverType
     * @return Server|null
     */
    public static function getServer($serverId, ?string $serverType = null): Server | null
    {
        $base = Server::query()
            ->when($serverType, function ($query) use ($serverType) {
                $query->where('type', Server::normalizeType($serverType));
            });

        // F-P-30-02 (conflict-adjusted, see the batch build record):
        // the receipt for this finding objects to code-first
        // resolution — when one node's numeric code equals another
        // node's id, an id lookup silently lands on the code owner.
        // Code-first is however a PINNED contract of the Batch5
        // collision work (Batch5CollisionTest: a WS connect whose
        // node_id collides with another node's code must register
        // under the code owner — the credential is bound to the
        // resolved node, D-P1-01), so the precedence is NOT changed
        // here; flipping it is a chief-review decision that must
        // weigh the two batches against each other. What this
        // change removes is the SILENCE: when an identifier matches
        // one node by id and a different node by code, the collision
        // is logged as an operator-visible conflict instead of
        // passing unnoticed.
        $byId = (clone $base)->where('id', $serverId)->first();
        $byCode = (clone $base)->where('code', $serverId)->first();
        if ($byId && $byCode && (int) $byCode->id !== (int) $byId->id) {
            Log::warning('server.get_server.ambiguous_identifier', [
                'identifier' => (string) $serverId,
                'id_match' => (int) $byId->id,
                'code_match' => (int) $byCode->id,
            ]);
        }
        $server = $byCode ?? $byId;

        if ($server && !self::isAgentDeliverable($server)) {
            return null;
        }

        return $server;
    }
}

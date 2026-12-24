<?php

namespace App\Services;

use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Jobs\TrafficFetchJob;
use App\Models\BalanceLog;
use App\Models\Order;
use App\Models\Plan;
use App\Models\Server;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Services\TrafficResetService;
use App\Models\TrafficResetLog;
use App\Utils\Helper;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Exceptions\TrafficBatchConflictException;

class UserService
{
    /**
     * Get the remaining days until the next traffic reset for a user.
     * This method reuses the TrafficResetService logic for consistency.
     */
    public function getResetDay(User $user): ?int
    {
        // Use TrafficResetService to calculate the next reset time
        $trafficResetService = app(TrafficResetService::class);
        $nextResetTime = $trafficResetService->calculateNextResetTime($user);

        if (!$nextResetTime) {
            return null;
        }

        // Calculate the remaining days from now to the next reset time
        $now = time();
        $resetTimestamp = $nextResetTime->timestamp;

        if ($resetTimestamp <= $now) {
            return 0; // Reset time has passed or is now
        }

        // Calculate the difference in days (rounded up)
        $daysDifference = ceil(($resetTimestamp - $now) / 86400);

        return (int) $daysDifference;
    }

    public function isAvailable(User $user)
    {
        $trafficAvailable = $user->hasUnlimitedTraffic() || (bool) $user->transfer_enable;
        if (!$user->banned && $trafficAvailable && ($user->expired_at > time() || $user->expired_at === NULL)) {
            return true;
        }
        return false;
    }

    public function getAvailableUsers()
    {
        return User::query()
            ->leftJoin('v2_plan', 'v2_plan.id', '=', 'v2_user.plan_id')
            ->where(function ($query) {
                $query->whereRaw('v2_plan.machine_region_required = 1')
                    ->orWhereRaw('v2_user.u + v2_user.d < v2_user.transfer_enable');
            })
            ->where(function ($query) {
                $query->where('v2_user.expired_at', '>=', time())
                    ->orWhereNull('v2_user.expired_at');
            })
            ->where('v2_user.banned', 0)
            ->select('v2_user.*')
            ->get();
    }

    public function getUnavailableUsers()
    {
        return $this->getUnAvailbaleUsers();
    }

    /** @deprecated Misspelled name kept for existing callers; use getUnavailableUsers(). */
    public function getUnAvailbaleUsers()
    {
        return User::where(function ($query) {
            $query->where('expired_at', '<', time())
                ->orWhere('expired_at', 0);
        })
            ->where(function ($query) {
                $query->where('plan_id', NULL)
                    ->orWhere('transfer_enable', 0);
            })
            ->get();
    }

    public function getUsersByIds($ids)
    {
        return User::whereIn('id', $ids)->get();
    }

    public function getAllUsers(int $limit = 1000)
    {
        // F-P-33-20: never load the whole user table unbounded; the
        // default cap is a builder-chosen bound pending reviewer
        // confirmation (see build notes).
        return User::query()->orderBy('id')->limit(max(1, $limit))->get();
    }

    /**
     * Adjust a user's spendable balance atomically with a `suzu_balance_logs` entry.
     *
     * Note: Pre-launch balance history cannot be reconstructed (上线前历史不可重构);
     * ledger continuity starts from each user's `opening_snapshot` row.
     */
    public function addBalance(
        int $userId,
        int $balance,
        ?string $sourceType = null,
        ?string $sourceRef = null,
        ?string $idempotencyKey = null
    ): bool {
        $normalizedSourceType = $sourceType !== null ? trim($sourceType) : '';
        $normalizedSourceRef = $sourceRef !== null ? trim($sourceRef) : '';
        $normalizedKey = $idempotencyKey !== null ? trim($idempotencyKey) : '';

        $hasExplicitIdentity = $normalizedSourceType !== '' || $normalizedKey !== '';
        $resolvedSourceType = $normalizedSourceType !== ''
            ? $normalizedSourceType
            : ($hasExplicitIdentity ? 'explicit' : BalanceLog::SOURCE_UNREGISTERED_CALLER);
        $resolvedSourceRef = $normalizedSourceRef !== '' ? $normalizedSourceRef : null;
        $resolvedIdempotencyKey = $normalizedKey !== '' ? $normalizedKey : null;

        if (!$hasExplicitIdentity) {
            // Unidentified call sites must still generate a unique key and record a
            // ledger entry inside the same transaction (no silent unlogged path).
            $resolvedIdempotencyKey = 'auto:' . (string) Str::uuid();
            if ($resolvedSourceRef === null) {
                $resolvedSourceRef = $this->resolveBalanceCallerRef();
            }
        }

        $resolvedSourceType = mb_substr($resolvedSourceType, 0, 64);
        $resolvedSourceRef = $resolvedSourceRef !== null ? mb_substr($resolvedSourceRef, 0, 191) : null;
        // F-P-33-15: never truncate an idempotency key to the column
        // width — two distinct keys sharing a 191-char prefix would
        // collide and the second credit would be silently treated
        // as a replay. Over-long keys are stored as their sha256
        // digest (deterministic, collision-resistant, fits the
        // column), so distinct keys stay distinct.
        if ($resolvedIdempotencyKey !== null && mb_strlen($resolvedIdempotencyKey) > 191) {
            $resolvedIdempotencyKey = 'sha256:' . hash('sha256', $resolvedIdempotencyKey);
        }

        return DB::transaction(function () use (
            $userId,
            $balance,
            $resolvedSourceType,
            $resolvedSourceRef,
            $resolvedIdempotencyKey
        ): bool {
            $user = User::lockForUpdate()->find($userId);
            if (!$user) {
                return false;
            }

            if ($resolvedIdempotencyKey !== null) {
                $existing = BalanceLog::where('idempotency_key', $resolvedIdempotencyKey)->lockForUpdate()->first();
                if ($existing !== null) {
                    return (int) $existing->user_id === $userId
                        && (int) $existing->delta === $balance;
                }
            }

            $newBalance = (int) $user->balance + $balance;
            if ($newBalance < 0) {
                return false;
            }

            $user->balance = $newBalance;
            if (!$user->save()) {
                throw new \RuntimeException('Failed to update user balance.');
            }

            BalanceLog::forceCreate([
                'user_id' => $user->id,
                'delta' => $balance,
                'balance_after' => $newBalance,
                'source_type' => $resolvedSourceType,
                'source_ref' => $resolvedSourceRef,
                'idempotency_key' => $resolvedIdempotencyKey,
            ]);

            return true;
        });
    }

    private function resolveBalanceCallerRef(): ?string
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 4);
        $callSite = $trace[1] ?? null;
        $caller = $trace[2] ?? null;
        if (is_array($caller) && !empty($caller['class']) && !empty($caller['function'])) {
            $line = isset($callSite['line']) ? ':' . $callSite['line'] : '';
            return mb_substr($caller['class'] . '::' . $caller['function'] . $line, 0, 191);
        }
        if (is_array($callSite) && !empty($callSite['file'])) {
            $line = isset($callSite['line']) ? ':' . $callSite['line'] : '';
            $fn = is_array($caller) && !empty($caller['function']) ? $caller['function'] : null;
            return mb_substr(basename($callSite['file']) . ($fn !== null ? '::' . $fn : '') . $line, 0, 191);
        }
        return null;
    }

    public function isNotCompleteOrderByUserId(int $userId): bool
    {
        $order = Order::whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING])
            ->where('user_id', $userId)
            ->first();
        if (!$order) {
            return false;
        }
        return true;
    }

    /** SB-TA-003: per-item delta sanity bound (1 PiB per user per batch). */
    public const MAX_TRAFFIC_DELTA = 1_000_000_000_000_000;

    /**
     * @param array|null $batchMeta SB-TA-001/002/004 batch envelope for
     *   agents that speak the persistent batch-id protocol:
     *   ['batch_id' => string, 'collected_from' => int, 'collected_to' => int].
     *   Null for legacy agents: the panel keeps the AUD-022 content-hash
     *   fallback, which can suppress identical independent samples.
     */
    public function trafficFetch(Server $server, string $protocol, array $data, ?array $batchMeta = null)
    {
        $batchId = $batchMeta['batch_id'] ?? null;
        $timestamp = strtotime(date('Y-m-d'));
        if (!is_string($batchId) || $batchId === '') {
            // Compatibility only. Remove this fallback and its V1 callers
            // after legacy senders are retired and dedup warnings are reviewed.
            [$server, $protocol, $data] = $this->prepareTraffic($server, $protocol, $data);
            foreach (array_chunk($data, 1000, true) as $chunk) {
                $hash = TrafficBatchGuard::hashFor((int) $server['id'], $protocol, $chunk);
                TrafficFetchJob::dispatch($server, $chunk, $protocol, $timestamp, $hash);
                StatUserJob::dispatch($server, $chunk, $protocol, 'd', $hash, null, null, $timestamp);
                StatServerJob::dispatch($server, $chunk, $protocol, 'd', $hash, null, null, $timestamp);
            }
            return;
        }

        $batchId = substr($batchId, 0, 64);
        $serverId = (int) $server->id;
        $from = isset($batchMeta['collected_from']) ? (int) $batchMeta['collected_from'] : null;
        $to = isset($batchMeta['collected_to']) ? (int) $batchMeta['collected_to'] : null;
        $receiptHash = TrafficBatchGuard::keyForBatchId($serverId, $batchId, -1);
        $original = $data;
        ksort($original, SORT_STRING);
        $digest = hash('sha256', json_encode([$original, $from, $to], JSON_THROW_ON_ERROR));

        // Reserve the batch identity first. The reservation and every chunk
        // commit together, before any processor can book traffic.
        $jobs = DB::transaction(function () use ($server, $serverId, $protocol, $data, $batchId, $receiptHash, $digest, $from, $to, $timestamp) {
            if (!TrafficBatchGuard::reserveReceipt($receiptHash, $serverId, $batchId, $digest)) {
                return [];
            }

            [$server, $protocol, $data] = $this->prepareTraffic($server, $protocol, $data);
            $jobs = [];
            $chunks = array_chunk($data, 1000, true);
            foreach ($chunks as $seq => $chunk) {
                $key = TrafficBatchGuard::keyForBatchId($serverId, $batchId, $seq);
                $contentHash = TrafficBatchGuard::hashFor($serverId, $protocol, $chunk);
                $payload = [
                    'protocol' => $protocol,
                    'timestamp' => $timestamp,
                    'server' => ['id' => $serverId, 'rate' => $server['rate'] ?? 1, 'type' => $server['type'] ?? null],
                    'data' => $chunk,
                    'collected_from' => $from,
                    'collected_to' => $to,
                    'batch_id' => $batchId,
                ];
                $result = TrafficBatchGuard::receiveIdentified($key, $serverId, $contentHash, json_encode($payload, JSON_THROW_ON_ERROR), $receiptHash);
                if ($result === TrafficBatchGuard::RECEIPT_CONFLICT) {
                    throw new TrafficBatchConflictException($serverId, $batchId);
                }
                if ($result === TrafficBatchGuard::RECEIPT_OK) {
                    $jobs[] = [$key, $contentHash, $payload];
                }
            }

            // Pre-upgrade inbox rows have no raw digest. Adopt only a
            // matching prefix, and refuse a retry that omits a stored chunk.
            $nextKey = TrafficBatchGuard::keyForBatchId($serverId, $batchId, count($chunks));
            if (DB::table('suzu_traffic_batches')->where('batch_hash', $nextKey)->exists()) {
                throw new TrafficBatchConflictException($serverId, $batchId);
            }
            return $jobs;
        });

        foreach ($jobs as [$key, $contentHash, $payload]) {
            try {
                TrafficBatchGuard::dispatchMissingProcessors($key, $contentHash, $payload);
            } catch (\Throwable $e) {
                Log::error('traffic batch dispatch failed after durable receipt', [
                    'batch_id' => $batchId, 'batch_hash' => $key, 'exception' => $e->getMessage(),
                ]);
            }
        }
    }

    private function prepareTraffic(Server $server, string $protocol, array $data): array
    {
        $server->rate = $server->getCurrentRate();
        $snapshot = $server->toArray();
        [$snapshot, $protocol, $data] = HookManager::filter('traffic.process.before', [$snapshot, $protocol, $data]);
        [$snapshot, $protocol, $data] = HookManager::filter('traffic.before_process', [$snapshot, $protocol, $data]);

        return [$snapshot, $protocol, $this->validateTrafficData($server, is_array($data) ? $data : [])];
    }

    /**
     * SB-TA-003 validation for one traffic batch.
     *
     * Authorization scope: the panel keeps no historical group-membership
     * snapshot, so membership is judged against the user's CURRENT group.
     * Node user lists are issued per group, so an out-of-group report is
     * either forged or cross-node confusion; the narrow window of traffic
     * collected just before a legitimate group change may be refused and
     * is logged (server, user, values) for manual reconciliation instead
     * of being silently dropped. Nodes with no declared groups keep the
     * legacy behaviour — there is no authorized set to judge against.
     */
    private function validateTrafficData(Server $server, array $data): array
    {
        $clean = [];
        $candidateIds = [];
        foreach ($data as $uid => $v) {
            $uid = (int) $uid;
            if (!is_array($v) || count($v) !== 2 || !is_numeric($v[0] ?? null) || !is_numeric($v[1] ?? null)) {
                \Illuminate\Support\Facades\Log::warning('traffic item rejected: malformed delta', [
                    'server_id' => $server->id, 'user_id' => $uid, 'value' => $v,
                ]);
                continue;
            }
            $up = $v[0] + 0;
            $down = $v[1] + 0;
            if ($up != floor($up) || $down != floor($down) || $up < 0 || $down < 0
                || $up > self::MAX_TRAFFIC_DELTA || $down > self::MAX_TRAFFIC_DELTA) {
                \Illuminate\Support\Facades\Log::warning('traffic item rejected: delta out of bounds', [
                    'server_id' => $server->id, 'user_id' => $uid, 'value' => $v,
                ]);
                continue;
            }
            $clean[$uid] = [(int) $up, (int) $down];
            $candidateIds[] = $uid;
        }

        $groupIds = $server->group_ids ?? [];
        if (!empty($groupIds) && !empty($candidateIds)) {
            $authorized = User::whereIn('id', $candidateIds)
                ->whereIn('group_id', $groupIds)
                ->pluck('id')
                ->map(fn($id) => (int) $id)
                ->all();
            $authorizedSet = array_flip($authorized);
            foreach (array_keys($clean) as $uid) {
                if (!isset($authorizedSet[$uid])) {
                    \Illuminate\Support\Facades\Log::warning('traffic item rejected: user outside node groups', [
                        'server_id' => $server->id, 'user_id' => $uid, 'value' => $clean[$uid],
                    ]);
                    unset($clean[$uid]);
                }
            }
        }

        return $clean;
    }

    /**
     * 获取用户流量信息（增加重置检查）
     */
    public function getUserTrafficInfo(User $user): array
    {
        // 检查是否需要重置流量
        app(TrafficResetService::class)->checkAndReset($user, TrafficResetLog::SOURCE_USER_ACCESS);

        // 重新获取用户数据（可能已被重置）
        $user->refresh();

        return [
            'upload' => $user->u ?? 0,
            'download' => $user->d ?? 0,
            'total_used' => $user->getTotalUsedTraffic(),
            'total_available' => $user->transfer_enable ?? 0,
            'remaining' => $user->getRemainingTraffic(),
            'usage_percentage' => $user->getTrafficUsagePercentage(),
            'next_reset_at' => $user->next_reset_at,
            'last_reset_at' => $user->last_reset_at,
            'reset_count' => $user->reset_count,
        ];
    }

    /**
     * 创建用户
     */
    public function createUser(array $data, ?callable $tokenGenerator = null): User
    {
        $user = new User();

        // 基本信息
        $user->email = $data['email'];
        // D-P1-12: a missing password must never silently default to a
        // publicly known value (previously: the email itself). Non-system
        // callers that omit/empty the password get an exception. System
        // batch generation may opt in explicitly with
        // 'system_generated' => true: the account then receives an
        // unguessable random placeholder that nobody knows, so the only
        // way in is the email password-reset flow.
        $password = $data['password'] ?? null;
        if (!is_string($password) || $password === '') {
            if (empty($data['system_generated'])) {
                throw new \InvalidArgumentException('createUser requires an explicit password; refusing to default to a known value.');
            }
            $password = Str::random(64);
            $user->passwordWasPlaceholder = true;
        }
        $user->password = Hash::make($password);
        $user->uuid = Helper::guid(true);
        // SG-04-R2-R1: initial assignment goes through the same guarded
        // cross-column uniqueness check as rotations (W-4 coverage).
        $user->token = app(SubscriptionTokenService::class)->issueInitialToken($tokenGenerator);

        // 默认设置
        $user->remind_expire = admin_setting('default_remind_expire', 1);
        $user->remind_traffic = admin_setting('default_remind_traffic', 1);
        $user->expired_at = null;

        // 可选字段
        $this->setOptionalFields($user, $data);

        // 处理计划
        if (isset($data['plan_id'])) {
            $this->setPlanForUser($user, $data['plan_id'], $data['expired_at'] ?? null);
        } else {
            $this->setTryOutPlan(user: $user);
        }

        return $user;
    }

    /**
     * SG-04-R2-R1-R1: create + INSERT inside ONE rotation-guard
     * transaction, so the cross-column check, the token assignment and
     * the actual persistence are atomic. createUser()'s contract is
     * unchanged; callers without their own outer transaction (public
     * registration, single admin create) must use this entry point.
     * Callers that already wrap creation in an outer transaction (the
     * admin batch generators) are equally covered: the guard lock
     * taken by issueInitialToken() inside is held to their commit.
     */
    public function createUserPersisted(array $data, ?callable $tokenGenerator = null): User
    {
        $user = app(SubscriptionTokenService::class)->runGuarded(function () use ($data, $tokenGenerator) {
            $user = $this->createUser($data, $tokenGenerator);
            $user->save();
            return $user;
        });
        // Shard B2: trial grants and admin-created paid plans get
        // their attribution through the attribution service (§3.2 /
        // §3.3 trigger points), never by writing the fields here.
        $this->applyAttributionAfterCreation($user);
        return $user;
    }

    /**
     * Shard B2 post-creation attribution hook (design §3.2/§3.3):
     * a fresh trial user receives the temporary attribution
     * (shard 1, kind=2, via ShardAttributionService::grantTrial —
     * "试用授予改走临时归属"); a user created directly on plan 3/5
     * (admin creation) goes through the admin-assignment allocation
     * path. Callers that persist users themselves (the admin batch
     * generators) must call this after each save.
     *
     * Failure discipline: account creation must not fail because of
     * attribution — a ShardException (e.g. no qualified shard yet,
     * or group 1 still uncalibrated before B5) is logged and the
     * account stays visible to shard:inspect / the INV-14 catch-up
     * instead of being silently illegal.
     */
    public function applyAttributionAfterCreation(User $user, string $actor = 'system'): void
    {
        $planId = $user->plan_id === null ? null : (int) $user->plan_id;
        if ($planId === null) {
            return;
        }
        $service = app(\App\Services\Shard\ShardAttributionService::class);
        try {
            $trialPlanId = (int) admin_setting('try_out_plan_id', 0);
            if ($trialPlanId > 0 && $planId === $trialPlanId) {
                $service->grantTrial($user, $actor);
                return;
            }
            if (in_array($planId, \App\Services\Shard\ShardAttributionService::PAID_PLAN_IDS, true)) {
                $plan = Plan::find($planId);
                if ($plan) {
                    $service->ensureAttributionForAdminAssignment($user, $plan, $actor);
                }
            }
        } catch (\App\Services\Shard\ShardException $e) {
            Log::warning('shard.attribution.after_creation_deferred', [
                'user_id' => (int) $user->id, 'plan_id' => $planId, 'reason' => $e->reason,
            ]);
        } catch (\Throwable $e) {
            Log::error('shard.attribution.after_creation_error', [
                'user_id' => (int) $user->id, 'plan_id' => $planId, 'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Shard B2 post-plan-change attribution hook (§3.6 admin plan
     * change path): when an admin moves a user ONTO plan 3/5, the
     * attribution follows through the admin-assignment path; moving
     * to an enterprise plan freezes the attribution in place (§3.2)
     * and needs no action. Same failure discipline as
     * applyAttributionAfterCreation().
     */
    public function applyAttributionAfterPlanChange(User $user, string $actor): void
    {
        $planId = $user->plan_id === null ? null : (int) $user->plan_id;
        if ($planId === null
            || !in_array($planId, \App\Services\Shard\ShardAttributionService::PAID_PLAN_IDS, true)) {
            return;
        }
        $plan = Plan::find($planId);
        if (!$plan) {
            return;
        }
        try {
            app(\App\Services\Shard\ShardAttributionService::class)
                ->ensureAttributionForAdminAssignment($user, $plan, $actor);
        } catch (\App\Services\Shard\ShardException $e) {
            Log::warning('shard.attribution.after_plan_change_deferred', [
                'user_id' => (int) $user->id, 'plan_id' => $planId, 'reason' => $e->reason,
            ]);
        } catch (\Throwable $e) {
            Log::error('shard.attribution.after_plan_change_error', [
                'user_id' => (int) $user->id, 'plan_id' => $planId, 'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * 设置可选字段
     */
    // R2-P2-071 (F-P-33-17): privileged optional fields. These set
    // traffic quota, group, speed limit and expiry directly, so
    // they may only be applied when the caller explicitly opts in
    // with 'privileged_fields' => true - a marker only server-side
    // system/admin code paths may set. A caller that merely passes
    // request-shaped data through (registration-shaped arrays,
    // future user-facing callers) can no longer mint quota, change
    // group or extend expiry by including these keys. The plan
    // path (setPlanForUser) is unaffected: it derives group /
    // transfer_enable / speed_limit from the plan row itself and
    // applies an explicit expired_at argument on its own.
    private const PRIVILEGED_OPTIONAL_FIELDS = [
        'transfer_enable',
        'group_id',
        'speed_limit',
        'expired_at',
    ];

    private function setOptionalFields(User $user, array $data): void
    {
        $optionalFields = [
            'invite_user_id',
            'telegram_id',
            'group_id',
            'speed_limit',
            'expired_at',
            'transfer_enable'
        ];

        foreach ($optionalFields as $field) {
            if (in_array($field, self::PRIVILEGED_OPTIONAL_FIELDS, true)
                && empty($data['privileged_fields'])) {
                continue;
            }
            if (array_key_exists($field, $data)) {
                // FIX-P8 (F-G-01-174): a telegram_id may belong to at most
                // one account; reject an explicit duplicate here with a
                // clear error instead of relying on the DB unique index
                // alone (the index remains the final arbiter).
                if ($field === 'telegram_id' && $data[$field] !== null && $data[$field] !== '') {
                    $holder = User::where('telegram_id', $data[$field])
                        ->when($user->exists, fn ($query) => $query->where('id', '!=', $user->id))
                        ->lockForUpdate()
                        ->first();
                    if ($holder) {
                        throw new \InvalidArgumentException(
                            'telegram_id ' . $data[$field] . ' is already bound to another user account.'
                        );
                    }
                }
                $user->{$field} = $data[$field];
            }
        }
    }

    /**
     * TRAFFIC-TOPUP R3 (GPT MUSTFIX M-03-R2): run a plan cover —
     * "close live topup grants, then overwrite plan + transfer_enable"
     * — as ONE atomic unit under the user row lock.
     *
     * For a persisted user the whole sequence runs inside a single
     * DB::transaction: re-read + lockForUpdate the user row, close
     * the grants on that locked row, apply $apply to the locked row,
     * save it, and register the afterCommit cache invalidation. The
     * lock is held until this transaction (or an outer caller's
     * transaction, e.g. GiftCardService::redeem()) commits, so a
     * concurrent claim can never observe the gap "records closed but
     * TE not yet overwritten", and a failure anywhere after the close
     * rolls the close back with everything else. The caller's
     * instance is re-synced from the locked row afterwards, so a
     * later save() on it cannot resurrect pre-cover values.
     *
     * For a not-yet-persisted user (createUser flow) there is no row
     * to lock and no topup record can exist (records key off a real
     * user id), so $apply runs directly on the instance and the
     * caller remains responsible for saving it — unchanged R2
     * contract for that path.
     *
     * @param callable(User): void $apply
     */
    private function coverPlanAtomically(User $user, string $trigger, callable $apply): void
    {
        if (!$user->exists || !$user->id) {
            $apply($user);
            return;
        }
        DB::transaction(function () use ($user, $trigger, $apply) {
            $locked = User::where('id', $user->id)->lockForUpdate()->first();
            if (!$locked) {
                // R4 M-03-R2: a PERSISTED user whose row cannot be
                // found under the lock has vanished — abort the cover
                // instead of falling back to saving through the stale
                // caller instance (which could resurrect the row or
                // commit a record close with no cover). The
                // unpersisted-new-user branch above is unaffected.
                throw new \RuntimeException('套餐覆盖失败：用户行不存在');
            }
            $topup = app(TrafficTopupService::class);
            $closed = $topup->supersedeAppliedRecords($locked, $trigger);
            // R4 M-06-R1-A: snapshot the subscription fields the cover
            // may change, so cache invalidation can be registered when
            // the cover ACTUALLY changed TE / subscription state —
            // not only when it happened to close an applied record.
            $beforeCover = collect(['transfer_enable', 'plan_id', 'group_id', 'speed_limit', 'device_limit', 'expired_at'])
                ->mapWithKeys(fn ($k) => [$k => $locked->getAttribute($k)])->all();
            $apply($locked);
            // R4 M-03-R2-A: Eloquent save() can fail by returning
            // false (a saving listener cancelling the save), not only
            // by throwing. Without this check the transaction would
            // still commit the grant close while the cover itself was
            // never persisted — the exact split state R2 removed.
            if (!$locked->save()) {
                throw new \RuntimeException('套餐覆盖保存失败');
            }
            $coverChanged = collect($beforeCover)
                ->contains(fn ($v, $k) => $locked->getAttribute($k) != $v);
            if ($closed['closed'] > 0 || $coverChanged) {
                $topup->clearUserCacheAfterCommit($locked);
            }
            // Re-sync the caller's instance (attributes + original
            // baseline) so its next save() is a no-op for these
            // fields instead of a stale overwrite.
            $user->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * 为用户设置计划
     */
    private function setPlanForUser(User $user, int $planId, ?int $expiredAt = null): void
    {
        $plan = Plan::find($planId);
        if (!$plan)
            return;

        // TRAFFIC-TOPUP R3 (M-03-R2): the transfer_enable overwrite
        // below is an authoritative cover — grants are closed on the
        // locked row inside the same transaction that saves the
        // overwrite (see coverPlanAtomically). R2 called
        // supersedeForUserId() here, whose private transaction
        // committed (and released the lock) before the overwrite was
        // even applied to the instance, let alone saved.
        $this->coverPlanAtomically($user, 'admin_set_plan', function (User $u) use ($plan, $expiredAt) {
            $u->plan_id = $plan->id;
            $u->group_id = $plan->group_id;
            $u->transfer_enable = $plan->transfer_enable * 1073741824;
            $u->speed_limit = $plan->speed_limit;

            if ($expiredAt) {
                $u->expired_at = $expiredAt;
            }
        });
    }

    /**
     * 为用户分配一个新套餐或续费现有套餐
     *
     * @param User $user 用户模型
     * @param Plan $plan 套餐模型
     * @param int $validityDays 购买天数
     * @return User 更新后的用户模型
     */
    public function assignPlan(User $user, Plan $plan, int $validityDays): User
    {
        // TRAFFIC-TOPUP R3 (M-03-R2): same cover rule as
        // setPlanForUser, with the same atomicity: grant close, plan
        // overwrite and save share one transaction and one user row
        // lock (see coverPlanAtomically). When the caller already
        // runs a transaction — GiftCardService::redeem() locks the
        // user row and calls this method inside it — the nested
        // transaction joins the outer one and the lock is held to
        // the outer commit, so that path was and stays atomic.
        if (!$user->exists || !$user->id) {
            $user->plan_id = $plan->id;
            $user->group_id = $plan->group_id;
            $user->transfer_enable = $plan->transfer_enable * 1073741824;
            $user->speed_limit = $plan->speed_limit;
            $user->device_limit = $plan->device_limit;
            if ($validityDays > 0) {
                $user = $this->extendSubscription($user, $validityDays);
            }
            $user->save();
            // F-P-33-23: the persisted branch below runs the shard
            // attribution hook after the cover; the unpersisted
            // branch must not skip it, or a fresh user assigned
            // plan 3/5 here would miss attribution entirely.
            $this->applyAttributionAfterPlanChange($user, 'system');
            return $user;
        }
        $this->coverPlanAtomically($user, 'admin_assign', function (User $u) use ($plan, $validityDays) {
            $u->plan_id = $plan->id;
            $u->group_id = $plan->group_id;
            $u->transfer_enable = $plan->transfer_enable * 1073741824;
            $u->speed_limit = $plan->speed_limit;
            $u->device_limit = $plan->device_limit;
            if ($validityDays > 0) {
                $this->extendSubscription($u, $validityDays);
            }
        });
        // Shard B2 (§3.6 admin assignment path): assigning plan 3/5
        // to a persisted user routes the attribution through the
        // attribution service; assigning an enterprise plan freezes
        // the existing attribution untouched (§3.2).
        $user->refresh();
        $this->applyAttributionAfterPlanChange($user, 'system');
        return $user;
    }

    /**
     * 延长用户的订阅有效期
     *
     * @param User $user 用户模型
     * @param int $days 延长天数
     * @return User 更新后的用户模型
     */
    public function extendSubscription(User $user, int $days): User
    {
        $currentExpired = $user->expired_at ?? time();
        $user->expired_at = max($currentExpired, time()) + ($days * 86400);

        return $user;
    }

    /**
     * 设置试用计划
     */
    private function setTryOutPlan(User $user): void
    {
        if (!(int) admin_setting('try_out_plan_id', 0))
            return;

        $plan = Plan::find(admin_setting('try_out_plan_id'));
        if (!$plan)
            return;

        // TRAFFIC-TOPUP R3 (M-03-R2 evidence for the remaining plan
        // cover entry): the only caller is createUser(), which runs
        // this on a not-yet-persisted user — no user row exists yet,
        // so no topup record can exist and there is nothing to close;
        // coverPlanAtomically's unpersisted branch therefore applies
        // the overwrite directly. Routing through the helper anyway
        // keeps the guarantee if a future caller ever passes a
        // persisted user: the cover becomes atomic instead of silent.
        $this->coverPlanAtomically($user, 'admin_tryout', function (User $u) use ($plan) {
            $u->transfer_enable = $plan->transfer_enable * 1073741824;
            $u->plan_id = $plan->id;
            $u->group_id = $plan->group_id;
            $u->expired_at = time() + (admin_setting('try_out_hour', 1) * 3600);
            $u->speed_limit = $plan->speed_limit;
        });
    }
}

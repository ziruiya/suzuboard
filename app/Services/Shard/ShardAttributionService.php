<?php

namespace App\Services\Shard;

use App\Models\Order;
use App\Models\Plan;
use App\Models\ServerShard;
use App\Models\ShardFulfillmentException;
use App\Models\ShardMove;
use App\Models\User;
use App\Models\UserShardLog;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * ShardAttributionService — the ONLY business entry point for user
 * attribution changes (design-final-20261218 §3.4; contract INV-10
 * boundary N03: after B2, every business repair goes through here;
 * the B1 backfill command remains the controlled exception for the
 * initial migration only).
 *
 * Covered changes: first-purchase allocation (auto_assign), trial
 * grant (trial_grant), legacy conversion, admin assignment, repair.
 * Moves (admin_move / shard_close) are executed by the B5 move
 * process on top of the same lock protocol; this batch only provides
 * the coordination primitives and counts prepared moves as target
 * pre-occupancy (§3.1).
 *
 * Lock protocol (§3.4, INV-12): inside the caller's transaction the
 * user row is locked first (order-open and the admin cover paths
 * already hold it), then candidate v2_server_shard rows are locked
 * FOR UPDATE in ascending id order. All counts that feed a decision
 * are CURRENT reads taken after the shard locks are held: on MySQL
 * they run on a dedicated second connection whose autocommit reads
 * see exactly the committed state — which is precise because every
 * attribution write commits while holding the shard locks, so once
 * this transaction owns the locks no committed attribution can be
 * missing from the count, and no concurrent allocator can be
 * mid-write. (Plain consistent reads on the caller's connection
 * would use the transaction snapshot taken before the locks and
 * could miss a just-committed allocation.)
 *
 * Allocation ignores capacity. NULL capacity still fails closed for
 * explicit repairToTarget and capacity-checked move targets.
 */
final class ShardAttributionService
{
    public const KIND_UNASSIGNED = 0;
    public const KIND_FORMAL = 1;
    public const KIND_TEMPORARY = 2;
    public const KIND_LEGACY = 3;

    public const REASON_AUTO_ASSIGN = 'auto_assign';
    public const REASON_TRIAL_GRANT = 'trial_grant';
    public const REASON_ADMIN_MOVE = 'admin_move';
    public const REASON_BACKFILL = 'backfill';
    public const REASON_SHARD_CLOSE = 'shard_close';
    public const REASON_REPAIR = 'repair';

    public const EXC_NO_CANDIDATE = 'no_candidate';
    public const EXC_ATTRIBUTION_MISSING = 'attribution_missing';
    public const EXC_GROUP_UNAVAILABLE = 'group_unavailable';
    /** B2 定死 extension of the §2.3 taxonomy — see ShardException. */
    public const EXC_AUTOSIGN_SUSPENDED = 'autosign_suspended';

    /** Plans that carry a shard attribution (design §3.2). */
    public const PAID_PLAN_IDS = [3, 5];

    /**
     * Canonical plan -> required attribution kind map (design
     * §1.2/§3.2/§5.1). This is the ONE place the plan/kind pairing
     * is listed (F-P-30-12 / F-P-30-22 / F-P-30-26):
     * ShardBoundaryScope, ShardActivationService's class-G gate,
     * ShardCompareExpectation and ShardBackfillClassifier all take
     * their pairings from here, so a plan-system change edits this
     * map (and PAID_PLAN_IDS above) instead of hunting four
     * separately hard-coded copies. Plans 6/7 are deliberately
     * absent: the enterprise identity branch carries no shard-kind
     * requirement. The plan ids themselves remain design constants
     * of the deployed plan system — externalising them into
     * settings would change operator-facing semantics and is a
     * chief-review decision, not a build-time one.
     *
     * @var array<int, int>
     */
    public const PLAN_REQUIRED_KIND = [
        1 => self::KIND_FORMAL,
        2 => self::KIND_LEGACY,
        3 => self::KIND_FORMAL,
        4 => self::KIND_TEMPORARY,
        5 => self::KIND_FORMAL,
    ];

    /** Legal shard status transitions (design §10.3: 0→1→(1⇄2)→3). */
    private const STATUS_TRANSITIONS = [
        ServerShard::STATUS_PREPARING => [ServerShard::STATUS_SERVING, ServerShard::STATUS_DISABLED],
        ServerShard::STATUS_SERVING => [ServerShard::STATUS_EXIT_ONLY, ServerShard::STATUS_DISABLED],
        ServerShard::STATUS_EXIT_ONLY => [ServerShard::STATUS_SERVING, ServerShard::STATUS_DISABLED],
        ServerShard::STATUS_DISABLED => [],
    ];

    public function __construct(private readonly ShardPhaseService $phase)
    {
    }

    public function phase(): ShardPhaseService
    {
        return $this->phase;
    }

    // ------------------------------------------------------------------
    // Order-open integration (design §4.2: same transaction as the open)
    // ------------------------------------------------------------------

    /**
     * Establish or verify the buyer's attribution inside the order-open
     * transaction. MUST be called inside a transaction with the user
     * row already locked (OrderService::open() guarantees both).
     *
     * Returns null when the attribution system must not act: the
     * phase is not activated (compatibility period — the order follows
     * the legacy flow untouched, INV-14 stage 1) or the plan carries
     * no attribution (enterprise / machine / topup plans).
     *
     * @return array{shard_id: int, kind: int, created: bool}|null
     * @throws ShardException no candidate / autosign suspended / the
     *         existing formal attribution points at an unservable
     *         shard — the caller MUST let it roll the open back and
     *         persist the exception as compensation (INV-11).
     */
    public function ensureAttributionForOpen(User $user, Plan $plan, Order $order, int $now): ?array
    {
        if (!$this->phase->isActivated()) {
            return null;
        }
        if (!in_array((int) $plan->id, self::PAID_PLAN_IDS, true)) {
            return null;
        }

        // C15 lock discipline: the branch decision MUST be taken on
        // the state read under the user-row lock, never on the
        // caller's possibly stale model. open() already holds this
        // lock (re-acquiring it in the same transaction is a no-op);
        // locking here makes the service safe for every caller and
        // serialises concurrent opens of the same user onto one
        // attribution write.
        $locked = User::query()->where('id', $user->id)->lockForUpdate()->first();
        if ($locked === null) {
            throw new ShardException(self::EXC_ATTRIBUTION_MISSING,
                "user {$user->id} vanished during open");
        }
        $user = $locked;

        $kind = (int) $user->shard_kind;
        $shardId = $user->shard_id === null ? null : (int) $user->shard_id;

        if ($shardId !== null && $kind === self::KIND_FORMAL) {
            $this->assertFormalShardServable($shardId);
            return ['shard_id' => $shardId, 'kind' => self::KIND_FORMAL, 'created' => false];
        }

        if ($shardId !== null && $kind === self::KIND_LEGACY) {
            // §3.2: a legacy holder buying plan 3/5 keeps the shard and
            // becomes formal — never re-allocated.
            $this->assertFormalShardServable($shardId);
            $this->writeAttribution($user, $shardId, self::KIND_FORMAL,
                self::REASON_AUTO_ASSIGN, (int) $order->id, 'system');
            return ['shard_id' => $shardId, 'kind' => self::KIND_FORMAL, 'created' => true];
        }

        // Temporary (trial), unassigned, or a damaged combination
        // (e.g. kind=formal with shard_id NULL): first paid purchase
        // builds the formal attribution by allocation (§3.2/§3.3).
        if (!$this->phase->autosignEnabled()) {
            throw new ShardException(self::EXC_AUTOSIGN_SUSPENDED,
                "autosign suspended; order {$order->id} waits for manual fulfilment");
        }
        $target = $this->allocate($plan, $now);
        $this->writeAttribution($user, (int) $target->id, self::KIND_FORMAL,
            self::REASON_AUTO_ASSIGN, (int) $order->id, 'system');
        return ['shard_id' => (int) $target->id, 'kind' => self::KIND_FORMAL, 'created' => true];
    }

    // ------------------------------------------------------------------
    // Trial grant (§3.2: registration trial -> temporary attribution)
    // ------------------------------------------------------------------

    /**
     * Grant the temporary trial attribution (shard 1, kind=2). Never
     * overwrites any existing attribution. Returns false when the
     * user already carries an attribution or shard 1 does not exist.
     */
    public function grantTrial(User $user, string $actor = 'system'): bool
    {
        return DB::transaction(function () use ($user, $actor) {
            $locked = User::query()->where('id', $user->id)->lockForUpdate()->first();
            if (!$locked) {
                return false;
            }
            if ((int) $locked->shard_kind !== self::KIND_UNASSIGNED || $locked->shard_id !== null) {
                return false;
            }
            // F-P-30-20: existence alone is not enough — a trial
            // attribution written onto a preparing/disabled (or
            // exit-only) shard 1 is born unusable, because
            // ShardBoundaryScope refuses those statuses. Only a
            // serving shard may receive new trial attributions.
            $shardOneStatus = ServerShard::query()->where('id', 1)->value('status');
            if ($shardOneStatus === null) {
                Log::warning('shard.trial_grant.no_shard_one', ['user_id' => (int) $locked->id]);
                return false;
            }
            if ((int) $shardOneStatus !== ServerShard::STATUS_SERVING) {
                Log::warning('shard.trial_grant.shard_one_not_serving', [
                    'user_id' => (int) $locked->id, 'status' => (int) $shardOneStatus,
                ]);
                return false;
            }
            $this->writeAttribution($locked, 1, self::KIND_TEMPORARY,
                self::REASON_TRIAL_GRANT, null, $actor);
            $user->setRawAttributes($locked->getAttributes(), true);
            return true;
        });
    }

    // ------------------------------------------------------------------
    // Admin assignment (§3.3 trigger: admin creates/assigns plan 3/5)
    // ------------------------------------------------------------------

    /**
     * The allocation path for explicit administrative acts (admin
     * account creation with a paid plan, UserService::assignPlan,
     * admin plan change). The act itself is authorised by §4.1 row 4
     * (manual open with audit); this method makes sure it never
     * leaves an unregistered illegal attribution behind:
     *  - healthy formal attribution -> returned unchanged;
     *  - legacy -> converted in place;
     *  - temporary/unassigned -> allocated under the same
     *    qualification + capacity rules as an automatic first
     *    purchase (INV-12: no bypass). The autosign switch is NOT
     *    consulted — an admin act is already the manual path.
     *
     * F-P-30-21 (deliberate asymmetry, recorded so it is not
     * mistaken for an oversight): unlike ensureAttributionForOpen
     * this method does NOT consult phase->isActivated(). The
     * INV-14 stage gate governs the AUTOMATED order-open path —
     * pre-activation it must leave every order on the legacy flow
     * untouched. An admin assignment is the opposite case: an
     * explicit, audited manual act (§4.1 row 4) performed precisely
     * so the account is not left in an illegal attribution state
     * during the compatibility period; suppressing the write here
     * would leave the admin's own assignment unregistered. The
     * write is therefore real (attribution row + audit log) in
     * both phases.
     *
     * @return array{shard_id: int, kind: int, created: bool}|null null for non-attribution plans
     * @throws ShardException when no qualified shard exists or the
     *         existing formal attribution is unservable; the caller
     *         decides how to surface it (the state stays visible to
     *         shard:inspect either way).
     */
    public function ensureAttributionForAdminAssignment(User $user, Plan $plan, string $actor): ?array
    {
        if (!in_array((int) $plan->id, self::PAID_PLAN_IDS, true)) {
            return null;
        }
        return DB::transaction(function () use ($user, $plan, $actor) {
            $locked = User::query()->where('id', $user->id)->lockForUpdate()->first();
            if (!$locked) {
                throw new RuntimeException('shard admin assignment: user row vanished');
            }
            $kind = (int) $locked->shard_kind;
            $shardId = $locked->shard_id === null ? null : (int) $locked->shard_id;

            if ($shardId !== null && $kind === self::KIND_FORMAL) {
                $this->assertFormalShardServable($shardId);
                return ['shard_id' => $shardId, 'kind' => self::KIND_FORMAL, 'created' => false];
            }
            if ($shardId !== null && $kind === self::KIND_LEGACY) {
                $this->assertFormalShardServable($shardId);
                $this->writeAttribution($locked, $shardId, self::KIND_FORMAL,
                    self::REASON_AUTO_ASSIGN, null, $actor);
                $user->setRawAttributes($locked->getAttributes(), true);
                return ['shard_id' => $shardId, 'kind' => self::KIND_FORMAL, 'created' => true];
            }
            $target = $this->allocate($plan, time());
            $this->writeAttribution($locked, (int) $target->id, self::KIND_FORMAL,
                self::REASON_AUTO_ASSIGN, null, $actor);
            $user->setRawAttributes($locked->getAttributes(), true);
            return ['shard_id' => (int) $target->id, 'kind' => self::KIND_FORMAL, 'created' => true];
        });
    }

    // ------------------------------------------------------------------
    // Repair (§3.2 / §4.3: the only path that fixes broken attribution)
    // ------------------------------------------------------------------

    /**
     * Repair a missing or illegal attribution. Idempotent: a healthy
     * formal attribution is returned unchanged and retrying a repair
     * never duplicates fulfilment (INV-11 case 4 — the order itself
     * is completed by the order checker once attribution is healthy;
     * repair deliberately does NOT resolve the order's exception row,
     * the successful open does).
     *
     * With an explicit target the target must be servable; a target
     * different from the current shard must additionally pass the
     * capacity layer (INV-12), with capacity=NULL fail-closed.
     * Without a target, a healthy historical shard is restored in
     * place; anything else goes through allocation (§3.3).
     *
     * @return array{shard_id: int|null, kind: int, changed: bool}
     * @throws ShardException
     */
    public function repairAttribution(User $user, ?int $targetShardId, string $actor, ?int $now = null): array
    {
        $now ??= time();
        return DB::transaction(function () use ($user, $targetShardId, $actor, $now) {
            $locked = User::query()->where('id', $user->id)->lockForUpdate()->first();
            if (!$locked) {
                throw new RuntimeException('shard repair: user row vanished');
            }
            $kind = (int) $locked->shard_kind;
            $shardId = $locked->shard_id === null ? null : (int) $locked->shard_id;

            if ($targetShardId !== null) {
                return $this->repairToTarget($locked, $shardId, $kind, $targetShardId, $actor, $now, $user);
            }

            if ($shardId !== null) {
                $shard = ServerShard::query()->where('id', $shardId)->lockForUpdate()->first();
                if ($shard && in_array((int) $shard->status,
                    [ServerShard::STATUS_SERVING, ServerShard::STATUS_EXIT_ONLY], true)) {
                    if ($kind === self::KIND_FORMAL) {
                        return ['shard_id' => $shardId, 'kind' => $kind, 'changed' => false];
                    }
                    // Historical shard still servable: restore the kind in place.
                    $this->writeAttribution($locked, $shardId, self::KIND_FORMAL,
                        self::REASON_REPAIR, null, $actor);
                    $user->setRawAttributes($locked->getAttributes(), true);
                    return ['shard_id' => $shardId, 'kind' => self::KIND_FORMAL, 'changed' => true];
                }
            }

            $plan = $locked->plan_id !== null ? Plan::find($locked->plan_id) : null;
            if ($plan === null || !in_array((int) $plan->id, self::PAID_PLAN_IDS, true)) {
                throw new ShardException(self::EXC_ATTRIBUTION_MISSING,
                    "user {$locked->id} holds no attribution-bearing plan; nothing to repair towards");
            }
            $target = $this->allocate($plan, $now);
            $this->writeAttribution($locked, (int) $target->id, self::KIND_FORMAL,
                self::REASON_REPAIR, null, $actor);
            $user->setRawAttributes($locked->getAttributes(), true);
            return ['shard_id' => (int) $target->id, 'kind' => self::KIND_FORMAL, 'changed' => true];
        });
    }

    private function repairToTarget(User $locked, ?int $shardId, int $kind, int $targetShardId,
        string $actor, int $now, User $syncBack): array
    {
        $ids = array_values(array_unique(array_filter([$shardId, $targetShardId])));
        $shards = ServerShard::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $target = $shards->get($targetShardId);
        if (!$target) {
            throw new ShardException(self::EXC_GROUP_UNAVAILABLE, "repair target shard {$targetShardId} does not exist");
        }
        $status = (int) $target->status;
        $sameShard = $shardId === $targetShardId;
        if ($status === ServerShard::STATUS_EXIT_ONLY && !$sameShard) {
            throw new ShardException(self::EXC_GROUP_UNAVAILABLE,
                "repair target shard {$targetShardId} is exit-only and cannot receive users");
        }
        if (!in_array($status, [ServerShard::STATUS_SERVING, ServerShard::STATUS_EXIT_ONLY], true)) {
            throw new ShardException(self::EXC_GROUP_UNAVAILABLE,
                "repair target shard {$targetShardId} is not servable (status {$status})");
        }
        if (!$sameShard) {
            if ($target->capacity === null) {
                throw new ShardException(self::EXC_NO_CANDIDATE,
                    "repair target shard {$targetShardId} has no calibrated capacity (fail-closed)");
            }
            $occupancy = $this->occupancyCount($targetShardId, $now, $this->countConnection());
            if ($occupancy >= (int) $target->capacity) {
                throw new ShardException(self::EXC_NO_CANDIDATE,
                    "repair target shard {$targetShardId} is at capacity");
            }
        }
        if ($sameShard && $kind === self::KIND_FORMAL) {
            return ['shard_id' => $shardId, 'kind' => $kind, 'changed' => false];
        }
        $this->writeAttribution($locked, $targetShardId, self::KIND_FORMAL,
            self::REASON_REPAIR, null, $actor);
        $syncBack->setRawAttributes($locked->getAttributes(), true);
        return ['shard_id' => $targetShardId, 'kind' => self::KIND_FORMAL, 'changed' => true];
    }

    // ------------------------------------------------------------------
    // Enterprise return (§3.2 freeze / restore) — read-only assessment
    // ------------------------------------------------------------------

    /**
     * Assess a user returning from an enterprise plan (6/7) to a paid
     * personal plan. The attribution itself was frozen during the
     * enterprise period (fields untouched); this method only reports:
     *  - restored: historical shard still servable — the frozen
     *    attribution simply counts again;
     *  - blocked_group_unavailable: the historical shard is gone or
     *    disabled — per §3.2 the user goes to the §7 move process or
     *    the exception/inspection surface, never a silent reassign;
     *    shard:inspect lists the account until it is handled;
     *  - needs_assignment: no formal attribution exists — the next
     *    paid open or admin assignment allocates one.
     *
     * @return array{state: string, shard_id: int|null, kind: int}
     */
    public function restoreAfterEnterprise(User $user): array
    {
        $kind = (int) $user->shard_kind;
        $shardId = $user->shard_id === null ? null : (int) $user->shard_id;
        if ($shardId === null || $kind !== self::KIND_FORMAL) {
            return ['state' => 'needs_assignment', 'shard_id' => $shardId, 'kind' => $kind];
        }
        $shard = ServerShard::query()->where('id', $shardId)->first();
        if ($shard && in_array((int) $shard->status,
            [ServerShard::STATUS_SERVING, ServerShard::STATUS_EXIT_ONLY], true)) {
            return ['state' => 'restored', 'shard_id' => $shardId, 'kind' => $kind];
        }
        return ['state' => 'blocked_group_unavailable', 'shard_id' => $shardId, 'kind' => $kind];
    }

    // ------------------------------------------------------------------
    // Pre-purchase candidate precheck (design §3.3 / contract §5 rules)
    // ------------------------------------------------------------------

    /**
     * Advisory precheck used at order creation and again at checkout
     * (contract §5 priority rules 1-2). It only refuses when the buyer
     * would need a NEW allocation and no qualified shard exists;
     * buyers with a formal attribution always pass (their renewal is
     * governed by the §3.5 matrix at open time, including the
     * status-3 -> exception queue case). In the not-activated phase
     * it always passes (legacy flow). The authoritative check is the
     * locked allocation inside open(); this precheck exists so users
     * are refused BEFORE money moves whenever that is knowable.
     */
    public function precheckPurchasable(User $user, Plan $plan, int $now): bool
    {
        if (!$this->phase->isActivated()) {
            return true;
        }
        if (!in_array((int) $plan->id, self::PAID_PLAN_IDS, true)) {
            return true;
        }
        $kind = (int) $user->shard_kind;
        $shardId = $user->shard_id === null ? null : (int) $user->shard_id;
        if ($shardId !== null && $kind === self::KIND_FORMAL) {
            return true;
        }
        if ($shardId !== null && $kind === self::KIND_LEGACY) {
            $shard = ServerShard::query()->where('id', $shardId)->first();
            if ($shard && in_array((int) $shard->status,
                [ServerShard::STATUS_SERVING, ServerShard::STATUS_EXIT_ONLY], true)) {
                return true;
            }
        }
        $shards = ServerShard::query()->orderBy('id')->get();
        return $this->evaluateCandidates($shards, $plan, $now, $this->countConnection()) !== [];
    }

    // ------------------------------------------------------------------
    // Shard lifecycle under the same coordination (§3.4 / §10.3)
    // ------------------------------------------------------------------

    /**
     * Change a shard's status through the coordination lock — never a
     * bare field write (S14). This method is the single status
     * enforcement point (F-P-30-23): ShardLifecycleService::changeStatus
     * is the admin-facing entry (it adds the disable preflight) and
     * delegates every actual transition to this method, so the
     * transition map below is enforced exactly once, here.
     * Enforces the §10.3 transition map, the
     * §2.1 rule that an uncalibrated shard may not enter service, and
     * the disable preconditions (no attributed users, no in-flight
     * moves). The attributed-user count is a committed-state read
     * taken while holding the shard row lock: any open that has
     * written an attribution to this shard holds the same lock until
     * commit, so the count cannot miss it.
     */
    public function changeShardStatus(int $shardId, int $newStatus, string $actor): ServerShard
    {
        return DB::transaction(function () use ($shardId, $newStatus, $actor) {
            $shard = ServerShard::query()->where('id', $shardId)->lockForUpdate()->first();
            if (!$shard) {
                throw new RuntimeException("shard {$shardId} does not exist");
            }
            $from = (int) $shard->status;
            if (!in_array($newStatus, self::STATUS_TRANSITIONS[$from] ?? [], true)) {
                throw new \DomainException("illegal shard status transition {$from} -> {$newStatus}");
            }
            if ($newStatus === ServerShard::STATUS_DISABLED) {
                $conn = $this->countConnection();
                $attributed = (int) $conn->table('v2_user')->where('shard_id', $shardId)->count();
                if ($attributed > 0) {
                    throw new \DomainException(
                        "shard {$shardId} still has {$attributed} attributed users; move them out before disabling (§10.3)");
                }
                $inFlight = (int) $conn->table('v2_shard_move')
                    ->whereIn('state', [ShardMove::STATE_PREPARED, ShardMove::STATE_COMMITTED])
                    ->where(fn ($q) => $q->where('from_shard_id', $shardId)->orWhere('to_shard_id', $shardId))
                    ->count();
                if ($inFlight > 0) {
                    throw new \DomainException(
                        "shard {$shardId} has {$inFlight} in-flight moves; finish them before disabling (§10.3)");
                }
            }
            $shard->status = $newStatus;
            $shard->save();
            Log::info('shard.status_changed', [
                'shard_id' => $shardId, 'from' => $from, 'to' => $newStatus, 'actor' => $actor,
            ]);
            return $shard;
        });
    }

    /**
     * Calibrate (or clear) a shard's capacity under the coordination lock.
     *
     * F-B2-03 (B5): clearing the calibration of a SERVING shard back
     * to NULL is a controlled operation - it silently re-arms the
     * fail-closed allocation gate for a group that is taking
     * customers. It requires the explicit $allowClearServing opt-in
     * from the caller (the calibration runbook records the basis);
     * the plain admin path cannot do it by accident.
     */
    public function setShardCapacity(int $shardId, ?int $capacity, string $actor,
        bool $allowClearServing = false): ServerShard
    {
        // F-P-30-18: a negative capacity is never a legitimate
        // value — it would silently freeze every new allocation
        // for the shard (evaluateCandidates' occupancy >= capacity
        // is then always true) with no trace of intent. Refuse it
        // at this single coordination entry so both write paths
        // (direct admin + ShardCapacityCalibrator::apply) share the
        // guard; the calibrator's below-occupancy force gate is a
        // separate, deliberate-freeze mechanism and is unchanged.
        if ($capacity !== null && $capacity < 0) {
            throw new \DomainException("shard capacity may not be negative (got {$capacity})");
        }
        return DB::transaction(function () use ($shardId, $capacity, $actor, $allowClearServing) {
            $shard = ServerShard::query()->where('id', $shardId)->lockForUpdate()->first();
            if (!$shard) {
                throw new RuntimeException("shard {$shardId} does not exist");
            }
            if ($capacity === null
                && (int) $shard->status === ServerShard::STATUS_SERVING
                && !$allowClearServing) {
                throw new \DomainException(
                    "clearing the calibrated capacity of serving shard {$shardId} is a controlled operation (F-B2-03); pass the explicit opt-in");
            }
            $shard->capacity = $capacity;
            $shard->save();
            Log::info('shard.capacity_changed', [
                'shard_id' => $shardId, 'capacity' => $capacity, 'actor' => $actor,
            ]);
            return $shard;
        });
    }

    // ------------------------------------------------------------------
    // Fulfilment exception queue (INV-11 / §4.3)
    // ------------------------------------------------------------------

    /**
     * Persist (or fetch) the open exception row for an order. Runs in
     * its own transaction — this is the compensation write that
     * happens AFTER an open rolled back. Idempotent per order: repeat
     * callbacks / checker retries return the existing open row
     * instead of piling up duplicates (INV-11 case 3).
     */
    public function recordException(int $orderId, int $userId, string $reason): ShardFulfillmentException
    {
        return DB::transaction(function () use ($orderId, $userId, $reason) {
            // F-P-30-19: the order row was locked but the result
            // never checked, so a non-existent order id produced an
            // orphan exception row that pollutes the fulfilment
            // queue. Refuse to record an exception for an order
            // that does not exist.
            $order = Order::query()->where('id', $orderId)->lockForUpdate()->first();
            if ($order === null) {
                throw new RuntimeException("shard exception: order {$orderId} does not exist");
            }
            $existing = ShardFulfillmentException::query()
                ->where('order_id', $orderId)
                ->where('state', ShardFulfillmentException::STATE_OPEN)
                ->first();
            if ($existing) {
                return $existing;
            }
            return ShardFulfillmentException::create([
                'order_id' => $orderId,
                'user_id' => $userId,
                'reason' => $reason,
                'state' => ShardFulfillmentException::STATE_OPEN,
                'handler' => null,
                'created_at' => time(),
                'resolved_at' => null,
            ]);
        });
    }

    /** Mark every open exception of an order resolved (successful open). */
    public function resolveExceptionsForOrder(int $orderId, string $handler): int
    {
        return ShardFulfillmentException::query()
            ->where('order_id', $orderId)
            ->where('state', ShardFulfillmentException::STATE_OPEN)
            ->update([
                'state' => ShardFulfillmentException::STATE_RESOLVED,
                'handler' => $handler,
                'resolved_at' => time(),
            ]);
    }

    public function openExceptionForOrder(int $orderId): ?ShardFulfillmentException
    {
        return ShardFulfillmentException::query()
            ->where('order_id', $orderId)
            ->where('state', ShardFulfillmentException::STATE_OPEN)
            ->first();
    }

    // ------------------------------------------------------------------
    // B4 admin read model + manual exception disposition
    // ------------------------------------------------------------------

    /**
     * The two §2.2 numbers the admin shard pages display, computed
     * with exactly the capacity layer's definitions (same private
     * counters, same count connection): effective_paid is the
     * allocation-ranking number, occupancy the capacity-gate number.
     * They are different quantities and the pages must never show
     * one where the other is meant.
     *
     * @return array{effective_paid: int, occupancy: int}
     */
    public function shardMetrics(int $shardId, int $now): array
    {
        $conn = $this->countConnection();
        return [
            'effective_paid' => $this->effectivePaidCount($shardId, $now, $conn),
            'occupancy' => $this->occupancyCount($shardId, $now, $conn),
        ];
    }

    /**
     * F-P-08-14: batch twin of shardMetrics() for the admin shard
     * list - identical definitions, grouped queries instead of
     * per-shard ones.
     *
     * @param list<int> $shardIds
     * @return array<int, array{effective_paid: int, occupancy: int}>
     */
    public function shardMetricsBatch(array $shardIds, int $now): array
    {
        $result = [];
        foreach ($shardIds as $id) {
            $result[(int) $id] = ['effective_paid' => 0, 'occupancy' => 0];
        }
        if ($shardIds === []) {
            return $result;
        }
        $conn = $this->countConnection();
        $effectiveIds = [];
        $conn->table('v2_user')
            ->whereIn('shard_id', $shardIds)
            ->where('shard_kind', self::KIND_FORMAL)
            ->whereIn('plan_id', self::PAID_PLAN_IDS)
            ->where('expired_at', '>', $now)
            ->where('banned', 0)
            ->select('shard_id', 'id')->get()
            ->each(function ($row) use (&$effectiveIds) {
                $effectiveIds[(int) $row->shard_id][] = (int) $row->id;
            });
        $openingIds = [];
        $conn->table('v2_user')
            ->join('v2_order', 'v2_order.user_id', '=', 'v2_user.id')
            ->whereIn('v2_user.shard_id', $shardIds)
            ->where('v2_user.shard_kind', self::KIND_FORMAL)
            ->where('v2_order.status', Order::STATUS_PROCESSING)
            ->distinct()
            ->select('v2_user.shard_id', 'v2_user.id')->get()
            ->each(function ($row) use (&$openingIds) {
                $openingIds[(int) $row->shard_id][] = (int) $row->id;
            });
        $moveCounts = $conn->table('v2_shard_move')
            ->whereIn('to_shard_id', $shardIds)
            ->where('state', ShardMove::STATE_PREPARED)
            ->selectRaw('to_shard_id as k, COUNT(*) as c')->groupBy('to_shard_id')
            ->pluck('c', 'k');
        foreach ($result as $id => $_) {
            $eff = $effectiveIds[$id] ?? [];
            $result[$id]['effective_paid'] = count($eff);
            $result[$id]['occupancy'] = count(array_unique(array_merge($eff, $openingIds[$id] ?? [])))
                + (int) ($moveCounts[$id] ?? 0);
        }
        return $result;
    }

    /**
     * Manual disposition of ONE open exception row (B4 queue page):
     * the operator closes the bookkeeping without fulfilling the
     * order. The successful-open path keeps using
     * resolveExceptionsForOrder(); this entry exists so a hand
     * disposition is recorded with its handler on the exact row.
     *
     * @throws ShardException when the row is not open
     */
    public function resolveException(int $exceptionId, string $handler, ?string $note = null): ShardFulfillmentException
    {
        return DB::transaction(function () use ($exceptionId, $handler, $note) {
            $row = ShardFulfillmentException::query()->where('id', $exceptionId)->lockForUpdate()->first();
            if (!$row) {
                throw new RuntimeException("shard exception {$exceptionId} does not exist");
            }
            if ($row->state !== ShardFulfillmentException::STATE_OPEN) {
                throw new ShardException('exception_not_open',
                    "shard exception {$exceptionId} is {$row->state}, not open");
            }
            $row->state = ShardFulfillmentException::STATE_RESOLVED;
            $row->handler = $handler;
            if ($note !== null) {
                $row->resolution_note = $note;
            }
            $row->resolved_at = time();
            $row->save();
            return $row;
        });
    }

    /**
     * Refund-close disposition of ONE open exception row (B4 queue
     * page). Bookkeeping only: this method moves no money — the
     * panel has no paid-order refund primitive (OrderService::cancel
     * covers PENDING orders) and the standing policy is no-refund;
     * the operator records the external money reference at the call
     * site. The row lands in the terminal 'refunded' state with the
     * handler recorded, exactly like the B1 state machine defines.
     *
     * F-B4-01 (B5): the operator note (the external money reference)
     * is now PERSISTED on the row in resolution_note, in the same
     * transaction as the state change. In B4 it was only echoed in
     * the HTTP response and lost; production use of the refund-close
     * path before this persistence landed was barred.
     *
     * @throws ShardException when the row is not open
     */
    public function markExceptionRefunded(int $exceptionId, string $handler, ?string $note = null): ShardFulfillmentException
    {
        return DB::transaction(function () use ($exceptionId, $handler, $note) {
            $row = ShardFulfillmentException::query()->where('id', $exceptionId)->lockForUpdate()->first();
            if (!$row) {
                throw new RuntimeException("shard exception {$exceptionId} does not exist");
            }
            if ($row->state !== ShardFulfillmentException::STATE_OPEN) {
                throw new ShardException('exception_not_open',
                    "shard exception {$exceptionId} is {$row->state}, not open");
            }
            $row->state = ShardFulfillmentException::STATE_REFUNDED;
            $row->handler = $handler;
            if ($note !== null) {
                $row->resolution_note = $note;
            }
            $row->resolved_at = time();
            $row->save();
            return $row;
        });
    }

    /**
     * Move execution write path (B5, design 7.1 committed step): the
     * ONLY way a prepared move changes the user's formal attribution.
     * Runs the established coordination order (user row first, then
     * shard rows in id order - F-B2-01 implementation order), asserts
     * the user still holds the formal attribution the move was
     * prepared from, asserts the target status is in the caller's
     * allowed set (commit: SERVING only; rollback-to-origin: SERVING
     * or EXIT_ONLY), and - for commits - asserts the target capacity
     * gate: the move's own prepared pre-occupation, when still
     * counted in occupancy, converts into the real attribution (it
     * is not double-counted), and the gate is evaluated net of that
     * pre-occupation so it holds no matter what state the executor
     * has advanced the move row to before calling (F-P-30-17). The
     * audit row is reason=admin_move with order_id NULL.
     *
     * Rollback calls pass $enforceCapacity = false: returning a user
     * to their origin group is a recovery action (design 7.1 /
     * INV-13); the capacity basis for the return is recorded on the
     * move row's failure_reason by the executor instead of stranding
     * the user on a group whose generation may already be broken.
     *
     * @param int[] $allowedTargetStatuses
     * @throws ShardException group_unavailable / no_candidate
     */
    public function switchFormalAttribution(User $user, int $toShardId, string $actor,
        array $allowedTargetStatuses, bool $enforceCapacity): void
    {
        DB::transaction(function () use ($user, $toShardId, $actor, $allowedTargetStatuses, $enforceCapacity) {
            $locked = User::query()->where('id', $user->id)->lockForUpdate()->first();
            if (!$locked) {
                throw new RuntimeException("user {$user->id} does not exist");
            }
            if ((int) $locked->shard_kind !== self::KIND_FORMAL || $locked->shard_id === null) {
                throw new ShardException(self::EXC_ATTRIBUTION_MISSING,
                    "user {$user->id} holds no formal attribution to move");
            }
            $fromShardId = (int) $locked->shard_id;
            if ($fromShardId === $toShardId) {
                throw new ShardException(self::EXC_GROUP_UNAVAILABLE,
                    "user {$user->id} is already attributed to shard {$toShardId}");
            }
            $ids = [$fromShardId, $toShardId];
            sort($ids);
            $shards = ServerShard::query()->whereIn('id', $ids)->orderBy('id')
                ->lockForUpdate()->get()->keyBy('id');
            $target = $shards->get($toShardId);
            if (!$target) {
                throw new ShardException(self::EXC_GROUP_UNAVAILABLE,
                    "target shard {$toShardId} does not exist");
            }
            if (!in_array((int) $target->status, $allowedTargetStatuses, true)) {
                throw new ShardException(self::EXC_GROUP_UNAVAILABLE,
                    "target shard {$toShardId} status {$target->status} does not accept this switch");
            }
            if ($enforceCapacity) {
                if ($target->capacity === null) {
                    throw new ShardException(self::EXC_NO_CANDIDATE,
                        "target shard {$toShardId} has no calibrated capacity (fail-closed)");
                }
                $conn = $this->countConnection();
                $occupancy = $this->occupancyCount($toShardId, time(), $conn);
                // F-P-30-17: occupancyCount counts this move's
                // pre-occupation only while its row is still in
                // STATE_PREPARED. The bare "occupancy > capacity"
                // gate therefore silently depended on the executor
                // not having advanced the move row before calling.
                // Make the gate state-order independent: subtract
                // this user's own prepared pre-occupation for the
                // target (at most one — the move being switched),
                // then require room for the one real attribution
                // this switch is about to write.
                $selfPrepared = (int) $conn->table('v2_shard_move')
                    ->where('user_id', (int) $locked->id)
                    ->where('to_shard_id', $toShardId)
                    ->where('state', ShardMove::STATE_PREPARED)
                    ->count();
                $netOccupancy = $occupancy - min($selfPrepared, 1);
                if ($netOccupancy + 1 > (int) $target->capacity) {
                    throw new ShardException(self::EXC_NO_CANDIDATE,
                        "target shard {$toShardId} occupancy {$occupancy} exceeds capacity {$target->capacity}");
                }
            }
            $this->writeAttribution($locked, $toShardId, self::KIND_FORMAL,
                self::REASON_ADMIN_MOVE, null, $actor);
        });
    }

    // ------------------------------------------------------------------
    // Allocation core (§3.3 three layers)
    // ------------------------------------------------------------------

    /**
     * Pick the shard for a first paid purchase. Locks every shard row
     * FOR UPDATE in id order (the coordination point of §3.4), then
     * applies qualification -> fewest-effective-paid.
     *
     * @throws ShardException no_candidate
     */
    private function allocate(Plan $plan, int $now): ServerShard
    {
        $shards = ServerShard::query()->orderBy('id')->lockForUpdate()->get();
        $scored = $this->evaluateCandidates($shards, $plan, $now, $this->countConnection());
        if ($scored === []) {
            throw new ShardException(self::EXC_NO_CANDIDATE,
                "no qualified shard can fulfil plan {$plan->id}");
        }
        return $scored[0]['shard'];
    }

    /**
     * Filter by qualification (serving and able to fulfil the plan),
     * then score by effective paid count and shard id.
     *
     * @param iterable<ServerShard> $shards
     * @return list<array{shard: ServerShard, effective_paid: int, occupancy: int}>
     */
    private function evaluateCandidates(iterable $shards, Plan $plan, int $now, Connection $conn): array
    {
        $scored = [];
        foreach ($shards as $shard) {
            if ((int) $shard->status !== ServerShard::STATUS_SERVING) {
                continue;
            }
            if (!$this->shardCanFulfil((int) $shard->id, $plan, $conn)) {
                continue;
            }
            $occupancy = $this->occupancyCount((int) $shard->id, $now, $conn);
            $scored[] = [
                'shard' => $shard,
                'effective_paid' => $this->effectivePaidCount((int) $shard->id, $now, $conn),
                'occupancy' => $occupancy,
            ];
        }
        usort($scored, fn (array $a, array $b) =>
            [$a['effective_paid'], (int) $a['shard']->id] <=> [$b['effective_paid'], (int) $b['shard']->id]);
        return $scored;
    }

    /**
     * Capability (design §3.3 layer 1 + §10.2, D5=乙 capability
     * equivalence — NOT a fixed line count): a shard can fulfil a
     * plan when it has at least one deliverable line (enabled + shown)
     * addressed to the plan's audience group; an SVIP plan (audience
     * group 2) additionally requires a VIP-exclusive line (audience
     * group 2 without group 1), because that is what distinguishes
     * the SVIP promise from the personal one.
     */
    private function shardCanFulfil(int $shardId, Plan $plan, Connection $conn): bool
    {
        $groupId = (int) $plan->group_id;
        $rows = $conn->table('v2_server')
            ->where('shard_id', $shardId)
            ->where('enabled', 1)
            ->where('show', 1)
            ->get(['group_ids']);
        $servesPlanGroup = false;
        $hasVipExclusive = false;
        foreach ($rows as $row) {
            $groups = array_map('intval', (array) json_decode($row->group_ids ?? '[]', true));
            if (in_array($groupId, $groups, true)) {
                $servesPlanGroup = true;
            }
            if (in_array(2, $groups, true) && !in_array(1, $groups, true)) {
                $hasVipExclusive = true;
            }
        }
        if (!$servesPlanGroup) {
            return false;
        }
        return $groupId !== 2 || $hasVipExclusive;
    }

    /** §3.1 effective paid headcount: formal, plan 3/5, unexpired, not banned. */
    private function effectivePaidCount(int $shardId, int $now, Connection $conn): int
    {
        return (int) $conn->table('v2_user')
            ->where('shard_id', $shardId)
            ->where('shard_kind', self::KIND_FORMAL)
            ->whereIn('plan_id', self::PAID_PLAN_IDS)
            ->where('expired_at', '>', $now)
            ->where('banned', 0)
            ->count();
    }

    /**
     * §3.1 service-capacity occupancy: effective paid headcount
     * + users with an order currently in the open flow who are not
     * already counted (their fulfilment obligation is in flight)
     * + prepared move-ins (pre-occupancy until converged/failed).
     */
    private function occupancyCount(int $shardId, int $now, Connection $conn): int
    {
        $effective = $conn->table('v2_user')
            ->where('shard_id', $shardId)
            ->where('shard_kind', self::KIND_FORMAL)
            ->whereIn('plan_id', self::PAID_PLAN_IDS)
            ->where('expired_at', '>', $now)
            ->where('banned', 0)
            ->pluck('id')->all();
        $opening = $conn->table('v2_user')
            ->join('v2_order', 'v2_order.user_id', '=', 'v2_user.id')
            ->where('v2_user.shard_id', $shardId)
            ->where('v2_user.shard_kind', self::KIND_FORMAL)
            ->where('v2_order.status', Order::STATUS_PROCESSING)
            ->distinct()
            ->pluck('v2_user.id')->all();
        $moves = (int) $conn->table('v2_shard_move')
            ->where('to_shard_id', $shardId)
            ->where('state', ShardMove::STATE_PREPARED)
            ->count();
        return count(array_unique(array_merge($effective, $opening))) + $moves;
    }

    /**
     * The current-read connection for decision counts. On MySQL this
     * is a dedicated second connection (autocommit: every read is a
     * fresh committed snapshot, taken after the shard locks are held
     * — see the class docblock). On any other driver (the sqlite test
     * suites, which are single-process) the default connection is
     * already the only possible source.
     */
    private function countConnection(): Connection
    {
        $default = DB::connection();
        if ($default->getDriverName() !== 'mysql') {
            return $default;
        }
        $name = 'shard_count';
        if (!array_key_exists($name, (array) config('database.connections'))) {
            config(['database.connections.' . $name =>
                config('database.connections.' . DB::getDefaultConnection())]);
        }
        return DB::connection($name);
    }

    /** Lock the one shard row of an existing formal attribution and verify it can still serve. */
    private function assertFormalShardServable(int $shardId): void
    {
        $shard = ServerShard::query()->where('id', $shardId)->lockForUpdate()->first();
        if (!$shard) {
            throw new ShardException(self::EXC_GROUP_UNAVAILABLE,
                "formal attribution points at missing shard {$shardId}");
        }
        if (!in_array((int) $shard->status,
            [ServerShard::STATUS_SERVING, ServerShard::STATUS_EXIT_ONLY], true)) {
            throw new ShardException(self::EXC_GROUP_UNAVAILABLE,
                "formal attribution points at unservable shard {$shardId} (status {$shard->status})");
        }
    }

    /** The single write point for v2_user.shard_id / shard_kind (INV-10). */
    private function writeAttribution(User $user, ?int $toShardId, int $toKind,
        string $reason, ?int $orderId, string $actor): void
    {
        $fromShardId = $user->shard_id === null ? null : (int) $user->shard_id;
        $fromKind = (int) $user->shard_kind;
        $user->shard_id = $toShardId;
        $user->shard_kind = $toKind;
        if (!$user->save()) {
            throw new RuntimeException('shard attribution save failed');
        }
        UserShardLog::create([
            'user_id' => (int) $user->id,
            'from_shard_id' => $fromShardId,
            'to_shard_id' => $toShardId,
            'from_kind' => $fromKind,
            'to_kind' => $toKind,
            'reason' => $reason,
            'order_id' => $orderId,
            'actor' => $actor,
            'created_at' => time(),
        ]);
    }
}

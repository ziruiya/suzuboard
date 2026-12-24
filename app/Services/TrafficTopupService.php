<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Plan;
use App\Models\TrafficTopup;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * 追加流量 (traffic topup): one free +100 GiB grant per user per
 * traffic cycle, expiring when the cycle is closed by any
 * TrafficResetService::performReset() path.
 *
 * Eligibility, the claim transaction and the reset-time settlement
 * formula are specified in SPEC TRAFFIC-TOPUP-20261208 §2/§3/§4.
 *
 * R2 (GPT review TRAFFIC-TOPUP-20261208, MUSTFIX M-01..M-09):
 *  - M-02: a cycle whose end has passed by the clock is dead — no new
 *    grant may be created against it, even after stale records were
 *    reconciled. A fresh claim requires a live (future) cycle anchor.
 *  - M-03: plan-TE overwrites close live grants via
 *    supersedeAppliedRecords() so later legitimate increments are
 *    never mistaken for the grant by the settlement formula.
 *  - M-04: eligibility also requires the plan row to exist, a
 *    positive plan base and a positive current transfer_enable
 *    (TE = 0 means "unlimited" downstream and must never be turned
 *    into a capped value by a claim), and a plan that ever resets.
 *  - M-05: activeAmountBytes() can take a current (locking) read so
 *    the money path never pairs a stale snapshot with a fresh TE.
 *  - M-06: cache invalidation is registered with DB::afterCommit on
 *    every path that changes TE (including the settle-only early
 *    return), and a user who vanishes before the row lock is taken
 *    yields null (the controller's fail path), never a stale status.
 *  - M-09: while the migration has not run, the feature reports
 *    itself unavailable instead of claimable.
 *
 * R3 (GPT review TRAFFIC-TOPUP-R2, residual set M-02-R1/M-03-R1):
 *  - Cycle identity is the user's reset_count, snapshotted onto each
 *    record as cycle_reset_count at claim time. "Claimed in this
 *    cycle" is a fact about the cycle (any record whose snapshot
 *    equals the current reset_count, whatever its status), kept
 *    strictly separate from "grant bytes still outstanding" (status
 *    ='applied'). Closing a record — supersede by plan cover or
 *    settlement — therefore never re-opens the cycle's claim, and
 *    moving next_reset_at without an actual performReset() (which is
 *    the only writer that increments reset_count) never mints a new
 *    one. status() and claim() share this single verdict via
 *    eligibilityReason().
 *
 * TOPUP-PAID-20261212 (owner ruling 2026-12-12: the 100 GiB topup
 * costs ¥10 and is never free): the free claim is retired and the
 * topup is a paid product. Users buy portions through the ordinary
 * order + payment chain (Order::TYPE_TRAFFIC_TOPUP, created by
 * OrderService::createTopupOrder()); the grant lands in
 * grantPaidTopup(), called from OrderService::open() once payment
 * has been applied — never before. claim() grants nothing any
 * more: it answers with the retired 'disabled' verdict, which is
 * the source-level landing of the 2026-12-12 container hotfix
 * (that hotfix early-returned 'disabled' from eligibilityReason();
 * here the retirement lives in claim() itself, because
 * eligibilityReason() now serves the purchase path — see the
 * package's hotfix-replacement section). The R3 cycle identity is
 * unchanged and now also drives the per-cycle purchase cap: every
 * record of the cycle counts toward the cap whatever its status,
 * and only a real performReset() opens a fresh cap. Settlement
 * (§4), supersede-on-cover (M-03) and the §5 surplus exclusion
 * cover paid records exactly like free-era ones.
 *
 * TOPUP-CYCLE-GUARD-20261212 (owner ruling 2026-12-12, item 5):
 * purchases close during the cycle's last 24 hours
 * (CYCLE_END_PURCHASE_GUARD_SECONDS). eligibilityReason() gains
 * the 'cycle_ending' verdict, status() surfaces it as its own
 * state so the dashboard card can say why and when buying
 * reopens, and createTopupOrder() refuses through the same
 * verdict — a portion bought at the cycle's edge would otherwise
 * be settled away by the imminent reset (the paid package's
 * review P3-1). The guard is a clock-only verdict at ORDER
 * CREATION: it never touches records, cap counting or the grant
 * path.
 */
class TrafficTopupService
{
    public const AMOUNT_BYTES = TrafficTopup::AMOUNT_BYTES;
    public const AMOUNT_GB = 100;

    // TOPUP-PAID-20261212 (owner ruling 2026-12-12): one portion is
    // 100 GiB and costs ¥10. Money in this codebase is integer
    // cents (see OrderService), so ¥10 = 1000.
    public const PRICE_CENTS_PER_PORTION = 1000;

    // Per-cycle purchase cap, in portions (at most 1 TiB of paid
    // topup per traffic cycle). Conservative default — PENDING
    // OWNER CONFIRMATION, see the package's open-questions list.
    public const MAX_PURCHASE_PORTIONS_PER_CYCLE = 10;

    // TOPUP-CYCLE-GUARD-20261212 (owner ruling 2026-12-12, item
    // 5): purchases close during the last 24 hours of a cycle. A
    // portion bought minutes before the anchor would be settled
    // away by the imminent reset — the seam the paid package's
    // review filed as P3-1 — so the purchase path refuses while
    // the cycle has less than this much time left, and reopens
    // when the reset re-anchors the user into a fresh cycle. The
    // boundary is strict: exactly this much remaining is still
    // purchasable (see cycleEndGuardApplies()).
    public const CYCLE_END_PURCHASE_GUARD_SECONDS = 86400;

    /**
     * One-shot TE-cover intent marks, keyed by user id (M-01/M-03).
     * An order flow that overwrites transfer_enable with a new
     * plan's authoritative base marks the user immediately before
     * running the reset that follows the overwrite; performReset()
     * consumes the mark and closes live grants as superseded without
     * writing transfer_enable. Keyed by user id (not stored on the
     * reset-service instance) so the deposit cannot break strict
     * test doubles bound in place of TrafficResetService, and
     * cleared by the depositor in a finally block so a mocked or
     * never-run reset cannot leak a stale mark into a later reset
     * of the same user in the same process.
     *
     * @var array<int, true>
     */
    private static array $teCoverMarks = [];

    public static function markTeCoverForUser(int $userId): void
    {
        self::$teCoverMarks[$userId] = true;
    }

    public static function consumeTeCoverForUser(int $userId): bool
    {
        $marked = isset(self::$teCoverMarks[$userId]);
        unset(self::$teCoverMarks[$userId]);
        return $marked;
    }

    public static function clearTeCoverForUser(int $userId): void
    {
        unset(self::$teCoverMarks[$userId]);
    }

    /**
     * Sum of the user's live (status='applied') topup bytes. Used by
     * OrderService::getSurplusValue() so the free grant is never
     * converted into money (SPEC §5). With $currentRead the query
     * takes a locking (current) read so the sum is consistent with a
     * freshly locked user row under REPEATABLE READ (M-05).
     */
    public static function activeAmountBytes(User $user, bool $currentRead = false): int
    {
        if (!self::tableReady()) {
            return 0;
        }
        $query = TrafficTopup::where('user_id', $user->id)
            ->where('status', TrafficTopup::STATUS_APPLIED);
        if ($currentRead) {
            $query->lockForUpdate();
        }
        return (int) $query->sum('amount_bytes');
    }

    /**
     * Whether the v2_traffic_topups table exists. performReset() and
     * getSurplusValue() consult this feature from hot, pre-existing
     * paths; on a database whose migration has not run yet (partial
     * test schemas, a deploy mid-flight) the feature must degrade to
     * "no grants" instead of breaking resets and orders.
     */
    public static function tableReady(): bool
    {
        // Deliberately not memoized: test suites rebuild the schema
        // per test in the same process, and a stale verdict would
        // silently disable (or wrongly enable) the feature. Resets
        // and order openings are not hot enough for the extra query
        // to matter.
        return Schema::hasTable('v2_traffic_topups');
    }

    /**
     * R4 (M-02-R1-B): the R3 cycle identity is only usable once BOTH
     * halves of the 2026_12_09_000001 migration have landed — the
     * cycle_reset_count column AND its composite index. Between the
     * create-table migration and that migration (or between the
     * column and the index, since MySQL DDL auto-commits) the feature
     * must report unavailable, exactly like the M-09 no-table case:
     * claim() must never write cycle_reset_count into a schema that
     * does not have the column yet.
     */
    public static function cycleReady(): bool
    {
        return self::tableReady()
            && Schema::hasColumn('v2_traffic_topups', 'cycle_reset_count')
            && Schema::hasIndex('v2_traffic_topups', 'v2_traffic_topups_user_id_cycle_reset_count_index');
    }

    /**
     * Base eligibility verdict shared by the status endpoint and
     * the purchase path (SPEC §2, as amended by TOPUP-PAID-
     * 20261212). Returns the machine reason code, or null when the
     * user may hold topup grants in the current cycle. The
     * cycle-fact (already-claimed) verdict of the free era is NOT
     * part of this anymore — purchases express it as the portions
     * cap in purchaseEligibilityReason().
     */
    public function eligibilityReason(User $user, bool $currentRead = false): ?string
    {
        // R4 M-02-R1-B: half-migrated schema — feature unavailable.
        if (!self::cycleReady()) {
            return 'unavailable';
        }
        if ((int) ($user->banned ?? 0) === 1) {
            return 'banned';
        }
        if ((int) ($user->is_admin ?? 0) === 1 || (int) ($user->is_staff ?? 0) === 1) {
            return 'internal';
        }
        if ($user->plan_id === null) {
            return 'no_plan';
        }
        // M-04: a non-null plan_id does not prove the plan row still
        // exists; every later check (unlimited flag, base size, reset
        // method) reads the plan, so a dangling reference must stop
        // here instead of falling through on nulls.
        $plan = $currentRead && $user->plan_id !== null
            ? Plan::where('id', $user->plan_id)->lockForUpdate()->first()
            : $user->plan;
        if (!$plan) {
            return 'plan_missing';
        }
        if ($user->expired_at !== null && (int) $user->expired_at <= time()) {
            return 'expired';
        }
        $purchaseQuery = Order::where('user_id', $user->id)
            ->where('status', Order::STATUS_COMPLETED);
        if ($currentRead) {
            $purchaseQuery->lockForUpdate();
        }
        $hasPurchase = $purchaseQuery->exists();
        if (!$hasPurchase) {
            return 'no_purchase';
        }
        if ($user->hasUnlimitedTraffic()) {
            return 'unlimited';
        }
        // M-04: zero-quota defenses. Downstream code treats
        // transfer_enable = 0 as "unlimited" (UserService traffic
        // queries), so a claim must never convert a zero-TE user into
        // a capped one; and a plan whose base is zero can never
        // settle a grant (the §4 formula deducts nothing when the
        // base is 0), so granting against it would mint unreclaimable
        // free traffic.
        if ((int) ($user->transfer_enable ?? 0) <= 0) {
            return 'zero_traffic';
        }
        if ((int) $plan->transfer_enable <= 0) {
            return 'zero_traffic';
        }
        $cycleEndAt = $this->rawNextResetAt($user);
        if ($cycleEndAt === null) {
            return 'no_reset_cycle';
        }
        // M-04: a plan that never resets gives a grant no cycle to
        // die in, even if a stale anchor from an earlier plan is
        // still sitting on the user row.
        if ((int) $plan->reset_traffic_method === Plan::RESET_TRAFFIC_NEVER) {
            return 'no_reset_cycle';
        }
        // M-02: the current cycle has already ended by the clock.
        // Until a reset actually runs and re-anchors the user into a
        // new cycle, there is no live cycle to attach a grant to —
        // closing stale records does not by itself create fresh
        // eligibility.
        if ($cycleEndAt <= time()) {
            return 'cycle_expired';
        }
        // TOPUP-CYCLE-GUARD-20261212: the cycle is inside its last
        // 24 hours. A portion bought now would live for less than a
        // day before the reset settles it (review P3-1), so the
        // purchase path closes until the reset re-anchors the user
        // into a fresh cycle. The verdict lives in this shared base
        // eligibility so status() and createTopupOrder() can never
        // disagree about it. It judges only the clock — never the
        // cycle's records: portions already bought, the cap count
        // and free-era records are all untouched by it, and the
        // grant path (grantPaidTopup) never consults it, so an
        // order created before the window still grants when paid
        // inside it.
        if (self::cycleEndGuardApplies($cycleEndAt, time())) {
            return 'cycle_ending';
        }
        // TOPUP-PAID-20261212: the R3 'already_claimed' tail is gone.
        // The free claim it guarded is retired; for purchases the
        // cycle fact is expressed as the portions cap (see
        // purchaseEligibilityReason()), not as a one-grant block.
        return null;
    }

    /**
     * TOPUP-PAID-20261212: may this user buy $portions more
     * portions in the current cycle? Base eligibility first (the
     * verdict status() shows), then the portions argument itself,
     * then the per-cycle cap. The cap counts EVERY record of the
     * cycle (applied, settled, superseded — the R3 cycle-fact
     * principle), so closing a record never refunds cap; only a
     * real performReset() opens a fresh one.
     */
    public function purchaseEligibilityReason(User $user, int $portions, bool $currentRead = false): ?string
    {
        $reason = $this->eligibilityReason($user, $currentRead);
        if ($reason !== null) {
            return $reason;
        }
        if ($portions < 1 || $portions > self::MAX_PURCHASE_PORTIONS_PER_CYCLE) {
            return 'invalid_portions';
        }
        // R2-P2-071 (F-P-33-01): the cap must also count portions
        // committed by in-flight topup orders (created, not yet
        // granted). Counting only landed TrafficTopup records let
        // a buyer stack several unpaid orders in one cycle and pay
        // them one by one straight through the cap.
        if ($this->portionsInCurrentCycle($user, $currentRead)
            + $this->inFlightPortions($user) + $portions
            > self::MAX_PURCHASE_PORTIONS_PER_CYCLE) {
            return 'cap_exceeded';
        }
        return null;
    }

    /**
     * TOPUP-CYCLE-GUARD-20261212: is a cycle ending at $cycleEndAt
     * inside the purchase-guard window at $now? A pure predicate
     * over the two timestamps so the boundary can be probed
     * exactly: remaining time STRICTLY less than
     * CYCLE_END_PURCHASE_GUARD_SECONDS is inside the window;
     * exactly the guard length (24h to the second) is outside it
     * and still purchasable.
     */
    public static function cycleEndGuardApplies(int $cycleEndAt, int $now): bool
    {
        return $cycleEndAt - $now < self::CYCLE_END_PURCHASE_GUARD_SECONDS;
    }

    /**
     * R3 M-02-R1/M-03-R1: has the user already used this cycle's one
     * grant? A record belongs to the current cycle when its
     * cycle_reset_count snapshot equals the user's current
     * reset_count — regardless of the record's status. Rows written
     * before R3 have no snapshot; for those (and only those) fall
     * back to the legacy anchor identity: the record's cycle_end_at
     * still equals the user's current next_reset_at. R4 honesty note
     * (M-02-R1-B): that anchor fallback is a compatibility heuristic,
     * NOT the strict reset_count guarantee — production v1.4.45 never
     * shipped this feature, so no such rows should exist; enabling
     * the feature requires verifying that (see R4 closure notes).
     */
    public function hasClaimedInCurrentCycle(User $user, bool $currentRead = false): bool
    {
        if (!self::tableReady()
            || !Schema::hasColumn('v2_traffic_topups', 'cycle_reset_count')) {
            // Pre-R3 schema: only the legacy anchor identity exists.
            $anchor = $this->rawNextResetAt($user);
            if ($anchor === null) {
                return false;
            }
            $legacy = TrafficTopup::where('user_id', $user->id)
                ->where('cycle_end_at', $anchor);
            if ($currentRead) {
                $legacy->lockForUpdate();
            }
            return $legacy->exists();
        }
        return $this->currentCycleRecordsQuery($user, $currentRead)->exists();
    }

    /**
     * The records that belong to the user's current cycle: the
     * cycle_reset_count snapshot equals the current reset_count,
     * plus pre-R3 snapshot-less rows whose legacy anchor still
     * matches (same identity hasClaimedInCurrentCycle() documents).
     */
    private function currentCycleRecordsQuery(User $user, bool $currentRead = false)
    {
        $resetCount = (int) ($user->reset_count ?? 0);
        $anchor = $this->rawNextResetAt($user);
        $query = TrafficTopup::where('user_id', $user->id)
            ->where(function ($q) use ($resetCount, $anchor) {
                $q->where('cycle_reset_count', $resetCount);
                if ($anchor !== null) {
                    $q->orWhere(function ($q2) use ($anchor) {
                        $q2->whereNull('cycle_reset_count')
                            ->where('cycle_end_at', $anchor);
                    });
                }
            });
        if ($currentRead) {
            $query->lockForUpdate();
        }
        return $query;
    }

    /**
     * TOPUP-PAID-20261212: portions of 100 GiB charged against the
     * current cycle's purchase cap — the sum over ALL of the
     * cycle's records, whatever their status (see
     * purchaseEligibilityReason()).
     */
    public function portionsInCurrentCycle(User $user, bool $currentRead = false): int
    {
        if (!self::tableReady()
            || !Schema::hasColumn('v2_traffic_topups', 'cycle_reset_count')) {
            // Pre-R3 schema: only the legacy anchor identity exists.
            $anchor = $this->rawNextResetAt($user);
            if ($anchor === null) {
                return 0;
            }
            $legacy = TrafficTopup::where('user_id', $user->id)
                ->where('cycle_end_at', $anchor);
            if ($currentRead) {
                $legacy->lockForUpdate();
            }
            return intdiv((int) $legacy->sum('amount_bytes'), self::AMOUNT_BYTES);
        }
        return intdiv(
            (int) $this->currentCycleRecordsQuery($user, $currentRead)->sum('amount_bytes'),
            self::AMOUNT_BYTES
        );
    }

    /**
     * R2-P2-071 (F-P-33-01): portions committed by topup orders
     * that exist but have not been granted yet - status PENDING or
     * PROCESSING and no TrafficTopup record linked to the order.
     * Cancelled orders never count (they will never grant), and a
     * completed order's portions are already counted through its
     * grant record in portionsInCurrentCycle(), never twice.
     */
    public function inFlightPortions(User $user): int
    {
        if (!Schema::hasColumn('v2_order', 'topup_portions')) {
            return 0;
        }
        return (int) Order::where('user_id', $user->id)
            ->where('type', Order::TYPE_TRAFFIC_TOPUP)
            ->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING])
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('v2_traffic_topups')
                    ->whereColumn('v2_traffic_topups.order_id', 'v2_order.id');
            })
            ->sum('topup_portions');
    }

    /**
     * The status block consumed by the API and the dashboard module
     * (SPEC §6, paid shape since TOPUP-PAID-20261212). Read-only;
     * takes no lock.
     *
     * Paid-era semantics: 'eligible' means "may buy at least one
     * portion right now"; state is 'purchasable', 'cap_reached'
     * (eligible by plan but the cycle's portions cap is used up),
     * 'cycle_ending' (the cycle's last 24 hours: purchases closed
     * until the reset re-anchors a fresh cycle,
     * TOPUP-CYCLE-GUARD-20261212) or 'ineligible'. 'claimed' now reports only a LIVE grant
     * (outstanding applied bytes) — the R3 cycle-fact reading moved
     * to portions_used, which counts the cycle's records in every
     * status. The free-era states 'claimable'/'claimed' are gone;
     * the dashboard module ships in the same build and reads only
     * the new shape.
     */
    public function status(User $user, bool $currentRead = false): array
    {
        // M-09: with the migration not yet run the feature is not
        // merely empty, it is unavailable — never report purchasable
        // for an action that would hit a missing table.
        if (!self::cycleReady()) {
            return [
                'state' => 'ineligible',
                'eligible' => false,
                'reason' => 'unavailable',
                'amount_bytes' => self::AMOUNT_BYTES,
                'amount_gb' => self::AMOUNT_GB,
                'price_cents' => self::PRICE_CENTS_PER_PORTION,
                'portions_max' => self::MAX_PURCHASE_PORTIONS_PER_CYCLE,
                'portions_used' => 0,
                'portions_remaining' => 0,
                'claimed' => false,
                'active_topup_bytes' => 0,
                'cycle_end_at' => $this->rawNextResetAt($user),
                'cycle_end_text' => null,
                'transfer_enable' => (int) ($user->transfer_enable ?? 0),
                'base_transfer_enable' => (int) ($user->transfer_enable ?? 0),
                'used_bytes' => (int) ($user->u ?? 0) + (int) ($user->d ?? 0),
            ];
        }

        $active = self::activeAmountBytes($user, $currentRead);
        $portionsUsed = $this->portionsInCurrentCycle($user, $currentRead);
        $portionsRemaining = max(
            0,
            self::MAX_PURCHASE_PORTIONS_PER_CYCLE - $portionsUsed
        );
        $reason = $this->eligibilityReason($user, $currentRead);
        if ($reason === null && $portionsRemaining <= 0) {
            $reason = 'cap_exceeded';
        }
        $transferEnable = (int) ($user->transfer_enable ?? 0);
        $cycleEndAt = $this->rawNextResetAt($user);

        return [
            'state' => $reason === null
                ? 'purchasable'
                : ($reason === 'cap_exceeded'
                    ? 'cap_reached'
                    : ($reason === 'cycle_ending' ? 'cycle_ending' : 'ineligible')),
            'eligible' => $reason === null,
            'reason' => $reason,
            'amount_bytes' => self::AMOUNT_BYTES,
            'amount_gb' => self::AMOUNT_GB,
            'price_cents' => self::PRICE_CENTS_PER_PORTION,
            'portions_max' => self::MAX_PURCHASE_PORTIONS_PER_CYCLE,
            'portions_used' => $portionsUsed,
            'portions_remaining' => $portionsRemaining,
            'claimed' => $active > 0,
            'active_topup_bytes' => $active,
            'cycle_end_at' => $cycleEndAt,
            'cycle_end_text' => $cycleEndAt !== null
                ? Carbon::createFromTimestamp($cycleEndAt, config('app.timezone'))->format('Y-m-d H:i')
                : null,
            'transfer_enable' => $transferEnable,
            'base_transfer_enable' => max(0, $transferEnable - $active),
            'used_bytes' => (int) ($user->u ?? 0) + (int) ($user->d ?? 0),
        ];
    }

    /**
     * The free claim, retired (TOPUP-PAID-20261212; owner ruling
     * 2026-12-12). This endpoint never grants any more: it creates
     * no record, moves no transfer_enable, and answers with the
     * status block overridden to the 'disabled' verdict — the exact
     * verdict the 2026-12-12 container hotfix produced, now landed
     * in source. (The hotfix early-returned 'disabled' from
     * eligibilityReason(); the retirement lives here instead,
     * because eligibilityReason() now serves the purchase path.
     * With a half-migrated schema the 'unavailable' verdict still
     * wins, exactly as under the hotfix.)
     *
     * The M-06 contract is kept: a user row that no longer exists
     * yields null (a failure), never a status block.
     *
     * Stale-record reconciliation is NOT lost with the free claim:
     * it moved into grantPaidTopup(), which settles stale records
     * before granting, and performReset() settles every applied
     * record when the cycle actually closes.
     */
    public function claim(User $user): ?array
    {
        if (!User::where('id', $user->id)->exists()) {
            return null;
        }
        if (!self::cycleReady()) {
            return $this->status($user);
        }
        $status = $this->status($user);
        $status['state'] = 'ineligible';
        $status['eligible'] = false;
        $status['reason'] = 'disabled';
        return $status;
    }

    /**
     * Grant the portions a PAID topup order bought (TOPUP-PAID-
     * 20261212). Called by OrderService::open() inside its
     * transaction, with the user row already locked — the same
     * caller contract settleAppliedRecords() documents. Returns
     * false when the grant cannot be made (schema not ready, or
     * the order carries no portions); open() then aborts, the
     * order stays PROCESSING and the order checker retries it,
     * exactly like a failed traffic reset (SB-AUD-008 pattern).
     * Payment is never re-taken on a retry: applyPayment() only
     * dispatches the open for the PENDING -> PROCESSING transition.
     *
     * Idempotent per order: after the stale-record reconciliation,
     * the order_id lookup (current read) decides — a record already
     * linked to this order means the grant already happened and the
     * method returns true without a second increment. The UNIQUE
     * index on v2_traffic_topups.order_id is the database-level
     * backstop behind that check.
     */
    public function grantPaidTopup(User $locked, Order $order): bool
    {
        if (!self::cycleReady()) {
            return false;
        }
        $portions = (int) ($order->topup_portions ?? 0);
        if ($portions <= 0) {
            return false;
        }
        // F-P-33-04: re-check the live-cycle conditions at grant time.
        // Payment may land long after creation; a user banned or
        // expired since, a vanished plan, or a cycle that has already
        // ended by the clock must not receive a grant whose
        // cycle_end_at would be null or already past (such a record
        // could never be settled by the stale-record predicate).
        // Returning false keeps the order PROCESSING for the checker
        // retry, exactly like the schema-not-ready path above. The
        // cycle_ending purchase guard is deliberately NOT re-checked
        // here: orders created before the guard window still grant
        // when paid inside it (TOPUP-CYCLE-GUARD-20261212).
        if ((int) ($locked->banned ?? 0) === 1 || !$locked->plan) {
            return false;
        }
        if ($locked->expired_at !== null && (int) $locked->expired_at <= time()) {
            return false;
        }
        $cycleEndAt = $this->rawNextResetAt($locked);
        if ($cycleEndAt === null || $cycleEndAt <= time()) {
            return false;
        }

        // Reconcile stale records first (the free claim's §3 step 2,
        // kept): a grant whose cycle ended by the clock but whose
        // reset never ran is settled by the §4 formula before the
        // new grant lands, so its bytes are not double-counted
        // against the fresh grant. Settlement persists and registers
        // its cache invalidation exactly like the claim path did
        // (M-06).
        $settled = $this->settleAppliedRecords(
            $locked,
            TrafficTopup::TRIGGER_ORDER_RECONCILE,
            staleBefore: time()
        );
        if ($settled['closed'] > 0) {
            $locked->save();
            $this->clearUserCacheAfterCommit($locked);
        }

        $alreadyGranted = TrafficTopup::where('order_id', (int) $order->id)
            ->lockForUpdate()
            ->exists();
        if ($alreadyGranted) {
            return true;
        }

        // R2-P2-071 (F-P-33-01): re-check the per-cycle cap at
        // grant time, with a current read on the caller's locked
        // user row. Order creation is not the only way an order can
        // come into existence, and an order created before the cap
        // filled must not grant past it just because the
        // creation-time check passed (or never ran). Returning
        // false keeps the order PROCESSING for the order checker,
        // exactly like other grant failures - payment is never
        // re-taken on the retry.
        if ($this->portionsInCurrentCycle($locked, true) + $portions
            > self::MAX_PURCHASE_PORTIONS_PER_CYCLE) {
            Log::warning('traffic_topup.grant_cap_exceeded', [
                'user_id' => $locked->id,
                'order_id' => (int) $order->id,
                'portions' => $portions,
                'portions_in_cycle' => $this->portionsInCurrentCycle($locked, true),
            ]);
            return false;
        }

        $amount = $portions * self::AMOUNT_BYTES;
        TrafficTopup::create([
            'user_id' => $locked->id,
            'amount_bytes' => $amount,
            'status' => TrafficTopup::STATUS_APPLIED,
            'cycle_end_at' => $cycleEndAt,
            // R3: snapshot the cycle identity (see class docblock).
            'cycle_reset_count' => (int) ($locked->reset_count ?? 0),
            'order_id' => (int) $order->id,
        ]);
        $locked->transfer_enable = (int) ($locked->transfer_enable ?? 0) + $amount;
        $locked->save();
        $this->clearUserCacheAfterCommit($locked);
        Log::info('traffic_topup.purchased', [
            'user_id' => $locked->id,
            'order_id' => (int) $order->id,
            'trade_no' => $order->trade_no,
            'portions' => $portions,
            'amount_bytes' => $amount,
            'cycle_end_at' => $cycleEndAt,
            'transfer_enable_after' => (int) $locked->transfer_enable,
        ]);
        return true;
    }

    /**
     * Settle every live grant of the (locked) user by the SPEC §4
     * formula. Mutates $locked->transfer_enable in memory to the
     * post-settlement value; persisting it is the caller's job (the
     * reset path folds it into its own update). Each closed record is
     * saved and logged here.
     *
     * @param string $trigger closed_trigger value (reset source or
     *                        TrafficTopup::TRIGGER_CLAIM_RECONCILE /
     *                        TRIGGER_ORDER_RECONCILE)
     * @param int|null $staleBefore when set, only records whose
     *                        cycle_end_at <= $staleBefore are settled
     * @return array{deducted: int, closed: int}
     */
    public function settleAppliedRecords(User $locked, string $trigger, ?int $staleBefore = null): array
    {
        return $this->closeAppliedRecords($locked, $trigger, $staleBefore, supersede: false);
    }

    /**
     * Close every live grant because the caller is about to overwrite
     * transfer_enable with a new authoritative value (a plan purchase
     * cover, an admin plan assignment — M-01/M-03). The per-record
     * "still present" amount is computed with the same §4 formula
     * against the pre-overwrite row, but nothing is deducted from the
     * incoming value: the overwrite itself extinguishes the grant,
     * and the records are closed as superseded so no later increment
     * (gift card, admin raise) can be mistaken for grant bytes.
     * Mutates $locked->transfer_enable in memory exactly like
     * settleAppliedRecords(); cover callers ignore the mutation
     * because their own write follows.
     *
     * @return array{deducted: int, closed: int}
     */
    public function supersedeAppliedRecords(User $locked, string $trigger): array
    {
        return $this->closeAppliedRecords($locked, $trigger, null, supersede: true);
    }

    /**
     * Standalone record-close entry for callers that do not already
     * hold the user row lock inside a transaction. Locks the row,
     * closes live grants, and deliberately does NOT persist the
     * in-memory deduction: the caller's imminent transfer_enable
     * overwrite is the authoritative write.
     *
     * R3 (M-03-R2): this is NOT the plan-cover path any more — its
     * private transaction commits before the caller's overwrite,
     * which was exactly the atomicity gap the R2 verdict flagged.
     * UserService plan covers now run through
     * UserService::coverPlanAtomically(), which closes the records
     * on the locked row inside the caller's own transaction. This
     * entry remains only for record-close-only callers.
     */
    public function supersedeForUserId(int $userId, string $trigger): void
    {
        if (!self::tableReady()) {
            return;
        }
        DB::transaction(function () use ($userId, $trigger) {
            $locked = User::where('id', $userId)->lockForUpdate()->first();
            if ($locked) {
                $this->supersedeAppliedRecords($locked, $trigger);
            }
        });
    }

    private function closeAppliedRecords(User $locked, string $trigger, ?int $staleBefore, bool $supersede): array
    {
        if (!self::tableReady()) {
            return ['deducted' => 0, 'closed' => 0];
        }
        $query = TrafficTopup::where('user_id', $locked->id)
            ->where('status', TrafficTopup::STATUS_APPLIED);
        if ($staleBefore !== null) {
            $query->where('cycle_end_at', '<=', $staleBefore);
        }
        $records = $query->orderBy('id')->lockForUpdate()->get();
        if ($records->isEmpty()) {
            return ['deducted' => 0, 'closed' => 0];
        }

        $plan = $locked->plan;
        $planBase = $plan ? (int) ($plan->transfer_enable * 1073741824) : null;

        $totalDeducted = 0;
        foreach ($records as $record) {
            if ($planBase === null || $planBase === 0) {
                // Plan deleted, or the user moved to an unlimited
                // plan (base 0): the grant can no longer be proven to
                // be inside transfer_enable — take nothing back.
                $deduct = 0;
            } else {
                $deduct = min(
                    (int) $record->amount_bytes,
                    max(0, (int) ($locked->transfer_enable ?? 0) - $planBase)
                );
            }
            $locked->transfer_enable = (int) ($locked->transfer_enable ?? 0) - $deduct;
            $totalDeducted += $deduct;

            $record->status = TrafficTopup::STATUS_DEDUCTED;
            $record->deducted_amount = $deduct;
            $record->close_reason = $supersede
                ? TrafficTopup::REASON_SUPERSEDED
                : ($deduct === (int) $record->amount_bytes
                    ? TrafficTopup::REASON_RESET
                    : TrafficTopup::REASON_SUPERSEDED);
            $record->closed_trigger = $trigger;
            $record->closed_at = time();
            $record->save();

            Log::info('traffic_topup.deducted', [
                'user_id' => $locked->id,
                'record_id' => $record->id,
                'deducted_amount' => $deduct,
                'close_reason' => $record->close_reason,
                'trigger' => $trigger,
            ]);
        }

        return ['deducted' => $totalDeducted, 'closed' => $records->count()];
    }

    /**
     * next_reset_at as a raw unix timestamp. The User model casts the
     * column to 'timestamp' (Carbon on read), so go through the raw
     * original; fall back to the cast value for unsaved instances.
     */
    private function rawNextResetAt(User $user): ?int
    {
        $raw = $user->getRawOriginal('next_reset_at');
        if ($raw !== null) {
            return (int) $raw;
        }
        $value = $user->getAttribute('next_reset_at');
        if ($value === null) {
            return null;
        }
        return $value instanceof \DateTimeInterface ? $value->getTimestamp() : (int) $value;
    }

    /**
     * Invalidate the user caches once the surrounding transaction
     * commits (M-06). Clearing inside the transaction let a
     * concurrent reader re-cache the pre-commit value; registering
     * with DB::afterCommit closes that window and makes rollback
     * semantics explicit: a rolled-back change invalidates nothing.
     * Same key list TrafficResetService::clearUserCache() uses — a
     * claim changes transfer_enable, which the subscription payload
     * and the traffic counters both cache.
     */
    public function clearUserCacheAfterCommit(User $user): void
    {
        $userId = $user->id;
        $token = $user->token;
        DB::afterCommit(static function () use ($userId, $token) {
            $cacheKeys = [
                "user_traffic_{$userId}",
                "user_reset_status_{$userId}",
                "user_subscription_{$token}",
            ];

            foreach ($cacheKeys as $key) {
                Cache::forget($key);
            }
        });
    }
}

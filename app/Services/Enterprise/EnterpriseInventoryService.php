<?php

namespace App\Services\Enterprise;

use App\Models\EnterpriseInventoryConfig;
use App\Models\EnterpriseInventoryKit;
use App\Models\EnterpriseInventoryLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * State-machine transitions + bookkeeping shared by every enterprise
 * inventory flow. All transitions are validated against
 * EnterpriseInventoryKit::TRANSITIONS and written to the kit log.
 *
 * ENT-R1 additions:
 * - transition() serializes per kit (cache lock + state re-check after
 *   the lock is held, E-03) so recovery, patrol, replenishment and
 *   retirement writes on the same kit cannot interleave.
 * - The recovery channel (QUARANTINED -> VERIFYING -> READY, or back to
 *   QUARANTINED on a failed round) is NOT part of the general transition
 *   table. It is only reachable through transitionInLock(..., recovery:
 *   true) while the caller holds the kit lock — in practice only
 *   EnterpriseKitRecoveryService. While a kit has an open recovery
 *   episode, the general path also refuses to move it out of VERIFYING.
 * - Quarantine source stamping keeps the original source apart from the
 *   assessed source; the original is never overwritten.
 */
class EnterpriseInventoryService
{
    /** Transitions reserved for the recovery service (ENT-R1). */
    public const RECOVERY_TRANSITIONS = [
        EnterpriseInventoryKit::STATUS_QUARANTINED => [EnterpriseInventoryKit::STATUS_VERIFYING],
        EnterpriseInventoryKit::STATUS_VERIFYING => [
            EnterpriseInventoryKit::STATUS_READY,
            EnterpriseInventoryKit::STATUS_QUARANTINED,
        ],
    ];

    public static function kitLockName(int $kitId): string
    {
        return "enterprise-kit-{$kitId}";
    }

    public function transition(EnterpriseInventoryKit $kit, string $to, string $event, ?string $detail = null, string $actorType = EnterpriseInventoryLog::ACTOR_SYSTEM, ?int $actorId = null): EnterpriseInventoryKit
    {
        $lock = Cache::lock(self::kitLockName((int) $kit->id), 30);
        return $lock->block(10, function () use ($kit, $to, $event, $detail, $actorType, $actorId) {
            // State re-check under the lock (E-03): the caller's copy may
            // be stale relative to a writer that just finished.
            $kit->refresh();
            return $this->transitionInLock($kit, $to, $event, $detail, $actorType, $actorId);
        });
    }

    /**
     * Transition assuming the caller already holds the kit lock (see
     * transition()). With $recovery = true the recovery-only transition
     * table applies instead of the general one; the general path refuses
     * recovery moves outright.
     */
    /**
     * The state change itself, with NO lock acquisition.
     *
     * CONTRACT (ENT-R1-R3 M-2-R2): the caller MUST already hold
     * protection for this kit — either the kit cache lock (see
     * transition() / withKitLock()) or the kit row lock inside an
     * open database transaction — and MUST pass the protected
     * (locked / freshly re-read) kit instance. Production callers
     * inside a transaction that already holds the kit row lock use
     * this entry; taking the cache lock there (via transition())
     * would invert the uniform lock order (cache lock first, row
     * locks second) and is forbidden.
     */
    public function transitionInLock(EnterpriseInventoryKit $kit, string $to, string $event, ?string $detail = null, string $actorType = EnterpriseInventoryLog::ACTOR_SYSTEM, ?int $actorId = null, bool $recovery = false): EnterpriseInventoryKit
    {
        if ($kit->status === $to) {
            // F-P-19-08: a same-state "transition" is a NO-OP, and it
            // must say so in the audit chain. Previously it returned
            // silently — no state change AND no log — so callers (and
            // auditors) could not distinguish "moved and logged" from
            // "was already there, nothing happened". The requested
            // event is deliberately NOT written (no transition
            // occurred); this explicit noop event is written instead.
            EnterpriseInventoryLog::record($kit->id, 'kit.transition_noop', "already {$to}; same-state call via event {$event} changed nothing", $actorType, $actorId);
            return $kit;
        }
        if ($recovery) {
            $allowed = self::RECOVERY_TRANSITIONS[$kit->status] ?? [];
            if (!in_array($to, $allowed, true)) {
                throw new \RuntimeException("Enterprise kit #{$kit->id} cannot recovery-transition {$kit->status} -> {$to}");
            }
        } else {
            if ($kit->status === EnterpriseInventoryKit::STATUS_QUARANTINED
                && $to === EnterpriseInventoryKit::STATUS_VERIFYING) {
                throw new \RuntimeException("Enterprise kit #{$kit->id} QUARANTINED -> VERIFYING is reserved for the recovery service (ENT-R1)");
            }
            if ($kit->hasOpenRecoveryEpisode()
                && $kit->status === EnterpriseInventoryKit::STATUS_VERIFYING) {
                // ENT-R1-R1 M-1: while a recovery episode is open the
                // general path may not move the kit out of VERIFYING in
                // ANY direction (previously only READY / QUARANTINED
                // were refused, leaving e.g. BUILDING reachable). The
                // recovery service is the only mover of episode kits.
                throw new \RuntimeException("Enterprise kit #{$kit->id} is in a recovery episode; only the recovery service may move it out of VERIFYING (ENT-R1)");
            }
            if (!$kit->canTransitionTo($to)) {
                throw new \RuntimeException("Enterprise kit #{$kit->id} cannot transition {$kit->status} -> {$to}");
            }
        }
        $from = $kit->status;
        // R2-P3-056 (F-P-12-30): register THIS kit for the bypass so the
        // guard window no longer authorises unrelated kits changed by
        // nested calls inside the save.
        EnterpriseInventoryKit::bypassStatusGuardFor($kit);
        try {
            EnterpriseInventoryKit::withoutStatusGuard(function () use ($kit, $to) {
                $kit->status = $to;
                $kit->save();
            });
        } finally {
            EnterpriseInventoryKit::clearStatusGuardBypassFor($kit);
        }
        EnterpriseInventoryLog::record($kit->id, $event, $detail ?? "{$from} -> {$to}", $actorType, $actorId);
        return $kit;
    }

    /**
     * Stamp the quarantine source on a kit that is (or is becoming)
     * QUARANTINED. The first source ever recorded is preserved in
     * quarantine_original_source; later assessments only replace the
     * assessed quarantine_source. Never touches the kit status.
     */
    public function markQuarantineSource(EnterpriseInventoryKit $kit, string $source, ?string $detail = null, string $actorType = EnterpriseInventoryLog::ACTOR_SYSTEM, ?int $actorId = null): EnterpriseInventoryKit
    {
        $this->stampQuarantineSource($kit, $source, $detail, $actorType, $actorId);
        return $kit;
    }

    /**
     * The stamp itself, without any locking of its own: callers that
     * already hold the kit lock (or a row lock inside a transaction)
     * use this so the stamp lands in the same atomic unit as the state
     * change it belongs to (ENT-R1-R1 M-2).
     */
    public function stampQuarantineSource(EnterpriseInventoryKit $kit, string $source, ?string $detail = null, string $actorType = EnterpriseInventoryLog::ACTOR_SYSTEM, ?int $actorId = null): void
    {
        if (!in_array($source, EnterpriseInventoryKit::QUARANTINE_SOURCES, true)) {
            throw new \RuntimeException("Unknown quarantine source: {$source}");
        }
        if (empty($kit->quarantine_original_source)) {
            $kit->quarantine_original_source = $source;
        }
        $kit->quarantine_source = $source;
        if ($detail !== null) {
            $kit->quarantine_detail = $detail;
        }
        $kit->save();
        EnterpriseInventoryLog::record($kit->id, 'kit.quarantine_source', "source={$source}" . ($detail !== null ? " detail={$detail}" : ''), $actorType, $actorId);
    }

    /**
     * Run a callback under the per-kit cache lock. Lock order across
     * the enterprise services is uniform (ENT-R1-R2 M-2-R1): the kit
     * cache lock first, database row locks second — never the reverse.
     */
    public function withKitLock(EnterpriseInventoryKit $kit, callable $callback): mixed
    {
        $lock = Cache::lock(self::kitLockName((int) $kit->id), 30);
        return $lock->block(10, $callback);
    }

    /**
     * Quarantine a kit and stamp its source as ONE atomic operation
     * (ENT-R1-R1 M-2): the kit lock is taken once, the state re-checked,
     * and the transition + source stamp commit in a single database
     * transaction. The previous shape — transition() (lock taken and
     * released) followed by a separate markQuarantineSource() save —
     * could leave a quarantined kit without its source if the process
     * died between the two writes.
     */
    public function quarantineWithSource(EnterpriseInventoryKit $kit, string $event, ?string $detail, string $source, string $actorType = EnterpriseInventoryLog::ACTOR_SYSTEM, ?int $actorId = null, ?string $sourceDetail = null): EnterpriseInventoryKit
    {
        return $this->withKitLock($kit, fn () => $this->quarantineWithSourceLocked($kit, $event, $detail, $source, $actorType, $actorId, $sourceDetail));
    }

    /**
     * The atomic quarantine + stamp for callers that already hold
     * protection for this kit (ENT-R1-R2 M-2-R1, ENT-R1-R3 M-2-R2):
     * either the kit cache lock, or the kit row lock inside an open
     * database transaction. The kit row is re-read under a database
     * row lock inside the transaction and the decision is made on
     * that locked state, not on the caller's possibly stale instance.
     * Callers holding neither protection must use
     * quarantineWithSource(), which takes the cache lock first.
     */
    public function quarantineWithSourceLocked(EnterpriseInventoryKit $kit, string $event, ?string $detail, string $source, string $actorType = EnterpriseInventoryLog::ACTOR_SYSTEM, ?int $actorId = null, ?string $sourceDetail = null): EnterpriseInventoryKit
    {
        return DB::transaction(function () use ($kit, $event, $detail, $source, $actorType, $actorId, $sourceDetail) {
            $locked = EnterpriseInventoryKit::whereKey($kit->id)->lockForUpdate()->first() ?? $kit;
            $this->transitionInLock($locked, EnterpriseInventoryKit::STATUS_QUARANTINED, $event, $detail, $actorType, $actorId);
            $this->stampQuarantineSource($locked, $source, $sourceDetail ?? $detail, $actorType, $actorId);
            return $locked;
        });
    }

    /** Recount READY kits per purpose into the config row. */
    public function refreshLevel(int $purposeId): int
    {
        $ready = EnterpriseInventoryKit::where('purpose_id', $purposeId)
            ->where('status', EnterpriseInventoryKit::STATUS_READY)
            ->count();
        $affected = EnterpriseInventoryConfig::where('purpose_id', $purposeId)
            ->update(['current_level' => $ready]);
        if ($affected === 0 && !EnterpriseInventoryConfig::where('purpose_id', $purposeId)->exists()) {
            // F-P-19-09: updating a purpose with NO config row affects
            // 0 rows — the recount used to vanish silently while the
            // caller still saw a plausible READY count. The count is
            // still returned (it is true), but the missing persistence
            // is now on the record.
            EnterpriseInventoryLog::record(null, 'inventory.level_config_missing', "refreshLevel: no EnterpriseInventoryConfig row for purpose {$purposeId}; READY count {$ready} could not be persisted");
        }
        return $ready;
    }

    public function targetLevel(int $purposeId): int
    {
        return (int) (EnterpriseInventoryConfig::where('purpose_id', $purposeId)->value('target_level') ?? EnterpriseInventoryConfig::DEFAULT_TARGET_LEVEL);
    }

    /** Kits that count toward the stock target (being built or ready to hand out). */
    public function activeStockCount(int $purposeId): int
    {
        return EnterpriseInventoryKit::where('purpose_id', $purposeId)
            ->whereIn('status', [
                EnterpriseInventoryKit::STATUS_BUILDING,
                EnterpriseInventoryKit::STATUS_VERIFYING,
                EnterpriseInventoryKit::STATUS_READY,
                EnterpriseInventoryKit::STATUS_HELD,
                EnterpriseInventoryKit::STATUS_RESERVED,
            ])
            ->count();
    }

    /**
     * ENT-R1 stock metrics with the two headline numbers kept separate:
     * ready_level is what can be handed out now; active_stock_count also
     * counts in-flight work (BUILDING / VERIFYING, including recovery
     * episodes) and held/reserved kits. Assigned and cooldown figures
     * are reported so the replenishment decision can be audited.
     *
     * @return array{target_level: int, ready_level: int, active_stock_count: int, in_flight_count: int, assigned_count: int, quarantined_count: int, quarantined_cooldown_count: int}
     */
    public function stockMetrics(int $purposeId): array
    {
        $countBy = fn(array $statuses) => EnterpriseInventoryKit::where('purpose_id', $purposeId)
            ->whereIn('status', $statuses)
            ->count();
        $ready = $countBy([EnterpriseInventoryKit::STATUS_READY]);
        $inFlight = $countBy([
            EnterpriseInventoryKit::STATUS_BUILDING,
            EnterpriseInventoryKit::STATUS_VERIFYING,
        ]);
        return [
            'target_level' => $this->targetLevel($purposeId),
            'ready_level' => $ready,
            'active_stock_count' => $ready + $inFlight + $countBy([
                EnterpriseInventoryKit::STATUS_HELD,
                EnterpriseInventoryKit::STATUS_RESERVED,
            ]),
            'in_flight_count' => $inFlight,
            'assigned_count' => $countBy([
                EnterpriseInventoryKit::STATUS_ASSIGNED,
                EnterpriseInventoryKit::STATUS_ASSIGNED_LEGACY,
                EnterpriseInventoryKit::STATUS_GRACE_HELD,
            ]),
            'quarantined_count' => $countBy([EnterpriseInventoryKit::STATUS_QUARANTINED]),
            'quarantined_cooldown_count' => EnterpriseInventoryKit::where('purpose_id', $purposeId)
                ->where('status', EnterpriseInventoryKit::STATUS_QUARANTINED)
                ->whereNotNull('recovery_cooldown_until')
                ->where('recovery_cooldown_until', '>', now())
                ->count(),
        ];
    }

    /**
     * Replenishment gap: how many more kits must be started so that
     * ready + in-flight reaches the target. Kits in failure cooldown
     * are excluded from supply (they may return via recovery, but the
     * gap does not wait for them); in-flight BUILDING/VERIFYING kits
     * count in full so an in-flight kit never triggers a duplicate
     * shell.
     */
    public function replenishmentGap(int $purposeId): int
    {
        $metrics = $this->stockMetrics($purposeId);
        return max(0, $metrics['target_level'] - $metrics['ready_level'] - $metrics['in_flight_count']);
    }

    /**
     * Next per-purpose sequence number (#001, #002, ...).
     *
     * F-P-19-10: the previous shape put lockForUpdate() on the
     * max('sequence') AGGREGATE query — an aggregate locks no kit rows,
     * so two concurrent builders could both read the same max and both
     * hand out the same sequence. The lock now anchors on real rows:
     * the purpose's config row (the per-purpose serialization point,
     * when one exists) and every existing kit row of the purpose are
     * selected FOR UPDATE inside the transaction before the max is
     * read, so a concurrent nextSequence()/kit creation for the same
     * purpose waits until this transaction commits.
     */
    public function nextSequence(int $purposeId): int
    {
        return DB::transaction(function () use ($purposeId) {
            EnterpriseInventoryConfig::where('purpose_id', $purposeId)
                ->lockForUpdate()
                ->first();
            EnterpriseInventoryKit::where('purpose_id', $purposeId)
                ->select('id')
                ->lockForUpdate()
                ->get();
            $max = EnterpriseInventoryKit::where('purpose_id', $purposeId)
                ->max('sequence');
            return (int) $max + 1;
        });
    }
}

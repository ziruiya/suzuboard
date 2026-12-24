<?php

namespace App\Services\Enterprise;

use App\Models\EnterpriseInventoryKit;
use App\Models\EnterpriseInventoryLog;
use App\Models\EnterpriseRecoveryAttempt;
use App\Models\EnterpriseRecoveryBatch;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * ENT-R1: the single entry point for QUARANTINED -> VERIFYING -> READY
 * recovery. No other code path may move a kit along this channel (the
 * general transition table does not contain it, the inventory service
 * refuses it outside this service, and the kit model rejects direct
 * status writes).
 *
 * Rules (design-frozen):
 * - Only kits whose assessed quarantine source is HEALTH_FAILURE and
 *   that are unassigned may enter VERIFYING.
 * - An episode needs REQUIRED_ROUNDS consecutive full-verification
 *   PASSes; rounds must start at least ROUND_INTERVAL_SECONDS apart
 *   (server-side, from the persisted round records).
 * - Any failed round returns the kit to QUARANTINED and starts a
 *   cooldown of at least COOLDOWN_SECONDS during which a new episode
 *   is refused.
 * - Every round is an independent EnterpriseRecoveryAttempt record
 *   carrying the full-verification result reference.
 * - All write operations on a kit run under the per-kit lock with a
 *   state re-check (E-03).
 */
class EnterpriseKitRecoveryService
{
    public const REQUIRED_ROUNDS = 3;
    public const ROUND_INTERVAL_SECONDS = 300;
    public const COOLDOWN_SECONDS = 3600;

    /**
     * Frozen whitelist for the one-time batch registration (ENT-R1).
     * F-P-19-19: the registration entry itself is closed by default —
     * see the gate at the top of registerBatch().
     */
    public const FROZEN_KIT_IDS = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24];

    public function __construct(
        private EnterpriseInventoryService $inventory,
        private EnterpriseInventoryHealthService $health,
    ) {
    }

    /**
     * Register quarantine sources for a frozen-whitelist batch. This is
     * the one-time evidence-based registration entry (R1): it records
     * the assessed source per kit with its evidence reference; it never
     * changes a kit status and never starts recovery. Idempotent on
     * $batchId — a repeated run returns the stored audit results.
     *
     * ENT-R1-R1 M-2 hardening:
     * - Evidence is mandatory per kit: a kit with a missing or blank
     *   evidence reference refuses the whole batch before any write.
     *   (The R1 version silently stamped a placeholder text, which
     *   would have manufactured HEALTH_FAILURE eligibility without
     *   evidence.)
     * - Runs are serialized per batch id; a late concurrent run reads
     *   back the committed results instead of re-stamping.
     * - All writes (per-kit stamps under row lock with eligibility
     *   re-verified inside the lock, plus the batch audit row) commit
     *   in ONE transaction — a failure midway leaves no source stamped
     *   without its batch audit row.
     * - $dryRun is TRULY read-only (ENT-R1-R2 M-2-R1): it evaluates
     *   the shared per-kit decision logic on plain reads and never
     *   calls a stamp, a save, a log write or a batch insert. (The
     *   R1-R1 dry-run executed the writes and rolled them back, which
     *   on production MySQL still takes write locks and advances
     *   AUTO_INCREMENT — not read-only.)
     *
     * @param array<int, string> $evidence kit id => evidence reference
     * @return array<int, array{kit_id: int, original_status: ?string, original_source: ?string, outcome: string}>
     */
    public function registerBatch(string $batchId, array $kitIds, array $evidence, ?int $adminId = null, bool $dryRun = false): array
    {
        // F-P-19-19: this entry was designed as a ONE-TIME registration,
        // but it stayed live indefinitely — any caller with a self-made
        // evidence string could stamp HEALTH_FAILURE (recovery-channel
        // eligibility) onto any quarantined unassigned kit in the frozen
        // list, with no expiry and no batch-id constraint. The entry is
        // now closed by default: NEW registrations require the explicit
        // config opt-in (suzu_enterprise.recovery_batch_registration_enabled)
        // and, when an allowlist is configured, a whitelisted batch id.
        // Re-reading an already-registered batch (idempotent replay /
        // dry-run of a committed batch) stays allowed — it writes nothing.
        $alreadyRegistered = EnterpriseRecoveryBatch::where('batch_id', $batchId)->exists();
        if (!$alreadyRegistered) {
            if (!config('suzu_enterprise.recovery_batch_registration_enabled', false)) {
                throw new \RuntimeException('recovery batch registration is closed (one-time ENT-R1 entry retired; enable suzu_enterprise.recovery_batch_registration_enabled to re-open it for a named batch)');
            }
            $allowlist = (array) config('suzu_enterprise.recovery_batch_id_allowlist', []);
            if ($allowlist !== [] && !in_array($batchId, $allowlist, true)) {
                throw new \RuntimeException('batch id is not on the recovery registration allowlist: ' . $batchId);
            }
        }
        $kitIds = array_values(array_unique(array_map('intval', $kitIds)));
        $outside = array_diff($kitIds, self::FROZEN_KIT_IDS);
        if ($outside !== []) {
            throw new \RuntimeException('Kit ids outside the frozen whitelist: ' . implode(',', $outside));
        }
        $missing = [];
        foreach ($kitIds as $kitId) {
            $ref = $evidence[$kitId] ?? null;
            if ($ref === null || trim((string) $ref) === '') {
                $missing[] = $kitId;
            }
        }
        if ($missing !== []) {
            throw new \RuntimeException('Missing or blank evidence reference for kits: ' . implode(',', $missing) . '; batch registration refuses to stamp HEALTH_FAILURE without per-kit evidence');
        }
        sort($kitIds);
        if ($dryRun) {
            $existing = EnterpriseRecoveryBatch::where('batch_id', $batchId)->first();
            if ($existing) {
                return $existing->results;
            }
            $results = [];
            foreach ($kitIds as $kitId) {
                $kit = EnterpriseInventoryKit::find($kitId);
                $results[] = [
                    'kit_id' => $kitId,
                    'original_status' => $kit?->status,
                    'original_source' => $kit?->quarantine_source,
                    'outcome' => $this->registrationDecision($kit),
                ];
            }
            return $results;
        }
        $lock = Cache::lock("enterprise-recovery-batch-{$batchId}", 120);
        return $lock->block(30, function () use ($batchId, $kitIds, $evidence, $adminId) {
            $existing = EnterpriseRecoveryBatch::where('batch_id', $batchId)->first();
            if ($existing) {
                return $existing->results;
            }
            try {
                return DB::transaction(fn() => $this->registerBatchWrites($batchId, $kitIds, $evidence, $adminId));
            } catch (\Illuminate\Database\QueryException $e) {
                // The batch_id unique index is the durable idempotency
                // guard (ENT-R1-R2 M-2-R1): if a concurrent run won the
                // insert race despite the cache lock, read its
                // committed results back instead of failing.
                $winner = EnterpriseRecoveryBatch::where('batch_id', $batchId)->first();
                if ($winner) {
                    return $winner->results;
                }
                throw $e;
            }
        });
    }

    /**
     * The single per-kit registration decision, shared by the write
     * path (evaluated on the row-locked kit) and the read-only
     * dry-run (evaluated on a plain read).
     */
    private function registrationDecision(?EnterpriseInventoryKit $kit): string
    {
        if (!$kit) {
            return 'not_found';
        }
        if ($kit->status !== EnterpriseInventoryKit::STATUS_QUARANTINED) {
            return 'skipped_not_quarantined';
        }
        if ($kit->current_user_id !== null || $kit->current_order_id !== null) {
            return 'skipped_assigned';
        }
        if ($kit->quarantine_source !== null && $kit->quarantine_source !== EnterpriseInventoryKit::SOURCE_HEALTH_FAILURE) {
            // A source assessed through another channel (MANUAL /
            // SECURITY / UNKNOWN) is never overwritten by a batch.
            return 'skipped_source_conflict';
        }
        return 'registered';
    }

    /**
     * The writes of registerBatch(), assuming the caller holds the
     * batch lock and a transaction. Each kit row is locked and its
     * eligibility re-verified inside the lock before stamping.
     *
     * @param array<int, string> $evidence
     * @return array<int, array{kit_id: int, original_status: ?string, original_source: ?string, outcome: string}>
     */
    private function registerBatchWrites(string $batchId, array $kitIds, array $evidence, ?int $adminId): array
    {
        $results = [];
        foreach ($kitIds as $kitId) {
            $kit = EnterpriseInventoryKit::lockForUpdate()->find($kitId);
            $outcome = $this->registrationDecision($kit);
            if ($outcome !== 'registered') {
                $results[] = ['kit_id' => $kitId, 'original_status' => $kit?->status, 'original_source' => $kit?->quarantine_source, 'outcome' => $outcome];
                continue;
            }
            $originalStatus = $kit->status;
            $originalSource = $kit->quarantine_source;
            $this->inventory->stampQuarantineSource(
                $kit,
                EnterpriseInventoryKit::SOURCE_HEALTH_FAILURE,
                (string) $evidence[$kitId],
                EnterpriseInventoryLog::ACTOR_ADMIN,
                $adminId
            );
            $kit->recovery_batch_id = $batchId;
            $kit->save();
            $results[] = ['kit_id' => $kitId, 'original_status' => $originalStatus, 'original_source' => $originalSource, 'outcome' => 'registered'];
        }
        EnterpriseRecoveryBatch::create([
            'batch_id' => $batchId,
            'admin_id' => $adminId,
            'kit_ids' => $kitIds,
            'results' => $results,
        ]);
        return $results;
    }

    /**
     * Open a recovery episode: QUARANTINED -> VERIFYING. Eligibility is
     * re-checked under the kit lock.
     */
    public function startRecovery(EnterpriseInventoryKit $kit, ?int $adminId = null): EnterpriseInventoryKit
    {
        $lock = Cache::lock(EnterpriseInventoryService::kitLockName((int) $kit->id), 30);
        return $lock->block(10, function () use ($kit, $adminId) {
            // ENT-R1-R2 M-2-R1: eligibility is decided on the kit row
            // re-read under a database row lock inside the transaction
            // (cache lock first, row lock second — the uniform order),
            // never on the caller's possibly stale instance. Episode
            // marker + status change commit in the same transaction
            // (ENT-R1-R1 M-1).
            return DB::transaction(function () use ($kit, $adminId) {
                $locked = EnterpriseInventoryKit::lockForUpdate()->find($kit->id);
                if (!$locked) {
                    throw new \RuntimeException("Kit #{$kit->id} no longer exists; recovery cannot start");
                }
                if ($locked->status !== EnterpriseInventoryKit::STATUS_QUARANTINED) {
                    throw new \RuntimeException("Kit #{$locked->id} is not QUARANTINED (status {$locked->status}); recovery cannot start");
                }
                if ($locked->quarantine_source !== EnterpriseInventoryKit::SOURCE_HEALTH_FAILURE) {
                    throw new \RuntimeException("Kit #{$locked->id} quarantine source is " . ($locked->quarantine_source ?? 'null') . '; only HEALTH_FAILURE kits may use the fast recovery channel');
                }
                if ($locked->current_user_id !== null || $locked->current_order_id !== null) {
                    throw new \RuntimeException("Kit #{$locked->id} is still assigned; recovery requires an unassigned kit");
                }
                if ($locked->hasOpenRecoveryEpisode()) {
                    throw new \RuntimeException("Kit #{$locked->id} already has an open recovery episode");
                }
                if ($locked->recovery_cooldown_until && $locked->recovery_cooldown_until->isFuture()) {
                    throw new \RuntimeException("Kit #{$locked->id} is in recovery cooldown until {$locked->recovery_cooldown_until->toDateTimeString()}");
                }
                $locked->recovery_episode_id = (string) Str::uuid();
                $locked->save();
                $this->inventory->transitionInLock($locked, EnterpriseInventoryKit::STATUS_VERIFYING, 'kit.recovery_started', "episode {$locked->recovery_episode_id}", EnterpriseInventoryLog::ACTOR_ADMIN, $adminId, recovery: true);
                return $locked;
            });
        });
    }

    /**
     * Run the next verification round of the open episode. Enforces the
     * minimum interval between round starts, records the round, and
     * drives the episode outcome: REQUIRED_ROUNDS consecutive persisted
     * PASSes -> READY; any FAIL / exception / interruption -> back to
     * QUARANTINED + cooldown. A probe deferred by probe-identity lock
     * contention (ENT-PROBE-01) is neither: the attempt finalizes as
     * DEFERRED and the episode stays open.
     *
     * ENT-R1-R1 M-4/M-5: promotion is decided by the persisted
     * consecutive-PASS streak of the CURRENT episode, never by the
     * attempt count or round number (the R1 code promoted on
     * round_no >= 3, so PASS + exception-PENDING + PASS would have
     * released a kit on only two valid passes). A verification that
     * throws finalizes its attempt as FAIL and closes the episode. A
     * PENDING attempt found while holding the kit lock is orphaned by
     * construction — a live round holds this lock from attempt
     * creation to finalization — and is finalized as an interruption
     * (episode closed + cooldown) instead of being silently counted.
     * The probe result is committed only after re-verifying, under a
     * row lock, that the episode, the VERIFYING status and the
     * unassigned state are still exactly what the round started
     * against; a superseded result is discarded, never applied.
     *
     * @return array{outcome: string, round_no: int, kit_status: string}
     */
    public function runRound(EnterpriseInventoryKit $kit, ?int $adminId = null): array
    {
        // The lock must outlive a full verification including its retry
        // backoff window (20+40+60+90s) plus probe time.
        $lock = Cache::lock(EnterpriseInventoryService::kitLockName((int) $kit->id), 600);
        return $lock->block(10, function () use ($kit, $adminId) {
            $kit->refresh();
            if ($kit->status !== EnterpriseInventoryKit::STATUS_VERIFYING || !$kit->hasOpenRecoveryEpisode()) {
                throw new \RuntimeException("Kit #{$kit->id} has no open recovery episode to run a round against");
            }
            $episodeId = $kit->recovery_episode_id;

            $orphan = EnterpriseRecoveryAttempt::where('kit_id', $kit->id)
                ->where('episode_id', $episodeId)
                ->where('outcome', EnterpriseRecoveryAttempt::OUTCOME_PENDING)
                ->orderBy('round_no')
                ->first();
            if ($orphan) {
                return $this->finalizeInterruptedRound($kit, $orphan, $adminId);
            }

            $rounds = EnterpriseRecoveryAttempt::where('kit_id', $kit->id)
                ->where('episode_id', $episodeId)
                ->orderBy('round_no')
                ->get();
            $lastRound = $rounds->last();
            if ($lastRound && $lastRound->started_at->copy()->addSeconds(self::ROUND_INTERVAL_SECONDS)->isFuture()) {
                $wait = (int) now()->diffInSeconds($lastRound->started_at->copy()->addSeconds(self::ROUND_INTERVAL_SECONDS), false);
                throw new \RuntimeException("Recovery rounds for kit #{$kit->id} must start at least " . self::ROUND_INTERVAL_SECONDS . "s apart; retry in {$wait}s");
            }
            $roundNo = $rounds->count() + 1;
            $attempt = EnterpriseRecoveryAttempt::create([
                'kit_id' => $kit->id,
                'episode_id' => $episodeId,
                'round_no' => $roundNo,
                'started_at' => now(),
                'outcome' => EnterpriseRecoveryAttempt::OUTCOME_PENDING,
            ]);
            // ENT-R1-R2 M-5-R1: the recovery probe is side-effect
            // free — probeKit() writes no health truth (no probe
            // timestamps, fail counters or health logs). The health
            // truth of a round is written only inside the commit
            // transaction, after re-verification, via
            // recordRecoveryResult(); a stale round leaves the kit's
            // health record exactly as it was.
            $result = null;
            $thrown = null;
            try {
                $result = $this->health->probeKit($kit, 'full');
            } catch (\Throwable $e) {
                $thrown = $e;
            }
            return $this->commitRoundResult($kit, $attempt, $episodeId, $result, $thrown, $adminId);
        });
    }

    /**
     * Commit a finished probe as the round outcome, atomically with
     * the kit state it implies. Returns null from the transaction when
     * the state the round started against no longer holds — the result
     * is then discarded as stale (ENT-R1-R1 M-5).
     *
     * @return array{outcome: string, round_no: int, kit_status: string}
     */
    private function commitRoundResult(EnterpriseInventoryKit $kit, EnterpriseRecoveryAttempt $attempt, string $episodeId, ?array $result, ?\Throwable $thrown, ?int $adminId): array
    {
        $passed = $thrown === null && ($result['ok'] ?? false) === true;
        $deferred = $thrown === null && ($result['deferred'] ?? false) === true;
        $committed = DB::transaction(function () use ($kit, $attempt, $episodeId, $result, $thrown, $passed, $deferred, $adminId) {
            $fresh = EnterpriseInventoryKit::lockForUpdate()->find($kit->id);
            if (!$fresh
                || $fresh->status !== EnterpriseInventoryKit::STATUS_VERIFYING
                || $fresh->recovery_episode_id !== $episodeId
                || $fresh->current_user_id !== null
                || $fresh->current_order_id !== null) {
                return null; // stale: episode / status / assignment moved on during the probe
            }
            // ENT-R1-R2 M-5-R1: the attempt itself is re-verified
            // under its row lock (kit row first, attempt row second —
            // the same order as the interruption path): it must still
            // be PENDING and still belong to this kit and episode,
            // otherwise this commit is stale and must apply nothing.
            $row = EnterpriseRecoveryAttempt::lockForUpdate()->find($attempt->id);
            if (!$row
                || $row->outcome !== EnterpriseRecoveryAttempt::OUTCOME_PENDING
                || (int) $row->kit_id !== (int) $kit->id
                || $row->episode_id !== $episodeId) {
                return null;
            }
            if ($deferred) {
                // ENT-PROBE-01: probe-identity lock contention — the
                // probe never ran, so this round is neither a PASS
                // nor a health failure. The attempt is finalized as
                // DEFERRED (full audit: checks + kit log event), the
                // episode stays OPEN, no health truth is written, no
                // cooldown starts, and the consecutive-PASS streak
                // skips DEFERRED attempts. Round spacing still
                // applies from this attempt's started_at, so a
                // deferred round cannot be used to accelerate the
                // episode or sidestep any discipline.
                $row->outcome = EnterpriseRecoveryAttempt::OUTCOME_DEFERRED;
                $row->finished_at = now();
                $row->checks_ref = json_encode($result['checks'] ?? []);
                $row->save();
                EnterpriseInventoryLog::record($kit->id, 'kit.recovery_round_deferred', "episode {$episodeId} round {$attempt->round_no}: probe deferred (probe-identity lock contention); episode stays open", EnterpriseInventoryLog::ACTOR_ADMIN, $adminId);
                return ['outcome' => 'deferred', 'round_no' => (int) $attempt->round_no, 'kit_status' => $fresh->status, 'level_purpose' => null];
            }
            // The round is being committed: only now does its health
            // truth land on the kit (probe timestamps, freshness,
            // fail counter), inside this same transaction.
            if ($result !== null) {
                $this->health->recordRecoveryResult($fresh, $result);
            }
            $row->finished_at = now();
            if ($thrown !== null) {
                $row->outcome = EnterpriseRecoveryAttempt::OUTCOME_FAIL;
                $row->checks_ref = json_encode(['error' => 'verification exception: ' . $thrown->getMessage()]);
            } elseif ($passed) {
                $row->outcome = EnterpriseRecoveryAttempt::OUTCOME_PASS;
                $row->checks_ref = json_encode($result['checks'] ?? []);
            } else {
                $row->outcome = EnterpriseRecoveryAttempt::OUTCOME_FAIL;
                $row->checks_ref = json_encode($result['checks'] ?? []);
            }
            $row->save();

            if ($passed) {
                $streak = $this->consecutivePassStreak((int) $kit->id, $episodeId);
                if ($streak >= self::REQUIRED_ROUNDS) {
                    $fresh->recovery_episode_id = null;
                    $fresh->save();
                    $this->inventory->transitionInLock($fresh, EnterpriseInventoryKit::STATUS_READY, 'kit.recovery_completed', "episode {$episodeId}: " . self::REQUIRED_ROUNDS . ' consecutive full passes', EnterpriseInventoryLog::ACTOR_ADMIN, $adminId, recovery: true);
                    return ['outcome' => 'completed', 'round_no' => (int) $attempt->round_no, 'kit_status' => $fresh->status, 'level_purpose' => (int) $fresh->purpose_id];
                }
                EnterpriseInventoryLog::record($kit->id, 'kit.recovery_round_passed', "episode {$episodeId} round {$attempt->round_no}: consecutive pass {$streak}/" . self::REQUIRED_ROUNDS, EnterpriseInventoryLog::ACTOR_ADMIN, $adminId);
                return ['outcome' => 'round_passed', 'round_no' => (int) $attempt->round_no, 'kit_status' => $fresh->status, 'level_purpose' => null];
            }

            $fresh->recovery_episode_id = null;
            $fresh->recovery_cooldown_until = now()->addSeconds(self::COOLDOWN_SECONDS);
            $fresh->save();
            $reason = $thrown !== null ? 'verification exception' : "round {$attempt->round_no} failed";
            $this->inventory->transitionInLock($fresh, EnterpriseInventoryKit::STATUS_QUARANTINED, 'kit.recovery_failed', "episode {$episodeId} {$reason}; cooldown " . self::COOLDOWN_SECONDS . 's', EnterpriseInventoryLog::ACTOR_ADMIN, $adminId, recovery: true);
            return ['outcome' => 'failed', 'round_no' => (int) $attempt->round_no, 'kit_status' => $fresh->status, 'level_purpose' => (int) $fresh->purpose_id];
        });

        if ($committed === null) {
            // Stale result: finalize the attempt as evidence of the
            // discarded run and touch nothing else — whoever owns the
            // kit's current state decides what happens next.
            // F-P-19-20: the discarded round is finalized DEFERRED, not
            // FAIL. consecutivePassStreak() derives promotion from the
            // attempt outcome sequence and a FAIL breaks the streak —
            // a round that produced no health fact must not break it
            // (DEFERRED is the streak-invisible outcome, ENT-PROBE-01).
            DB::transaction(function () use ($attempt, $episodeId) {
                $row = EnterpriseRecoveryAttempt::lockForUpdate()->find($attempt->id);
                if ($row && $row->outcome === EnterpriseRecoveryAttempt::OUTCOME_PENDING) {
                    $row->outcome = EnterpriseRecoveryAttempt::OUTCOME_DEFERRED;
                    $row->finished_at = now();
                    $row->checks_ref = json_encode(['error' => 'stale result discarded: episode, status or assignment changed during verification']);
                    $row->save();
                }
            });
            EnterpriseInventoryLog::record($kit->id, 'kit.recovery_stale_discarded', "episode {$episodeId} round {$attempt->round_no}: probe result discarded as stale", EnterpriseInventoryLog::ACTOR_ADMIN, $adminId);
            return ['outcome' => 'stale_discarded', 'round_no' => (int) $attempt->round_no, 'kit_status' => $kit->fresh()->status];
        }
        if ($committed['level_purpose'] !== null) {
            $this->inventory->refreshLevel($committed['level_purpose']);
        }
        unset($committed['level_purpose']);
        return $committed;
    }

    /**
     * Finalize an orphaned PENDING attempt (its execution died before
     * committing) as an interruption: FAIL on the attempt, episode
     * closed, kit back to QUARANTINED with cooldown — one transaction.
     *
     * @return array{outcome: string, round_no: int, kit_status: string}
     */
    private function finalizeInterruptedRound(EnterpriseInventoryKit $kit, EnterpriseRecoveryAttempt $orphan, ?int $adminId): array
    {
        $episodeId = $orphan->episode_id;
        $committed = DB::transaction(function () use ($kit, $orphan, $episodeId, $adminId) {
            // ENT-R1-R2 M-5-R1: same lock order as the normal commit —
            // kit row first, attempt row second. The interruption is
            // applied to the kit only if the episode state is exactly
            // as the orphan left it AND the kit is still unassigned;
            // otherwise only the attempt is finalized and whoever owns
            // the kit's current state keeps it untouched.
            $fresh = EnterpriseInventoryKit::lockForUpdate()->find($kit->id);
            $row = EnterpriseRecoveryAttempt::lockForUpdate()->find($orphan->id);
            if (!$row || $row->outcome !== EnterpriseRecoveryAttempt::OUTCOME_PENDING) {
                return null;
            }
            $row->outcome = EnterpriseRecoveryAttempt::OUTCOME_FAIL;
            $row->finished_at = now();
            $row->checks_ref = json_encode(['error' => 'interrupted: the executing process died before finalizing this round']);
            $row->save();
            if ($fresh
                && $fresh->status === EnterpriseInventoryKit::STATUS_VERIFYING
                && $fresh->recovery_episode_id === $episodeId
                && $fresh->current_user_id === null
                && $fresh->current_order_id === null) {
                $fresh->recovery_episode_id = null;
                $fresh->recovery_cooldown_until = now()->addSeconds(self::COOLDOWN_SECONDS);
                $fresh->save();
                $this->inventory->transitionInLock($fresh, EnterpriseInventoryKit::STATUS_QUARANTINED, 'kit.recovery_interrupted', "episode {$episodeId} round {$orphan->round_no} interrupted; cooldown " . self::COOLDOWN_SECONDS . 's', EnterpriseInventoryLog::ACTOR_ADMIN, $adminId, recovery: true);
                return ['outcome' => 'interrupted', 'round_no' => (int) $orphan->round_no, 'kit_status' => $fresh->status, 'level_purpose' => (int) $fresh->purpose_id];
            }
            return ['outcome' => 'interrupted', 'round_no' => (int) $orphan->round_no, 'kit_status' => $fresh?->status ?? $kit->status, 'level_purpose' => null];
        });
        if ($committed !== null && $committed['level_purpose'] !== null) {
            $this->inventory->refreshLevel($committed['level_purpose']);
        }
        if ($committed !== null) {
            unset($committed['level_purpose']);
            return $committed;
        }
        return ['outcome' => 'interrupted', 'round_no' => (int) $orphan->round_no, 'kit_status' => $kit->fresh()->status];
    }

    /**
     * Consecutive persisted PASSes at the tail of the episode's round
     * history. This — and only this — is the promotion truth
     * (ENT-R1-R1 M-4): any FAIL or non-PASS breaks the streak.
     * DEFERRED attempts are the single exception (ENT-PROBE-01): the
     * probe never ran, so the attempt is invisible to the streak —
     * it neither counts as a pass nor breaks one.
     */
    private function consecutivePassStreak(int $kitId, string $episodeId): int
    {
        $outcomes = EnterpriseRecoveryAttempt::where('kit_id', $kitId)
            ->where('episode_id', $episodeId)
            ->orderByDesc('round_no')
            ->pluck('outcome');
        $streak = 0;
        foreach ($outcomes as $outcome) {
            if ($outcome === EnterpriseRecoveryAttempt::OUTCOME_DEFERRED) {
                continue;
            }
            if ($outcome !== EnterpriseRecoveryAttempt::OUTCOME_PASS) {
                break;
            }
            $streak++;
        }
        return $streak;
    }
}

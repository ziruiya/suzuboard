<?php

namespace App\Services\Shard;

use App\Models\Server;
use App\Models\ServerShard;
use App\Models\ShardMove;
use App\Models\User;
use App\Services\ServerService;
use Illuminate\Support\Facades\DB;

/**
 * Shard B5: the move EXECUTOR (design 7.1 four states, 7.2
 * convergence criteria; contract B5 / C02 / C20 / C26, INV-13).
 *
 * B4 delivered initiation (prepared rows) behind the move switch.
 * This class advances those rows:
 *
 *   prepared --commit()--> committed --verifyConvergence()--> converged
 *   prepared --fail()----> failed   (attribution untouched, the
 *                                    prepared capacity pre-occupation
 *                                    stops counting immediately)
 *   committed --fail()---> failed   (explicit disposition: roll the
 *                                    attribution back to the origin
 *                                    group, or leave it at the target
 *                                    pending manual disposition -
 *                                    never an implicit choice)
 *   committed --evaluateTimeouts()--> failed (convergence deadline:
 *                                    2 refresh cycles after commit
 *                                    without meeting 7.2; attribution
 *                                    is NOT auto-rolled-back, C20)
 *
 * Switch semantics (contract 5 item 4 / C26): the move switch gates
 * NEW initiations and the advancing of prepared moves (commit).
 * Convergence verification, failure disposition and timeout
 * evaluation are state verification / safe recovery / necessary
 * closing and are NOT gated by the switch - closing the entry must
 * never strand an in-flight move.
 *
 * The attribution write itself only ever happens through
 * ShardAttributionService::switchFormalAttribution (INV-10 single
 * write point, audit reason=admin_move). This class owns the process
 * record (v2_shard_move) and nothing else.
 */
final class ShardMoveExecutor
{
    /** One client refresh cycle: profile-update-interval = 1h (design 7.2). */
    public const REFRESH_INTERVAL = 3600;

    /** Convergence deadline after commit: 2 refresh cycles (C20). */
    public const CONVERGENCE_DEADLINE = 7200;

    public function __construct(
        private ShardAttributionService $attribution,
        private ShardPhaseService $phase,
    ) {
    }

    /**
     * prepared -> committed: switch the attribution in the
     * coordination lock (via the attribution service) and stamp the
     * process record. Idempotent: an already-committed move returns
     * as-is, and a prepared move whose attribution already sits at
     * the target (the state write was lost after a successful
     * switch, or an admin repair landed the user there) is simply
     * stamped committed - the process record converges to the DB
     * truth instead of double-switching.
     *
     * A target that stopped serving or lost its capacity gate since
     * preparation FAILS the move (failure_reason records the refusal)
     * and leaves the attribution untouched.
     */
    public function commit(int $moveId, string $actor): ShardMove
    {
        // R2-P2-069 / F-P-31-10: the WHOLE commit — state pre-check,
        // attribution switch and the committed stamp — runs inside ONE
        // transaction that first takes the move row lock. Two
        // concurrent commits of the same prepared move can no longer
        // both pass the pre-check and double-switch the attribution
        // (duplicate reason=admin_move audit rows); the second commit
        // blocks on the row lock, then sees state=committed and
        // returns idempotently. The attribution service joins this
        // transaction (its own DB::transaction nests), so a failure
        // after the switch rolls the switch back with the stamp.
        try {
            return DB::transaction(function () use ($moveId, $actor) {
                $move = ShardMove::query()->where('id', $moveId)->lockForUpdate()->first();
                if (!$move) {
                    // F-P-31-12 (merged form): the row vanished before
                    // the commit lock was taken — fail with the typed
                    // exception callers dispatch on (ShardController
                    // maps ShardException to 422+reason), not a bare
                    // ModelNotFoundException.
                    throw new ShardException('move_vanished', "move {$moveId} was deleted during commit");
                }
                if ($move->state === ShardMove::STATE_COMMITTED) {
                    return $move;
                }
                if ($move->state !== ShardMove::STATE_PREPARED) {
                    throw new ShardException('move_not_committable',
                        "move {$moveId} is {$move->state}, not prepared");
                }
                if (!$this->phase->moveEnabled()) {
                    throw new ShardException('move_disabled',
                        'shard_move_enabled=0: prepared moves do not advance while the switch is off (contract 5.4)');
                }

                $user = User::findOrFail((int) $move->user_id);
                $alreadyThere = (int) $user->shard_kind === ShardAttributionService::KIND_FORMAL
                    && (int) $user->shard_id === (int) $move->to_shard_id;
                if (!$alreadyThere) {
                    try {
                        $this->attribution->switchFormalAttribution(
                            $user,
                            (int) $move->to_shard_id,
                            $actor,
                            [ServerShard::STATUS_SERVING],
                            true
                        );
                    } catch (ShardException $e) {
                        // markFailed takes the move row lock in its own
                        // transaction; it must run AFTER this transaction
                        // releases the lock, so signal it via a marker.
                        throw new CommitRefusedException($e);
                    }
                }

                $move->state = ShardMove::STATE_COMMITTED;
                $move->committed_at = time();
                $move->save();
                return $move;
            });
        } catch (CommitRefusedException $refused) {
            $move = ShardMove::findOrFail($moveId);
            return $this->markFailed($move,
                'commit_refused: ' . $refused->shard->reason . ' - ' . $refused->shard->getMessage());
        }
    }

    /**
     * Evaluate the 7.2 convergence criteria for a committed move:
     *  1. DB attribution == target group (formal kind);
     *  2. a real subscription pull for the user returns exactly the
     *     target group's authorised set (non-empty, every pulled
     *     server attributed to the target group) - only evaluable
     *     while the boundary switch is on, because with it off the
     *     pull is the legacy cross-group set by design;
     *  3. a re-pull at least one refresh cycle after the first
     *     matching pull still returns the identical set (recorded in
     *     verify_first_at / verify_set_hash by the first pass).
     *
     * Not gated by the move switch (contract 5.4: state verification
     * continues). Returns the move plus the per-criterion detail.
     *
     * @return array{move: ShardMove, converged: bool, checks: array<string, mixed>}
     */
    public function verifyConvergence(int $moveId, ?int $now = null): array
    {
        $now ??= time();
        $move = ShardMove::findOrFail($moveId);
        if ($move->state === ShardMove::STATE_CONVERGED) {
            return ['move' => $move, 'converged' => true, 'checks' => ['state' => 'already_converged']];
        }
        if ($move->state !== ShardMove::STATE_COMMITTED) {
            throw new ShardException('move_not_committed',
                "move {$moveId} is {$move->state}, not committed");
        }

        $user = User::findOrFail((int) $move->user_id);
        $checks = [];

        $checks['db_attribution'] = (int) $user->shard_kind === ShardAttributionService::KIND_FORMAL
            && (int) $user->shard_id === (int) $move->to_shard_id;

        $pullIds = null;
        if (!$this->phase->boundaryEnabled()) {
            $checks['pull'] = 'not_evaluable_boundary_off';
        } else {
            try {
                $pullIds = array_map(
                    fn ($s) => (int) $s['id'],
                    ServerService::getAvailableServers($user)
                );
                sort($pullIds);
                if ($pullIds === []) {
                    $checks['pull'] = 'empty_set';
                } else {
                    $owners = Server::query()->whereIn('id', $pullIds)
                        ->pluck('shard_id', 'id');
                    $foreign = [];
                    foreach ($pullIds as $sid) {
                        if ((int) ($owners[$sid] ?? 0) !== (int) $move->to_shard_id) {
                            $foreign[] = $sid;
                        }
                    }
                    $checks['pull'] = $foreign === [] ? 'target_set' : 'foreign_servers';
                    $checks['pull_foreign_ids'] = $foreign;
                }
            } catch (\Throwable $e) {
                $checks['pull'] = 'error: ' . get_class($e);
            }
        }
        $pullOk = ($checks['pull'] ?? null) === 'target_set' && $pullIds !== null;

        $converged = false;
        if ($checks['db_attribution'] && $pullOk) {
            $hash = hash('sha256', implode(',', $pullIds));
            // F-P-31-11: the verify bookkeeping writes run under a
            // row lock in a transaction, re-reading the row, so
            // concurrent verifies cannot overwrite each other's
            // first-match stamp or race a timeout fail().
            [$move, $converged, $cycle] = DB::transaction(function () use ($move, $hash, $now) {
                $locked = ShardMove::query()->where('id', $move->id)->lockForUpdate()->first();
                if ($locked === null) {
                    throw new ShardException('move_vanished', "move {$move->id} was deleted during verify");
                }
                if ($locked->state === ShardMove::STATE_CONVERGED) {
                    return [$locked, true, 'elapsed_and_stable'];
                }
                if ($locked->state !== ShardMove::STATE_COMMITTED) {
                    return [$locked, false, 'state_changed'];
                }
                if ($locked->verify_first_at === null || $locked->verify_set_hash !== $hash) {
                    $locked->verify_first_at = $now;
                    $locked->verify_set_hash = $hash;
                    $locked->save();
                    return [$locked, false, 'first_match_recorded'];
                }
                if ($now - (int) $locked->verify_first_at >= self::REFRESH_INTERVAL) {
                    $locked->state = ShardMove::STATE_CONVERGED;
                    $locked->converged_at = $now;
                    $locked->save();
                    return [$locked, true, 'elapsed_and_stable'];
                }
                return [$locked, false, 'waiting'];
            });
            $checks['refresh_cycle'] = $cycle;
        }

        return ['move' => $move, 'converged' => $converged, 'checks' => $checks];
    }

    /**
     * Fail a move with an explicit disposition (contract 5.4 safe
     * recovery; not gated by the move switch).
     *
     * prepared: attribution was never touched; failing releases the
     * capacity pre-occupation (occupancy counts prepared rows only).
     *
     * committed: the caller MUST choose. $rollbackAttribution = true
     * switches the user back to the origin group through the
     * attribution service (origin must be serving or exit-only; the
     * capacity gate is not enforced on a recovery return, the basis
     * is recorded in failure_reason). false leaves the attribution
     * at the target and records that a manual disposition is owed.
     * Either way the end state and its basis are on the record
     * (INV-13).
     */
    public function fail(int $moveId, string $reason, string $actor, bool $rollbackAttribution = false): ShardMove
    {
        $move = ShardMove::findOrFail($moveId);
        if ($move->state === ShardMove::STATE_PREPARED) {
            return $this->markFailed($move,
                $reason . ' (prepared: attribution untouched, pre-occupation released)');
        }
        if ($move->state !== ShardMove::STATE_COMMITTED) {
            throw new ShardException('move_not_failable',
                "move {$moveId} is {$move->state}; only prepared/committed moves can fail");
        }
        if ($rollbackAttribution) {
            // F-P-31-13: rollback + failure record in ONE outer
            // transaction (nested service transactions join it on
            // the same connection), so the attribution can no
            // longer be rolled back while the move record stays
            // un-failed.
            return DB::transaction(function () use ($move, $reason, $actor) {
                $user = User::findOrFail((int) $move->user_id);
                $this->attribution->switchFormalAttribution(
                    $user,
                    (int) $move->from_shard_id,
                    $actor,
                    [ServerShard::STATUS_SERVING, ServerShard::STATUS_EXIT_ONLY],
                    false
                );
                return $this->markFailed($move,
                    $reason . ' (committed: attribution rolled back to origin shard '
                    . (int) $move->from_shard_id . ')');
            });
        }
        return $this->markFailed($move,
            $reason . ' (committed: attribution remains at target shard '
            . (int) $move->to_shard_id . ' pending manual disposition; actor: ' . $actor . ')');
    }

    /**
     * Convergence deadline sweep (C20 / INV-13): committed moves
     * that have not met the 7.2 criteria within 2 refresh cycles of
     * their commit are turned into failed evaluations for manual
     * intervention. The timeout is an evaluation trigger, NOT an
     * automatic rollback order: the attribution stays where it is,
     * and any return is a fresh 7 move after re-confirming the
     * origin group. A move whose recorded first verification is old
     * enough gets one last verification pass first - if it actually
     * converges, it converges.
     *
     * @return int[] evaluated move ids
     */
    public function evaluateTimeouts(?int $now = null, string $actor = 'system'): array
    {
        $now ??= time();
        $stale = ShardMove::query()
            ->where('state', ShardMove::STATE_COMMITTED)
            ->where('committed_at', '<=', $now - self::CONVERGENCE_DEADLINE)
            ->orderBy('id')
            ->pluck('id')->all();
        $evaluated = [];
        foreach ($stale as $id) {
            // F-P-31-14: one bad move must not abort the whole
            // sweep — isolate per move, keep the evaluated list
            // for the moves that did complete, log the failure.
            try {
                $move = ShardMove::find((int) $id);
                if ($move && $move->verify_first_at !== null
                    && $now - (int) $move->verify_first_at >= self::REFRESH_INTERVAL) {
                    $result = $this->verifyConvergence((int) $id, $now);
                    if ($result['converged']) {
                        $evaluated[] = (int) $id;
                        continue;
                    }
                }
                $this->fail((int) $id, 'convergence_timeout', $actor, false);
                $evaluated[] = (int) $id;
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('shard move timeout evaluation failed', [
                    'move_id' => (int) $id, 'error' => $e->getMessage(),
                ]);
            }
        }
        return $evaluated;
    }

    private function markFailed(ShardMove $move, string $reason): ShardMove
    {
        return DB::transaction(function () use ($move, $reason) {
            $locked = ShardMove::query()->where('id', $move->id)->lockForUpdate()->first();
            if ($locked === null) {
                throw new ShardException('move_vanished', "move {$move->id} was deleted during fail");
            }
            $locked->state = ShardMove::STATE_FAILED;
            $locked->failure_reason = $reason;
            $locked->save();
            return $locked;
        });
    }
}

/** Internal control-flow marker for ShardMoveExecutor::commit (F-P-31-10). */
final class CommitRefusedException extends \RuntimeException
{
    public function __construct(public readonly ShardException $shard)
    {
        parent::__construct($shard->getMessage());
    }
}

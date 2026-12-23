<?php

namespace App\Services\Shard;

use App\Models\ServerShard;
use App\Models\ShardMove;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Shard B4 (design §7 / §8.4): move INITIATION only.
 *
 * The B4 batch delivers the definition of the move switch
 * (migration 2026_12_18_000007, initial value 0), the gate on the
 * initiation entry points, and the creation of the prepared move
 * row. The executor that advances prepared moves through
 * user-confirm / approve / execute / converge is B5 scope, and B4
 * ships no path that flips the switch — with the switch at its
 * factory 0, initiation is refused and the entry points render
 * closed. That is the intended state until B5 lands the executor:
 * an operator must never be able to open initiation into a system
 * that cannot execute.
 *
 * Initiation preconditions (fail-closed, all inside the user-row
 * lock so they cannot race an order open):
 *   - the move switch is on (ShardPhaseService::moveEnabled);
 *   - the user holds a FORMAL attribution (kind=1) — trial and
 *     enterprise attributions are not movable (§7.1: moves are a
 *     formal-subscription concept; the attribution service would
 *     refuse the eventual re-point for other kinds anyway);
 *   - the target shard exists and is SERVING (status=1);
 *   - target != current shard;
 *   - no other in-flight (prepared or committed) move exists for the user
 *     (one in-flight move per user; the lifecycle layer counts the same
 *     states, R2-P2-069 / F-P-31-15).
 *
 * Withdrawal is the inverse admin action for a prepared row:
 * state -> failed with failure_reason recording the withdrawal.
 * A withdrawn move changes no attribution (nothing was executed),
 * so no v2_user_shard_log row is written.
 */
final class ShardMoveService
{
    public function __construct(
        private ShardPhaseService $phase,
    ) {
    }

    public function initiate(int $userId, int $toShardId, string $actor): ShardMove
    {
        if (!$this->phase->moveEnabled()) {
            throw new ShardException('move_disabled', '迁组总开关未开启 (shard_move_enabled=0): 发起入口关闭');
        }

        return DB::transaction(function () use ($userId, $toShardId, $actor) {
            $user = User::query()->lockForUpdate()->findOrFail($userId);

            if ((int) ($user->shard_kind ?? 0) !== ShardAttributionService::KIND_FORMAL
                || empty($user->shard_id)) {
                throw new ShardException('move_source_not_formal', '只有 kind=1 正式归属用户可以发起迁组');
            }
            $fromShardId = (int) $user->shard_id;
            if ($toShardId === $fromShardId) {
                throw new ShardException('move_target_same', '目标组别与当前归属相同');
            }
            $target = ServerShard::findOrFail($toShardId);
            if ((int) $target->status !== ServerShard::STATUS_SERVING) {
                throw new ShardException('move_target_not_serving', '目标组别未在接客状态 (status!=1)');
            }
            // R2-P2-069 / F-P-31-15: the in-flight set is prepared UNION
            // committed (same口径 as ShardLifecycleService) — a committed
            // move is still in flight until it converges or fails, so a
            // second prepared move must be refused while one exists.
            $inFlight = ShardMove::where('user_id', $userId)
                ->whereIn('state', [ShardMove::STATE_PREPARED, ShardMove::STATE_COMMITTED])->exists();
            if ($inFlight) {
                throw new ShardException('move_already_in_flight', '该用户已有在途迁组单');
            }

            $move = new ShardMove();
            $move->user_id = $userId;
            $move->from_shard_id = $fromShardId;
            $move->to_shard_id = $toShardId;
            $move->state = ShardMove::STATE_PREPARED;
            $move->prepared_at = time();
            $move->created_at = time();
            $move->actor = $actor;
            $move->save();
            return $move;
        });
    }

    public function withdraw(int $moveId, string $actor): ShardMove
    {
        return DB::transaction(function () use ($moveId, $actor) {
            $move = ShardMove::query()->lockForUpdate()->findOrFail($moveId);
            if ($move->state !== ShardMove::STATE_PREPARED) {
                throw new ShardException('move_not_withdrawable', '只有 prepared 状态的迁组单可以撤回');
            }
            $move->state = ShardMove::STATE_FAILED;
            $move->failure_reason = 'withdrawn_by_admin (' . $actor . ')';
            $move->save();
            return $move;
        });
    }
}

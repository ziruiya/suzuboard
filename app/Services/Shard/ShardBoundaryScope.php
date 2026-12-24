<?php

namespace App\Services\Shard;

use App\Models\ServerShard;
use App\Models\User;

/**
 * Shard B3: resolves the service-scope constraint that the
 * subscription predicate (design-final-20261218 §1.2/§1.3) applies
 * to one user, while shard_boundary_enabled = 1.
 *
 * Return value:
 *  - null  — no shard constraint for this user: the boundary switch
 *            is off (predicate short-circuited, legacy behaviour), or
 *            the user is on the enterprise identity branch (plan 6/7:
 *            authorisation follows the enterprise rules of §9 and is
 *            NOT derived from shard fields — the exemption basis is
 *            the enterprise identity itself, §1.2), or the account
 *            has no plan / an out-of-model plan (attribution is only
 *            built at first purchase, B2; such accounts keep the
 *            legacy tier-predicate result).
 *  - int   — constrain delivery to servers whose shard_id equals
 *            this shard; the shard exists and its status serves
 *            existing subscribers (§3.5: 1 serving, 2 exit-only).
 *  - false — refuse generation: the account is in an illegal
 *            attribution state (INV-03). Refusal is fail-closed:
 *            it never falls back to "no constraint". The state is
 *            surfaced by the daily shard:inspect classes (A/B/C and
 *            the B3-added F/G) into the traceable inspection surface;
 *            no subscription-path write happens here.
 */
final class ShardBoundaryScope
{
    public static function resolve(User $user, ?ShardPhaseService $phase = null): int|false|null
    {
        $phase ??= app(ShardPhaseService::class);
        if (!$phase->boundaryEnabled()) {
            return null;
        }

        $planId = $user->plan_id === null ? null : (int) $user->plan_id;
        $kind = (int) $user->shard_kind;
        $shardId = $user->shard_id === null ? null : (int) $user->shard_id;

        if ($planId === 6 || $planId === 7) {
            return null; // enterprise identity branch (§1.2 / §9)
        }

        // F-P-30-26: the plan -> required-kind pairing is read from
        // the single canonical map on ShardAttributionService
        // (PLAN_REQUIRED_KIND: plan 3/5 formal, plan 1 administrator
        // self-view as its formal attribution §1.2, plan 4
        // temporary, plan 2 legacy) instead of being re-listed
        // here, so this scope cannot drift from the activation
        // gate, the compare expectation or the backfill classifier
        // when the plan system changes.
        $requiredKind = $planId === null
            ? null
            : (ShardAttributionService::PLAN_REQUIRED_KIND[$planId] ?? null);
        if ($requiredKind !== null) {
            if ($kind !== $requiredKind) {
                return false;
            }
            return self::servable($shardId);
        }

        return null; // plan NULL / other: outside the shard model
    }

    private static function servable(?int $shardId): int|false
    {
        if ($shardId === null) {
            return false;
        }
        $status = ServerShard::query()->where('id', $shardId)->value('status');
        if ($status === null) {
            return false; // points at a shard row that does not exist
        }
        $status = (int) $status;
        if ($status === ServerShard::STATUS_SERVING || $status === ServerShard::STATUS_EXIT_ONLY) {
            return $shardId;
        }
        // 0 preparing (no stock may exist) / 3 disabled (stock must
        // have been cleared; residue is an anomaly, §3.5 + §4.3).
        return false;
    }
}

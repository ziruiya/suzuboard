<?php

namespace App\Services\Shard;

use App\Models\ServerShard;

/**
 * Shard B3 three-way comparison, third side (contract §3 B3 / C16):
 * the design-sanctioned disposition for one user, derived ONLY from
 * design-final-20261218 §1.2 / §3.5 / §5.1 (incl. 修-1) and the user's
 * recorded identity/attribution fields — never from the predicate
 * under test (ServerService::getAvailableServers is NOT called here).
 *
 * The comparison's acceptance rule is "unexpected differences = 0":
 * a difference between the frozen pre-change baseline and the new
 * predicate result is expected only when this classifier names a
 * design basis for it. In the single-serving-shard stock data every
 * stock user classifies as "serve baseline unchanged", so any actual
 * difference in the replica run is unexpected by construction; the
 * classifier still has to say so per user instead of assuming it.
 *
 * Dispositions:
 *  - SERVE_BASELINE: new predicate must return exactly the baseline set.
 *  - REJECT:         new predicate must return the empty set (fail-closed
 *                    illegal attribution state, INV-03); a non-empty
 *                    baseline makes this an expected difference.
 */
final class ShardCompareExpectation
{
    public const SERVE_BASELINE = 'serve_baseline';
    public const REJECT = 'reject';

    /**
     * @param  array<int,int> $shardStatuses  shard id => status (ServerShard)
     * @param  int[] $enterpriseGroupIds  enterprise (stock/exclusive) group
     *                                    ids from the structured sources
     *                                    (ShardEnterpriseGuard::enterpriseGroupIds);
     *                                    F-P-30-30: form 1 is decided by
     *                                    membership in this set, never by
     *                                    the group id's numeric range.
     * @return array{disposition: string, basis: string}
     */
    public static function classify(
        ?int $planId,
        ?int $groupId,
        ?int $shardId,
        int $shardKind,
        array $shardStatuses,
        array $enterpriseGroupIds = []
    ): array {
        // 修-1 special forms first: they are classified explicitly and
        // keep their current behaviour (zero-difference rule, C16).
        // Form 1: group is an enterprise STOCK group while the plan is
        // not an enterprise plan (a plan-NULL account whose group is a
        // stock/exclusive group).
        // Form 2: group_id empty (a plan-NULL account with no group).
        // Both are plan-NULL accounts: outside the shard authorisation
        // model until their first purchase builds an attribution (B1
        // chief ruling item 1 / B2 first-purchase path).
        // (F-P-30-31: the production user ids of the original stock
        // objects were removed from this comment — they are
        // deployment-specific account data, not classification logic.
        // F-P-30-30: form 1 is NOT inferred from the group id range.
        // A group id >= 3 says nothing about whether the group is an
        // enterprise stock group — any newly created ordinary group
        // would be misclassified. The caller-supplied enterprise
        // group set decides, exactly as in
        // ShardBackfillClassifier::isEnterpriseGroupNonEnterprisePlan.)
        if ($planId === null
            && ShardBackfillClassifier::isEnterpriseGroupNonEnterprisePlan($planId, $groupId, $enterpriseGroupIds)) {
            return self::serve('修-1 form 1 (enterprise group, non-enterprise plan, plan NULL): classified, behaviour unchanged');
        }
        if ($planId === null && ($groupId === null || $groupId === 0)) {
            return self::serve('修-1 form 2 (empty group, plan NULL): classified under §1.2 empty-group fail-closed stock handling, behaviour unchanged');
        }

        if ($planId === 6 || $planId === 7) {
            return self::serve('§1.2 enterprise identity branch: enterprise authorisation rules (§9), shard fields not involved');
        }

        if ($planId === 1) {
            // Administrator self-view follows its formal attribution (§1.2).
            if ($shardKind !== ShardAttributionService::PLAN_REQUIRED_KIND[1]) {
                return self::reject('INV-03: administrator without a formal attribution is an illegal state');
            }
            return self::attributed($shardId, $shardKind, $shardStatuses, '§1.2 plan 1 administrator = formal attribution view');
        }

        if ($planId === 3 || $planId === 5) {
            if ($shardKind === ShardAttributionService::PLAN_REQUIRED_KIND[3]) {
                return self::attributed($shardId, $shardKind, $shardStatuses, '§1.2 plan 3/5 + kind=1 formal attribution');
            }
            if ($shardKind === ShardBackfillClassifier::KIND_UNASSIGNED || $shardId === null) {
                return self::reject('§1.2 plan 3/5 + kind=0 / shard NULL = anomaly state: refuse generation (INV-03), never a NULL exemption');
            }
            return self::reject('INV-03: temporary/legacy kind combined with a paid plan is an illegal combination');
        }

        if ($planId === 4) {
            if ($shardKind === ShardAttributionService::PLAN_REQUIRED_KIND[4] && $shardId !== null) {
                return self::attributed($shardId, $shardKind, $shardStatuses, '§1.2 plan 4 trial + kind=2 temporary attribution');
            }
            return self::reject('INV-03: trial plan without a temporary attribution is an illegal state');
        }

        if ($planId === 2) {
            if ($shardKind === ShardAttributionService::PLAN_REQUIRED_KIND[2]) {
                return self::attributed($shardId, $shardKind, $shardStatuses, '§1.2 plan 2 legacy + kind=3 (zero stock, defensive path per 修-1)');
            }
            return self::reject('INV-03: legacy plan without legacy attribution is an illegal state');
        }

        // Any other plan value: no shard branch is defined; the account
        // is outside the shard authorisation model (attribution is only
        // built at first purchase, B2) and keeps current behaviour.
        return self::serve('no shard branch defined for this plan: outside the shard authorisation model, behaviour unchanged');
    }

    /**
     * @param  array<int,int> $shardStatuses
     * @return array{disposition: string, basis: string}
     */
    private static function attributed(?int $shardId, int $shardKind, array $shardStatuses, string $basis): array
    {
        if ($shardId === null) {
            return self::reject($basis . '; but shard_id is NULL -> INV-03 refuse');
        }
        if (!array_key_exists($shardId, $shardStatuses)) {
            return self::reject($basis . '; but the shard row does not exist -> INV-03 refuse');
        }
        $status = $shardStatuses[$shardId];
        if ($status === ServerShard::STATUS_SERVING || $status === ServerShard::STATUS_EXIT_ONLY) {
            // §3.5: status 1 serves stock; status 2 (exit-only) keeps
            // serving existing subscribers. In the single-shard stock
            // data the attributed shard holds exactly the baseline
            // nodes, so the expected set is the baseline set.
            return self::serve($basis . '; shard status ' . $status . ' serves existing subscribers (§3.5)');
        }
        // status 0 (preparing: no stock may exist) / 3 (disabled: stock
        // must have been cleared; any residue is an anomaly, §3.5/§4.3).
        return self::reject($basis . '; but shard status ' . $status . ' does not serve (§3.5) -> refuse');
    }

    /** @return array{disposition: string, basis: string} */
    private static function serve(string $basis): array
    {
        return ['disposition' => self::SERVE_BASELINE, 'basis' => $basis];
    }

    /** @return array{disposition: string, basis: string} */
    private static function reject(string $basis): array
    {
        return ['disposition' => self::REJECT, 'basis' => $basis];
    }
}

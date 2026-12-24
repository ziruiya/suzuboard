<?php

namespace App\Services\Pool;

use App\Models\PoolCohort;
use App\Models\PoolLabel;
use App\Models\PoolParentDomain;

/**
 * Registry-side issuance check — the read contract S4 will use when
 * Helper::getSubscribeUrl() switches from Arr::random over the
 * subscribe_url list to per-cohort registry rendering.
 *
 * A name is issuable iff its label row is ACTIVE, belongs to the
 * requesting cohort, and its parent domain is enabled AND in the
 * IN_USE role (S4 chief-review filing F3: the parent-domain condition
 * is aligned across this guard, SubscribeHostValidator and the nginx
 * map export — a HOT_SPARE / COLD_SPARE parent never issues, even if
 * one of its labels is somehow ACTIVE). QUARANTINED /
 * RESERVE / RETIRED names are never issuable: the quarantine flip in
 * RetirementService is therefore the issuance block itself, which is
 * what makes the verdict's <= 5 min / <= 15 min SLA achievable.
 * Callers must not cache a positive answer beyond 60s (verdict TTL).
 */
final class PoolIssuanceGuard
{
    public const MAX_CACHE_TTL_SECONDS = 60;

    public function isIssuable(string $fqdn, ?int $cohortId = null): bool
    {
        $query = PoolLabel::query()
            ->where('fqdn', $fqdn)
            ->where('state', PoolLabel::STATE_ACTIVE)
            ->whereHas('parentDomain', fn ($q) => $q->where('enabled', true)->where('role', PoolParentDomain::ROLE_IN_USE));
        if ($cohortId !== null) {
            $query->where('cohort_id', $cohortId);
        }
        return $query->exists();
    }

    /**
     * The cohort's issuable names in slot order (PRIMARY first).
     * Distribution surfaces show exactly one name — the PRIMARY —
     * and never the whole list (verdict: no full-pool exposure).
     *
     * @return list<string> fqdns
     */
    public function issuableNamesForCohort(PoolCohort $cohort): array
    {
        return $cohort->activeLabels()
            ->whereHas('parentDomain', fn ($q) => $q->where('enabled', true)->where('role', PoolParentDomain::ROLE_IN_USE))
            ->orderByRaw("CASE slot_role WHEN 'PRIMARY' THEN 0 WHEN 'BACKUP1' THEN 1 ELSE 2 END")
            ->pluck('fqdn')
            ->all();
    }

    /**
     * The cohort's issuable labels as structured entries (fqdn +
     * slot_role + state), PRIMARY first — the APK remote-list shape
     * (S6). Same guard conditions as issuableNamesForCohort(): ACTIVE
     * state (so QUARANTINED / RESERVE / RETIRED never pass), an
     * enabled parent domain, AND the parent domain in the IN_USE
     * role (F-P-28-08: the role condition was already enforced in
     * code but missing from this docblock).
     *
     * @return list<array{fqdn: string, slot_role: ?string, state: string}>
     */
    public function issuableLabelsForCohort(PoolCohort $cohort): array
    {
        return $cohort->activeLabels()
            ->whereHas('parentDomain', fn ($q) => $q->where('enabled', true)->where('role', PoolParentDomain::ROLE_IN_USE))
            ->orderByRaw("CASE slot_role WHEN 'PRIMARY' THEN 0 WHEN 'BACKUP1' THEN 1 ELSE 2 END")
            ->get(['fqdn', 'slot_role', 'state'])
            ->map(fn (PoolLabel $label) => [
                'fqdn' => $label->fqdn,
                'slot_role' => $label->slot_role,
                'state' => $label->state,
            ])
            ->all();
    }

    public function primaryNameForCohort(PoolCohort $cohort): ?string
    {
        $names = $this->issuableNamesForCohort($cohort);
        return $names[0] ?? null;
    }
}

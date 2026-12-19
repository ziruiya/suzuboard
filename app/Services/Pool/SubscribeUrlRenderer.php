<?php

namespace App\Services\Pool;

use App\Models\PoolCohort;
use App\Models\PoolCohortMember;
use Illuminate\Support\Facades\Cache;

/**
 * S4 (council3 verdict 2026-12-19 section 2.2, "panel wiring"):
 * renders the subscribe base URL for a user from the pool registry.
 *
 * Rules frozen by the verdict:
 *  - the name shown to a user is their cohort's PRIMARY ACTIVE label
 *    (distribution surfaces show exactly one name, never the pool);
 *  - the registry is consulted in (near) real time: any cached answer
 *    lives at most PoolIssuanceGuard::MAX_CACHE_TTL_SECONDS (60s), so
 *    a label flipped to QUARANTINED disappears from newly rendered
 *    links within that bound;
 *  - explicit fallback contract: when the user has no cohort, the
 *    cohort has no issuable name, or the registry is unavailable
 *    (tables missing / DB error), render() returns null and the caller
 *    MUST fall back to the legacy subscribe_url behaviour. This class
 *    never throws into the subscribe path.
 */
final class SubscribeUrlRenderer
{
    public function __construct(private PoolIssuanceGuard $guard = new PoolIssuanceGuard())
    {
    }

    public function cacheTtlSeconds(): int
    {
        $ttl = (int) config('pool.subscribe.cache_ttl_seconds', PoolIssuanceGuard::MAX_CACHE_TTL_SECONDS);
        return max(1, min($ttl, PoolIssuanceGuard::MAX_CACHE_TTL_SECONDS));
    }

    public function cohortForUser(int $userId): ?PoolCohort
    {
        $member = PoolCohortMember::query()
            ->where('user_id', $userId)
            ->whereNull('left_at')
            ->orderByDesc('id')
            ->first();
        if (!$member) {
            return null;
        }
        $cohort = $member->cohort;
        if (!$cohort || $cohort->status !== PoolCohort::STATUS_ACTIVE) {
            return null;
        }
        return $cohort;
    }

    /**
     * Primary issuable fqdn for the user's cohort, or null when the
     * caller must use the legacy fallback. Cached per cohort for at
     * most cacheTtlSeconds(); negative answers are cached for the
     * same bound so a hot subscribe path does not hammer the registry,
     * and a cohort gaining a name propagates within the same bound.
     */
    public function primaryFqdnForUser(int $userId): ?string
    {
        try {
            $cohort = $this->cohortForUser($userId);
            if (!$cohort) {
                return null;
            }
            $key = 'pool.subscribe.primary.' . $cohort->id;
            $fqdn = Cache::remember($key, $this->cacheTtlSeconds(), function () use ($cohort) {
                return $this->guard->primaryNameForCohort($cohort) ?? '';
            });
            return $fqdn !== '' ? $fqdn : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Drop a cohort's cached primary (called on label state flips). */
    public function forgetCohort(int $cohortId): void
    {
        Cache::forget('pool.subscribe.primary.' . $cohortId);
    }

    /**
     * Full base URL ("https://<fqdn>") for the user, or null for the
     * legacy fallback. Scheme comes from config pool.subscribe.scheme.
     */
    public function baseUrlForUser(int $userId): ?string
    {
        $fqdn = $this->primaryFqdnForUser($userId);
        if ($fqdn === null) {
            return null;
        }
        $scheme = (string) config('pool.subscribe.scheme', 'https');
        return $scheme . '://' . $fqdn;
    }
}

<?php

namespace App\Services\Pool;

/**
 * Domain-pool frozen parameters.
 *
 * Source of truth: council3 verdict 2026-12-19, section 2.2 parameter
 * table + retirement chain + replenishment section, and section 5 (S2).
 * Every value here is a verdict value; changing one requires a new
 * verdict, not a code review comment. Do not "tune" these.
 */
final class PoolParams
{
    // Parent domains (phase 1): 3 in use + 2 hot spare + 2 cold spare,
    // spread over >= 2 TLDs, >= 2 registrars, >= 2 DNS hosts.
    // Phase 2 expands in-use domains to 6.
    public const DOMAINS_IN_USE = 3;
    public const DOMAINS_HOT_SPARE = 2;
    public const DOMAINS_COLD_SPARE = 2;
    public const DOMAINS_IN_USE_PHASE2 = 6;
    public const DOMAIN_MIN_TLDS = 2;
    public const DOMAIN_MIN_REGISTRARS = 2;
    public const DOMAIN_MIN_DNS_PROVIDERS = 2;
    /** Hard cap: one parent domain carries at most 40% of users. */
    public const DOMAIN_USER_SHARE_CAP = 0.40;

    // Label spec: 12 chars, base32 alphabet a-z + 2-7 (~60 bit entropy),
    // no semantics, no serial numbers, no relatable substrings.
    public const LABEL_LENGTH = 12;
    public const LABEL_ALPHABET = 'abcdefghijklmnopqrstuvwxyz234567';

    // Cohort: 12-15 users; 3 labels per cohort on 3 distinct parent
    // domains (1 primary + 2 backup).
    public const COHORT_MIN_MEMBERS = 12;
    public const COHORT_MAX_MEMBERS = 15;
    public const LABELS_PER_COHORT = 3;

    // Reserve water levels: per domain >= 18 minted labels or >= 30% of
    // in-service labels; whole-pool reserve target >= 108.
    public const RESERVE_PER_DOMAIN_MIN = 18;
    public const RESERVE_ACTIVE_RATIO = 0.30;
    public const POOL_RESERVE_TARGET = 108;

    // Replenishment triggers: a domain's reserve < 6 labels, or < 20% of
    // its in-service labels, triggers auto-minting back to target.
    // At most one mint batch per parent domain runs at a time.
    public const REPLENISH_TRIGGER_ABS = 6;
    public const REPLENISH_TRIGGER_RATIO = 0.20;

    // Retirement chain: sentinel confirmation in 2 consecutive rounds
    // flips the label to QUARANTINED and removes it from issuance.
    // Targets: confirmation -> new issuance rejects the name <= 5 min,
    // confirmation -> removed from distribution lists <= 15 min.
    public const SENTINEL_CONFIRM_ROUNDS = 2;
    public const SLA_ISSUANCE_REJECT_MINUTES = 5;
    public const SLA_LIST_REMOVAL_MINUTES = 15;
    /** Quarantined labels are reviewed after 72h; a revived label is
     *  demoted to RESERVE, never straight back to ACTIVE. */
    public const QUARANTINE_REVIEW_HOURS = 72;

    // Circuit breakers: any one trips -> automatic retirement freezes
    // and pending retirements go to manual handling.
    /** Same domain: >= 3 retirements within 24h. */
    public const BREAKER_DOMAIN_RETIRE_24H = 3;
    /** Within 1h: > 30% of in-service names dead across >= 2 domains. */
    public const BREAKER_CROSS_WINDOW_MINUTES = 60;
    public const BREAKER_CROSS_DEAD_RATIO = 0.30;
    public const BREAKER_CROSS_MIN_DOMAINS = 2;
    /** Same domain: >= 2 anomalous names within 10 minutes. */
    public const BREAKER_DOMAIN_ANOMALY_WINDOW_MINUTES = 10;
    public const BREAKER_DOMAIN_ANOMALY_COUNT = 2;

    // Service life: rotation is event-driven (confirmed pollution /
    // leak flag / max service age). Max service 30 days with +/- 5 days
    // jitter; minimum service 72h (except confirmed-pollution removal).
    public const ROTATION_MAX_DAYS = 30;
    public const ROTATION_JITTER_DAYS = 5;
    public const MIN_SERVICE_HOURS = 72;

    /** Hot-spare domain stock <= 1 raises a manual domain-purchase
     *  work order. */
    public const HOT_SPARE_STOCK_ALERT = 1;

    /**
     * Per-domain reserve target: ADJUDICATED CONTRACT (F-P-28-09,
     * wave-7 track-3 verdict, option (b)). The target is the stricter
     * of the two floors — max(18, ceil(30% of in-service)) — so both
     * floors always hold simultaneously. The receipt wording
     * "whichever is reached first" (the min reading) is superseded:
     * under min, reserveTarget(0) would be 0 and reserveTarget(48)
     * would be 15, abolishing the per-domain minimum reserve the
     * absolute floor exists to guarantee. The pinned unit contract
     * (reserveTarget(0)=18, (48)=18, (100)=30) states this contract
     * and is unchanged.
     */
    public static function reserveTarget(int $inServiceCount): int
    {
        return max(self::RESERVE_PER_DOMAIN_MIN, (int) ceil(self::RESERVE_ACTIVE_RATIO * $inServiceCount));
    }

    /** Replenishment trigger: reserve < 6 or reserve < 20% of in-service. */
    public static function replenishmentTriggered(int $reserveCount, int $inServiceCount): bool
    {
        return $reserveCount < self::REPLENISH_TRIGGER_ABS
            || $reserveCount < (int) ceil(self::REPLENISH_TRIGGER_RATIO * $inServiceCount);
    }
}

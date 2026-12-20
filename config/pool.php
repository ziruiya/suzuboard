<?php

use App\Services\Pool\PoolParams;

/**
 * Domain-pool registry configuration. All numeric values mirror the
 * frozen verdict parameters in App\Services\Pool\PoolParams
 * (council3 verdict 2026-12-19 section 2.2). PoolParams is the single
 * source the services read; this file exists so deployment tooling can
 * inspect the effective values.
 */
return [
    'domains' => [
        'in_use' => PoolParams::DOMAINS_IN_USE,
        'hot_spare' => PoolParams::DOMAINS_HOT_SPARE,
        'cold_spare' => PoolParams::DOMAINS_COLD_SPARE,
        'user_share_cap' => PoolParams::DOMAIN_USER_SHARE_CAP,
    ],
    'label' => [
        'length' => PoolParams::LABEL_LENGTH,
        'alphabet' => PoolParams::LABEL_ALPHABET,
    ],
    'cohort' => [
        'min_members' => PoolParams::COHORT_MIN_MEMBERS,
        'max_members' => PoolParams::COHORT_MAX_MEMBERS,
        'labels_per_cohort' => PoolParams::LABELS_PER_COHORT,
    ],
    // S4 panel wiring: subscribe render cache + scheme. The TTL is
    // clamped to PoolIssuanceGuard::MAX_CACHE_TTL_SECONDS (60) in
    // SubscribeUrlRenderer regardless of what is configured here.
    'subscribe' => [
        'cache_ttl_seconds' => 60,
        'scheme' => 'https',
        // F7a companion set (FIX2-F2): pre-pool legacy names that must keep
        // their $subscribe_host title stamping. The names themselves are
        // operational data and no longer live in the repository: they are
        // deployment-injected via the POOL_LEGACY_NAMES env var
        // (comma-separated), following the FIX-F1 pattern of keeping only
        // structure in the repo. When the injection is absent the list is
        // empty and pool:export-nginx-map warns explicitly and skips the
        // legacy section; registry labels and subscription serving are
        // unaffected.
        'legacy_names' => array_values(array_filter(array_map('trim', explode(',', (string) env('POOL_LEGACY_NAMES', ''))))),
    ],
    // Sentinel signal source binding (StateJsonSentinelSource): the
    // domain-watch sentinel's persisted state.json. Path only; the file
    // itself is owned and written by the sentinel side, read-only here.
    // No default is baked in: production wiring sets the env var when
    // the sentinel deployment path is fixed (switching-window step).
    // DNS provisioner binding (fail-closed, Filing-13): no default is
    // baked in. Production sets POOL_DNS_PROVIDER=cloudflare; tests
    // and drills opt into the no-op provisioner with 'null'. Any
    // other value makes DnsProvisioner resolution throw.
    'dns' => [
        'provider' => env('POOL_DNS_PROVIDER'),
    ],
    'sentinel' => [
        'state_path' => env('POOL_SENTINEL_STATE_PATH'),
    ],
    'reserve' => [
        'per_domain_min' => PoolParams::RESERVE_PER_DOMAIN_MIN,
        'active_ratio' => PoolParams::RESERVE_ACTIVE_RATIO,
        'pool_target' => PoolParams::POOL_RESERVE_TARGET,
    ],
];

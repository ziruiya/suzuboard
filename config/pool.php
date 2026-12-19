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
        // F7a companion set: pre-pool legacy names that must keep their
        // $subscribe_host title stamping after the generated exact map
        // replaces the hand-maintained 0.subscribe-cd-map.conf whitelist.
        // These are NOT pool registry labels (no cohort, no issuance);
        // pool:export-nginx-map appends them to the generated include
        // under a marked section. Maintain by hand here; remove a name
        // only when S10 retires it. Snapshot of production whitelist
        // 2026-12-19 (23 entries minus the one registry ACTIVE label).
        'legacy_names' => [
            'www.nopei.com',
            'web.nopei.com',
            'proxy.nopei.com',
            'sub.nopei.com',
            's1.nopei.com',
            's2.nopei.com',
            'api.nopei.com',
            'suzu.life',
            'tv.suzu.life',
            'edu.suzu.life',
            'sub.suzu.club',
            'sub.cilipay.com',
            'sub.suzu.party',
            'www.suzu.life',
            's1.suzu.party',
            's2.suzu.party',
            's3.suzu.party',
            's4.suzu.party',
            'web.suzu.party',
            'proxy.suzu.party',
            'www.suzu.party',
            'r8.suzu.club',
        ],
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

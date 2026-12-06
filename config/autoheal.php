<?php

// SB-AUTOHEAL H0 central constants (design v1.2 sections 2.2, 5.2, 8).
// H0 is shadow-only: nothing in this config can enable a real write.
return [
    'shadow_only' => true,
    'dedicated_identity_mode' => env('AUTOHEAL_DEDICATED_IDENTITY', false),

    // Debounce: consecutive rounds required to upgrade / recover.
    'debounce' => [
        'probe_rounds' => 3,
        'leg_rounds' => 3,
        'instance_rounds' => 2,
        'recovery_rounds' => 3,
    ],
    'probe_round_seconds' => 60,          // SUSPECT cadence; normal is 300
    'machine_seen_down_seconds' => 180,   // backend confirm via heartbeat age
    'leg_fail_rounds' => 3,
    'stability_window_seconds' => [
        'PATH' => 1800,
        'BACKEND' => 300,
    ],
    // Evidence validity: observations older than this never judge (V15).
    'evidence_ttl_seconds' => 600,
    'clock_skew_degrade_ms' => 5000,      // >5s: evidence downgraded (SB-LOG v2)
    'clock_skew_healthy_ms' => 2000,

    // Probe self-health: stale beyond N cycles freezes PATH auto-judgement.
    'probe_stale_cycles' => 3,

    // Patrol account (M-04-R3 / V05): the panel v2_user the probes use
    // for handshake checks. Its validity is verified panel-side and
    // independently of any probe evidence; only a POSITIVELY confirmed
    // invalid account (missing / banned / expired) taints handshake
    // evidence. Unset or unverifiable never grants an exemption.
    'patrol_user_id' => 429,

    // Impact (M1) freshness: older than this marks impact UNKNOWN (V10).
    'm1_fresh_seconds' => 900,

    // P-06 scheduling protection.
    'schedule' => [
        'concurrency_cap' => 4,
        'timeout_seconds' => 120,
        'stagger_seconds' => 37,
    ],

    // Retention (U-09 initial): raw 14d / aggregates 90d / audit >=365d.
    'retention' => [
        'observations_days' => 14,
        'evaluations_days' => 90,
        'audit_days' => 365,
    ],

    // Sampling completeness (G2): planned probe runs vs done.
    'sampling_target' => 0.99,

    // Cert registry graded alerts (days left).
    'cert_alert_days' => [30, 14, 7],

    // Subscription domains checked by subscription_reach (5 domains).
    'subscription_domains' => [
        'su1b.suzu.life', 'www.suzu.life', 'sub.suzu.life',
        'sub.cilipay.com', 'study.suzu.life',
    ],

    'ingest_max_body_bytes' => 262144,
];

<?php

// SB-AUTOHEAL H0 central constants (design v1.2 sections 2.2, 5.2, 8).
// H0 is shadow-only: nothing in this config can enable a real write.
return [
    'shadow_only' => true,
    'dedicated_identity_mode' => env('AUTOHEAL_DEDICATED_IDENTITY', false),

    // LOG-0 -> AUTOHEAL evidence bridge (Log0IngestController::bridgeAutoheal).
    // Stopped 2026-12-10 together with the AUTOHEAL shadow (user order):
    // while false, LOG-0 ingest stores its own samples only and writes
    // nothing to autoheal_* tables; LOG-0 itself is unaffected. Re-enable
    // only by setting AUTOHEAL_LOG0_BRIDGE=true.
    'log0_evidence_bridge' => env('AUTOHEAL_LOG0_BRIDGE', false),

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
    // Evidence window size for JudgementEngine::validObservations
    // (F-P-16-24): newest N rows per (object, signal) are examined.
    'evidence_window_limit' => 300,
    // Metering ACK alert threshold in seconds (F-P-16-26).
    'metering_ack_seconds' => 600,
    // Stock-node name marker for ObjectRegistry classification
    // (F-P-16-05): deployment naming convention, not source code.
    'stock_name_marker' => env('AUTOHEAL_STOCK_NAME_MARKER', '[STOCK]'),
    // User-Agent for PanelSignals subscription reachability probes
    // (F-P-16-07): a generic probe identity, configurable per
    // deployment instead of a hard-coded product string.
    'probe_user_agent' => env('AUTOHEAL_PROBE_UA', 'Mozilla/5.0 (compatible; UptimeProbe/1.0)'),
    'clock_skew_degrade_ms' => 5000,      // >5s: evidence downgraded (SB-LOG v2)
    'clock_skew_healthy_ms' => 2000,

    // Probe self-health: stale beyond N cycles freezes PATH auto-judgement.
    'probe_stale_cycles' => 3,

    // Patrol account (M-04-R3 / V05): deployment-injected via
    // AUTOHEAL_PATROL_USER_ID (no roster id is kept in this repository);
    // the panel v2_user the probes use
    // for handshake checks. Its validity is verified panel-side and
    // independently of any probe evidence; only a POSITIVELY confirmed
    // invalid account (missing / banned / expired) taints handshake
    // evidence. Unset or unverifiable never grants an exemption.
    'patrol_user_id' => ($patrolUserId = env('AUTOHEAL_PATROL_USER_ID')) !== null && $patrolUserId !== '' ? (int) $patrolUserId : null,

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

    // Subscription domains checked by subscription_reach.
    // BRC Phase 1 (spec A3-2): this segment is GENERATED from the ops
    // registry hosts[] (active issuance + portal names) by ops:publish;
    // the hand-maintained list that used to live here was replaced by the
    // generated file so the hand-written and generated segments stay
    // physically separate. NOTE: AUTOHEAL itself has been stopped since
    // 2026-12-10; this change is structural only and revives nothing.
    'subscription_domains' => require __DIR__ . '/autoheal_subscription_domains.generated.php',

    // Retired-machine IPs for ObjectRegistry seeding (FIX2-F2):
    // deployment-injected, comma-separated. Empty = no retired seeds.
    'retired_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('AUTOHEAL_RETIRED_IPS', ''))))),

    'ingest_max_body_bytes' => 262144,
];

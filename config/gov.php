<?php

// SB-GOV governance constants. Values are frozen by the SB-GOV design
// ruling (2026-11-28) and the G1 admission verdict (2026-11-30); the
// published terms use the same numbers. Change constants here only.
return [
    // Master switch for the G1 automatic speed-limit enforcement loop.
    // Ships disabled: deploying the code must never enable governance.
    // Enabling requires a separate, explicit operator decision after
    // the terms of service are published and effective.
    'enforcement_enabled' => env('SUZU_GOV_ENFORCEMENT_ENABLED', false),

    // Rolling-window usage threshold in bytes: 20 GiB (20 * 1024^3).
    // Owner ruling 2026-12-09: the window usage is REAL traffic (raw
    // bytes carried, before the node rate multiplier), and the
    // threshold is 20 GiB. Enforcement triggers only when usage is
    // strictly greater.
    'threshold_bytes' => 21474836480,

    // Governance speed limit in bytes per second: 100 KiB/s.
    // The speed_limit_bps protocol field is bytes/sec in the panel,
    // the WS payload, the HTTP payload and the agent token bucket.
    'limit_bps' => 102400,

    // Administrator-only plan 1 is exempt by the owner's 2026-12-03 ruling.
    // An empty environment value disables all plan exemptions.
    'exempt_plan_ids' => array_values(array_unique(array_filter(array_map(
        'intval', explode(',', (string) env('SUZU_GOV_EXEMPT_PLAN_IDS', '1'))
    )))),

    // Rolling window length and single enforcement period, in seconds.
    'window_seconds' => 86400,
    'period_seconds' => 86400,

    // Q2 freshness budget: governance decisions must never be made on
    // incomplete rolling usage. If the G0 projector is staler than
    // projector_max_lag_seconds, or an accounted batch older than
    // backlog_max_age_seconds is still unprojected, the evaluation
    // round is skipped (fail-open) and the skip is audited.
    'projector_max_lag_seconds' => 180,
    'backlog_max_age_seconds' => 300,

    // Bounded decision validity (G1-R3 P0-03-R2): a state write whose
    // transaction runs more than this many seconds after the round's
    // decision time is expired — the write is discarded and the next
    // scheduled round re-decides at a fresh time point. This bounds
    // the damage of an executor delayed by lock waits or deadlock
    // retries: its window anchor can never be older than this.
    'decision_validity_seconds' => 120,

    // v2 = 2026-12-09 owner ruling: raw-traffic basis, 20 GiB threshold.
    'rule_version' => 2,
];

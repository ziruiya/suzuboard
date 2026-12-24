<?php

return [
    'baseline_hours' => 24,
    'signal_thresholds' => [
        'S2' => [
            'top1_share' => 0.75,
            'minimum_distinct_destinations' => 50,
            'baseline_distinct_multiplier' => 3,
        ],
        'S3' => [
            'minimum_distinct_ips' => 200,
            'minimum_distinct_ports' => 20,
            'minimum_dial_fail_share' => 0.5,
        ],
        'S5' => [
            'minimum_dial_fail_share' => 0.4,
            'baseline_fail_rate_multiplier' => 3,
            'minimum_attempts' => 100,
        ],
    ],
    'entry_kinds' => ['relay_machine', 'seller_entry', 'vx_provider'],
    'group_keys' => ['A', 'B', 'C', 'VIP'],
    // Per-user record retention (2026-12-11 rule): no LOG-3 record outlives
    // this many days; enforced daily by the log3:purge-retention command.
    // BrowseLog (browse_facts/browse_ingest_log/browse_dests/browse_stage_*)
    // is purged by the same command under this same key (design v2 SS7).
    'retention_days' => (int) env('LOG3_RETENTION_DAYS', 30),
    // R2-P3-056 (F-P-12-02 / F-P-12-03): the R-3 rename left the legacy
    // prefixes diagnostics/browse-log and diagnostics/destlog dual-accepted
    // with no retirement path. They are now formally deprecated: set
    // LOG3_LEGACY_PREFIXES=false to stop registering them once the fleet
    // has upgraded. Default stays enabled so un-upgraded nodes keep working.
    'legacy_prefixes_enabled' => (bool) env('LOG3_LEGACY_PREFIXES', true),
    // Hours a pulled evidence slice stays on the panel before log3:cleanup
    // removes it. Always far below the retention ceiling.
    'evidence_ttl_hours' => (int) env('LOG3_EVIDENCE_TTL_HOURS', 24),
    'retention_batch' => (int) env('LOG3_RETENTION_BATCH', 5000),
    // BrowseLog exporter whitelist (design v2 SS5.1): destination-observable
    // nodes only (landing / direct nodes; pure relays and entries see only
    // the next hop and must NOT be listed). One list shared by the canary
    // rollout, the full rollout and the SS7.1 daily reconcile grid.
    // Each entry: ['node_id' => int, 'enabled_at' => 'Y-m-d H:i:s' (UTC),
    // the moment exports were switched on for that node]. Supplied as a
    // JSON array in LOG3_BROWSE_NODES so nodes can be canaried and
    // rolled out without a code change.
    'browse_nodes' => json_decode((string) env('LOG3_BROWSE_NODES', '[]'), true) ?: [],
];

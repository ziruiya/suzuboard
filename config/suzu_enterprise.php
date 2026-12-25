<?php

/*
 * F-C-02-20: the capacity thresholds guard legacy-provider rule registration.
 * Raw env values are normalized here, at the single point every reader
 * shares: each percent is clamped to 0-100 and warn must stay strictly
 * below stop. Any out-of-range or inverted pair falls back to the
 * documented defaults (80/90) instead of silently disabling or
 * inverting the guard.
 */
$ruleCapacityWarnPercent = (int) env('SUZU_ENT_RULE_CAPACITY_WARN_PERCENT', 80);
$ruleCapacityStopPercent = (int) env('SUZU_ENT_RULE_CAPACITY_STOP_PERCENT', 90);
if (
    $ruleCapacityWarnPercent < 0 || $ruleCapacityWarnPercent > 100
    || $ruleCapacityStopPercent < 0 || $ruleCapacityStopPercent > 100
    || $ruleCapacityWarnPercent >= $ruleCapacityStopPercent
) {
    $ruleCapacityWarnPercent = 80;
    $ruleCapacityStopPercent = 90;
}

return [
    /*
     * legacy-provider entry-rule capacity guardrails (SB-ENT-INV-01 batch 2, D06 §6.3).
     *
     * Occupancy counts every registered legacy-provider rule in
     * suzu_enterprise_inventory_rules that is not DISABLED: READY/RESERVED
     * rows are the pre-built rule stock and IN_USE rows are rules already
     * consumed by kits (including kits assigned to customers). Both occupy
     * a slot on the provider side, so both count.
     *
     * At >= warn percent an alert is raised; at >= stop percent new legacy-provider
     * rule registrations are refused until occupancy drops.
     */
    'rule_capacity_total' => (int) env('SUZU_ENT_RULE_CAPACITY_TOTAL', 100),
    'rule_capacity_warn_percent' => $ruleCapacityWarnPercent,
    'rule_capacity_stop_percent' => $ruleCapacityStopPercent,

    /*
     * Bounded-retry backoff for post-assignment delivery verification
     * (seconds slept after each failed attempt; attempts = count + 1).
     * The agent needs a sync window after assignment before the tunnels
     * answer; a single immediate probe misjudges that lag as failure.
     * Default total window ≈ 210 s of sleeps plus probe time.
     */
    'delivery_verify_backoff_seconds' => array_values(array_filter(array_map('intval', explode(',', (string) env('SUZU_ENT_DELIVERY_VERIFY_BACKOFF', '20,40,60,90'))), fn (int $v): bool => $v > 0)) ?: [20, 40, 60, 90],
    // R4-M02: independent endpoint for probe-contention deferrals of the
    // delivery verification job (never counted as health failures).
    'delivery_verify_max_deferrals' => max(0, min(1000, (int) env('SUZU_ENT_DELIVERY_VERIFY_MAX_DEFERRALS', 20))),
    'delivery_verify_defer_deadline_seconds' => max(60, min(604800, (int) env('SUZU_ENT_DELIVERY_VERIFY_DEFER_DEADLINE', 3600))),

    /*
     * Same doctrine for the kit builder's post-materialize verification:
     * sleeps happen only after a FAILED attempt (the agent-sync-lag
     * signal), never between passing attempts.
     */
    'build_verify_backoff_seconds' => array_values(array_filter(array_map('intval', explode(',', (string) env('SUZU_ENT_BUILD_VERIFY_BACKOFF', '15,30,45,60'))), fn (int $v): bool => $v > 0)) ?: [15, 30, 45, 60],

    /*
     * Same doctrine for kit health verification (verifyKit full mode):
     * the probe identity is moved into the kit group and the landing
     * agents only pick that up on their next user pull (~60 s cycle),
     * so an immediate tunnel probe reads the sync lag as a 502. The
     * probe section retries on this backoff while the probe user stays
     * grouped; only the exhausted final attempt is recorded as a
     * health result. Default total window ≈ 210 s of sleeps plus
     * probe time, comfortably covering the pull cycle.
     */
    'health_verify_backoff_seconds' => array_values(array_filter(array_map('intval', explode(',', (string) env('SUZU_ENT_HEALTH_VERIFY_BACKOFF', '20,40,60,90'))), fn (int $v): bool => $v > 0)) ?: [20, 40, 60, 90],

    /*
     * F-P-19-02: probe identity (EnterpriseInventoryHealthService::probeUser)
     * quota cap and credential TTL. The probe account's uuid/token are real
     * subscription credentials, so the account is converged to at most this
     * many bytes of transfer and its credentials rotate on a rolling TTL
     * of this many days instead of living for 5 years at 1 TiB.
     */
    'probe_transfer_enable_bytes' => (int) env('SUZU_ENT_PROBE_TRANSFER_BYTES', 10485760),
    'probe_credential_ttl_days' => (int) env('SUZU_ENT_PROBE_TTL_DAYS', 7),

    /*
     * F-P-19-19: the ENT-R1 one-time batch registration entry
     * (EnterpriseKitRecoveryService::registerBatch) is CLOSED by default.
     * It may only stamp quarantine sources while explicitly re-enabled,
     * and — when an allowlist is configured — only for batch ids on the
     * list. Already-registered batches stay readable (idempotent replay)
     * regardless of this gate.
     */
    'recovery_batch_registration_enabled' => filter_var(env('SUZU_ENT_RECOVERY_BATCH_REGISTRATION', false), FILTER_VALIDATE_BOOLEAN),
    'recovery_batch_id_allowlist' => array_values(array_filter(array_map('trim', explode(',', (string) env('SUZU_ENT_RECOVERY_BATCH_ALLOWLIST', ''))))),
/*
     * R2-P3-063 (F-P-19-01/-07/-16/-17/-29): deployment fingerprints that
     * used to be literals scattered through the enterprise services —
     * the probe identity mailbox, the SW1 websocket path, the Reality
     * camouflage server name / uTLS fingerprint and the relay landing
     * port window — are deployment parameters, not code constants.
     * Defaults reproduce the historical literals exactly, so an
     * unconfigured deployment behaves (and looks) exactly as before;
     * a deployment that wants a different fingerprint sets the env
     * values instead of forking the source.
     */
    'probe_email' => (string) env('SUZU_ENT_PROBE_EMAIL', 'enterprise-probe@suzu.internal'),
    'sw1_ws_path' => (string) env('SUZU_ENT_SW1_WS_PATH', '/SuzuWebSocket'),
    'reality_server_name' => (string) env('SUZU_ENT_REALITY_SERVER_NAME', 'www.icloud.com'),
    'reality_utls_fingerprint' => (string) env('SUZU_ENT_REALITY_UTLS_FINGERPRINT', 'chrome'),
    'relay_landing_port_base' => (int) env('SUZU_ENT_RELAY_LANDING_PORT_BASE', 8500),
    'relay_landing_port_max' => (int) env('SUZU_ENT_RELAY_LANDING_PORT_MAX', 10000),
];

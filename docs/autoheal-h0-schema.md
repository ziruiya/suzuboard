# SB-AUTOHEAL H0 Schema (SB-HEALTH-DESIGN v1.2, batch H0)

H0 is **shadow-only**: code in this batch writes ONLY `autoheal_*` tables.
There is no executor, no remediation endpoint, and no external write API
call anywhere in H0. Simulated transactions are records.

## Tables (migration 2026_11_29_000001)

- `autoheal_objects` — seven object types (`machine`, `inbound`,
  `relay_rule`, `leg`, `entry`, `dns_alias`, `external_resource`);
  `object_key` unique per type; `parent_object_id` + `autoheal_object_edges`
  form the dependency graph; `lifecycle_state`
  ACTIVE/MAINTENANCE/RETIRED/DISABLED; `fixed_exit_dependency` marks
  fixed-exit dependencies (L5 exclusion input); sync never resurrects
  RETIRED/DISABLED objects.
- `autoheal_health_states` — one row per object, four orthogonal
  dimensions: `health_state` (UNKNOWN/HEALTHY/DEGRADED/SUSPECT/DOWN/
  RECOVERING), `fault_domain` (BACKEND/PATH/EXTERNAL/CONTROL_PLANE/
  UNKNOWN), `remediation_state`, plus the object's own lifecycle mirror
  on `autoheal_objects`. `version` increments on every transition
  (optimistic-compare input for later batches).
- `autoheal_observations` — raw evidence (source agent/probe/panel/manual,
  signal, JSON value, observed/received/expires, config_version,
  target_identity). Retention 14 days.
- `autoheal_root_events` + `autoheal_root_event_objects` — root-cause
  aggregation: one machine death = ONE event + N affected objects.
- `autoheal_evaluations` — every state transition with rule + evidence.
- `autoheal_impact_estimates` — four calibers per root event:
  pre-fault same-window active / assigned / current active / `unknown`
  (M1 stale or metering abnormal). Impact never authorises remediation.
- `autoheal_sim_transactions` — unified transaction model, H0 stage:
  definition + persistence + read-only simulation. `mode` is always
  SIMULATED; `status` includes the formal UNKNOWN; `idempotency_key`
  unique (one sim transaction per root event + action class).
- `autoheal_cert_registry` — domain/cert expiry registry, daily scan,
  graded alerts at 30/14/7 days (alert rows only, nothing is sent).
- `autoheal_alerts` — alert rows (object, kind, severity, message).
  RETIRED objects never generate business-fault alerts (engine gate).
- `autoheal_external_events` — external dependency change events
  (e.g. a vendor domain's authoritative resolution changed). An event is
  never a death verdict.
- `autoheal_credential_checks` — P-09 registry. AUTOHEAL's own identity
  `autoheal-shadow` is registered separately from the panel Cloudflare
  token, scope `autoheal:write-own-tables; everything-else:read`.
  A scope claiming config/DNS writes is flagged `overprivileged`.
- `autoheal_system_checks` — P-05 results (database, queue backlog,
  transaction recovery). Recovery policy: re-read actual state; UNKNOWN
  is formal; never blind-retry.
- `autoheal_probe_runs` — probe scheduling bookkeeping for G2 sampling
  accounting: planned vs done vs missed; completeness target 0.99;
  missed runs are marked, never counted as success or failure.
- `autoheal_shadow_audit` — append-only: every AUTOHEAL write, audited.
  `ShadowAudit::record` throws for any non-`autoheal_` table (G1/G4 proof).

## Judgement rules (design 2.2)

- Evidence: only valid, independent, unexpired observations count.
  Missing results count as neither success nor failure and never fill
  round quotas. Observations with |clock_offset_ms| > 5000 are excluded
  (V15). A failed probe (`probe.self`) makes dependent judgements
  evidence-insufficient → UNKNOWN, never DOWN (V04/V05).
- BACKEND: agent/local signals alone confirm — instance dead for 2
  consecutive rounds, leg_check consecutive_fails ≥ 3, or
  machine_seen_age > 180s with no healthy data plane.
- CONTROL_PLANE split: control channel abnormal but data plane measured
  healthy → DEGRADED + CONTROL_PLANE alert, never DOWN (V02).
- PATH (entries only): cn-shanghai AND cn-alt both fail 3 consecutive
  rounds AND an overseas point succeeds AND backend healthy. AMBIGUOUS
  mappings are excluded. (cn-alt has no live point yet — see deviations.)
- EXTERNAL: dual-mainland + overseas all fail, or an external dependency
  change event plus measured unreachability.
- Metering: `agent.metering_age` over threshold raises a standalone
  `metering_ack_timeout` alert only; it never creates any transaction
  (V06).
- Debounce/recovery constants live in `config/autoheal.php`.

## Endpoints

- `POST /api/v2/diagnostics/autoheal/ingest` — machine-token auth (same
  credential as the agent channel), JSON body ≤ 256 KiB:
  `{machine_id, token, reports: [{node_id?|relay_rule_id?, observed_at,
  instance?, listen?, leg?, metering_age_seconds?, resource?,
  clock_offset_ms?, cert_days_left?, config_drift_reason?}]}` → 202
  RECORDED with the observation count. There is NO other autoheal write
  endpoint; the admin overview is GET-only.
- `GET {admin}/suzu/autoheal/overview` — object tree + four-dimension
  states + root events + impact + sim transactions + alerts + checks.
  Standalone read-only page: `public/autoheal-health.html`.

## Probe increments (tools/log0-probe/probe.py)

Results now carry `sampled_at`, `probe_config_version`, `target_identity`,
`probe_point` (evidence fields). The LOG-0 ingest validation accepts the
four additive keys; they join the report digest but are stripped before
insert (no columns in `log_probe_results`). Scheduling: per-cycle
concurrency cap (`max_probes_per_cycle`, default 8; deferred entries are
untouched, not misses) and a deterministic per-entry stagger
(`stagger_seconds`, default 30). Config validation bounds both.

## Console commands / schedules (P-06)

`autoheal:sync` (5 min), `autoheal:evaluate` (1 min), `autoheal:maintain
checks` (15 min), `autoheal:maintain cert` (daily 01:10 CST),
`autoheal:maintain retention` (daily 01:40 CST) — all `onOneServer` +
`withoutOverlapping`, registered in the Console Kernel.

## Honest deviations / not in H0

- cn-alt: NO second mainland probe point exists in the fleet (only the
  Shanghai machine). Provisioning one needs a purchase (money matter,
  escalated, not done). The engine's PATH rule therefore cannot fire in
  production until cn-alt exists; Gate-A evidence is incomplete by this
  one item. The `cn-alt` point name stays reserved in config/validation.
- Agent signals metering_age / cert_days_left / clock_offset are wired
  in the wire format and collector but report "unknown" (omitted) at the
  machine layer: no trustworthy local source exists yet (no metering ACK
  timestamp, no panel time echo). They are never fabricated.
- Agent applied_version/config_revision report 0/omitted at the service
  layer for the same reason; instance alive + listen + leg + resource
  are fully live.
- Recovery sequencing (GPT round-1 M-11, resolved in the rework): the
  engine implements RECOVERING with consecutive-healthy-rounds (3) AND
  the stability windows from config (PATH 30 min / BACKEND 5 min);
  evidence fully expired falls back to UNKNOWN. See
  docs/autoheal-h0-v-matrix.md for the full V01–V18 / M-01–M-16 matrix.
- vxPing stays in place during the shadow run (retired only after H0
  acceptance, per brief).

### SC-02 — Instance applicability and historical corrections

Instance death applies to machines and inbounds that expect a deployed
instance. Inbounds marked `[STOCK]` or excluded by instance metadata stay
`UNKNOWN` with reason `stock_no_instance_deployment`.

`autoheal_corrections` records each corrected root event, simulated
transaction, and health state with its target, actor, timestamp, and details.
`autoheal:sc02-remediate --dry-run` reports the eligible counts.
`autoheal:sc02-remediate --actor=<actor>` marks eligible BACKEND events and
pending simulated transactions `CORRECTED`, resets member states to
`UNKNOWN`, and appends evaluations while preserving history.

### SC-04 — Resource judgement coverage

| Object type | Signals | Judgement path | UNKNOWN reasons |
| --- | --- | --- | --- |
| `relay_rule` | Parent machine `panel.relay_applied_state` and `panel.config_drift` | Applied and drift-free rounds count toward health. Two consecutive BROKEN rounds or three consecutive CONFLICT rounds yield BACKEND DEGRADED. | `relay_applied_state_not_collected` |
| `leg` | Own `agent.leg_check` | Successful checks count toward health and recovery. The existing consecutive-failure threshold yields BACKEND DOWN. | `leg_check_not_reported` |
| `dns_alias` | Own `panel.dns_recursive` with registered expectation and fresh authoritative metadata when available | Matching recursive answers count toward health. Empty and divergent answers are neutral. Divergence is tracked through the external-event path. | `dns_recursive_not_collected`, `dns_no_recursive_answer`, `dns_authoritative_recursive_divergence` |
| `external_resource` | Own `panel.subscription_reach` or dependent entry `probe.handshake` | Any successful endpoint or entry check makes that minute positive. | `subscription_reach_not_collected`, `no_probe_evidence_from_dependent_entries` |

The approved D2/D3 gaps in the deviations section remain registered-not-built.
The machine-layer agent signals that report unknown are excluded from
coverage.

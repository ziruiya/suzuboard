# SB-AUTOHEAL H0 — V01–V18 acceptance matrix (regenerated after GPT round 3 + G4 replica run)

Round-3 rulings incorporated: M-05, M-08, M-09, M-13, M-14 CLOSED by
GPT (cumulative closed 8/16 with M-01, M-03, M-15). The remaining
eight items were capped by GPT as the R2 list (M-02/04/06/07/10/11/12/
16-R2, no scope expansion) and reworked for round 4 below. Cases
belonging to execution batches stay DEFERRED with the owning batch.

| Case | H0 status | Evidence |
|---|---|---|
| V01 retired machines produce no alerts | PASS | test_v01_* + test_m05r1_seed_dedupe_and_metadata_merge (one box = one identity: seed skips IPs already carried by a machine object or source row; lifecycle preserved by sync); replica run: sync registered RETIRED=4 on the production-derived copy and evaluate produced down=0 / root_events=0 |
| V02 agent link dead, data plane OK -> control-plane alert, not DOWN | PASS | test_v02_* (instance rounds at distinct minutes) |
| V03 single instance death identified | PASS | test_backend_down_via_instance_rounds; agent UNKNOWN can no longer masquerade as death (test_m13r1_null_alive_is_unknown_never_death) |
| V04 probe itself broken -> evidence insufficient | PASS (strengthened R4) | probe.self is now driven by the probe-side DIRECT canary measurement (canary_direct_ok), not inferred from accepted samples; old probes without the field write no probe.self at all; evidence idempotency is enforced by a DB unique dedupe_key (migration 000003), not only by code. Replica proof: one ingest delivered twice produced exactly one probe.handshake and one probe.self observation. test_v04_v05_* + test_m04r2_* |
| V05 patrol account invalid identified | PASS | test_v04_v05_* (P-05 run); replica maintain checks p05 database/queue/transaction-recovery all ok |
| V06 metering ACK timeout independent alert | PASS | test_v06_* |
| V07 bad config stopped by canary gate | DEFERRED to H1 (no executor exists in H0 by design) | design 4.2 canary stages land with the first executor batch |
| V08 DNS old/new cache coexistence stays verifying | PASS (strengthened R4) | Three values are kept separate: registered_expectation (written from the registry-mapped backend IP literal), authoritative_measured (real authoritative UDP query per collect, AA bit + RCODE=0 + TC=0 validated), recursive measured. A failed authoritative query in a round invalidates the previous confirmation (authoritative_confirmed=false) instead of letting stale authority evidence judge; divergence reads a freshly re-read object and requires authoritative evidence fresher than 20 minutes |
| V09 external DNS change -> dependency-change event only | PASS | test_v09_* via PanelSignals::dnsDivergence over the authoritative set (post-write fresh read, R4) |
| V10 M1 stale -> impact marked unknown | PASS (strengthened R4) | Per-node freshness (any node without fresh M1 makes M1 calibers UNKNOWN); current online caliber is a cross-node DISTINCT user count over each node's own latest window (no per-node double counting); the pre-fault window is aligned to the 5-minute slot grid and a missing pre-fault row reports null (missing never poses as zero). test_v10_* + test_m10r2 semantics |
| V11 panel restart mid-transaction resumes without duplicate execution | DEFERRED to H1 | SimTransactions::ensureForRootEvent is create-once per root event |
| V12 human vs automation conflict refuses overwrite | DEFERRED to H1 | ShadowAudit forbids all non-autoheal writes in H0 (test_g4_*/test_m01_*); G4 replica hash proof below |
| V13 kill-switch during execution finishes safely | DEFERRED to H1 | config autoheal.kill_switch read by the future executor path |
| V14 rollback failure freezes with evidence | DEFERRED to H1/H2 | transaction schema carries FROZEN state + failure evidence fields |
| V15 clock skew / expired observations excluded | PASS | test_v15_*; validObservations drops future (>120s), expired, superseded-config-version (now filtered PER PROBE POINT: once a point reports a version, unversioned/older rows from that point are dropped) and wrong-target-identity probe evidence |
| V16 one root cause, many entries: single event + single transaction | PASS | test_v16_* + test_m09r1_event_stays_open_until_members_confirmed_healthy (aggregation traverses parent chain AND edges through non-DOWN intermediates; closure requires every member HEALTHY) |
| V17 capacity shortage rejects oversized transaction | DEFERRED to H1 | capacity fields exist in transaction schema |
| V18 automation credential revoked -> writes stop, data plane unharmed | PARTIAL (honest, unchanged by GPT round-3 ruling) | P-09 reads back the REAL runtime DB grants (SHOW GRANTS): the runtime identity is the panel application user, recorded status `code_guard_only`; the binding H0 control is the ShadowAudit code guard, now additionally PROVEN on a production-derived replica (G4 below); provisioning a dedicated least-privilege DB identity is a hard H1 entry requirement (GPT round-3 ruling). R4 fix: identity vocabulary is mapped onto the column enums (verified→ok, code_guard_only→warning / overprivileged) with the precise status kept in detail — found by the replica run under MySQL strict mode (R4-FIX-01) |

## G4 replica evidence (M-16-R2, new in round 4)

A production-derived replica (production backup restored on an
isolated host, all outbound/notification config zeroed and read back,
outbound-safe env) ran the full H0 cycle on the round-4 code:
migrations 000001–000003, autoheal:sync (229 objects, RETIRED=4),
autoheal:evaluate, autoheal:maintain checks/retention/cert, and a
LOG-0 sample ingest delivered twice. Per-table mysqldump SHA-256 of
all 72 non-autoheal tables before vs after: only `migrations`
(3 new migration rows) and `log_probe_results` (+1 intentional test
sample) changed; every business table (users, orders, nodes,
machines, relay rules, DNS management, settings) is byte-identical.
Actual write scope is therefore autoheal_* tables plus designed
bookkeeping only. Full record: g4-replica-evidence.md in the batch
archive (goals/xboard/hidden_files/autoheal-h0-20261129/).

The replica run also caught R4-FIX-01 (P-09 status enum mapping,
above): MySQL strict mode rejected the raw identity status strings
that SQLite-based tests cannot reject. Fixed, regression-asserted,
and re-proven on the replica (maintain checks status=ok).

## GPT round-3 fix items (R2 series) — where each is proven

- M-02-R2 backendHealth is a per-dependency aggregation over the
  dependency set filtered to backend types: each dependency gets its
  own verdict from measured evidence (instance/leg/data-plane;
  a machine may be proven by panel relay applied-state APPLIED or a
  measured-alive child inbound). ANY dependency unknown makes the
  aggregate non-healthy; any unhealthy makes it unhealthy. One
  positive evidence no longer certifies the whole backend.
- M-04-R2 probe.self comes from the probe-side direct canary field
  (see V04); evidence idempotency is a DB-level unique dedupe_key
  (sha256 of entry + authenticated point + checked_at) via
  insert-ignore, not a code-level convention; config-version currency
  is evaluated per probe point.
- M-06-R2 expectation / authoritative-measured / recursive-measured
  are three separate values (see V08); a failed authoritative query
  invalidates the stored confirmation for that round.
- M-07-R2 judgement fields are validated INSIDE HealthIngest:
  alive must be bool|null, listen tcp/udp bool|null, leg ok must be
  bool and consistent with consecutive_fails (ok⇔0, !ok⇔≥1), ranges
  for fails/rtt/ports/metering/cert/clock; a contradictory report is
  dropped whole (test_m07r2_*).
- M-10-R2 see V10 (distinct cross-node users, slot-aligned pre-fault
  window, missing = null).
- M-11-R2 recovery rounds are counted per SAMPLING CYCLE (minute
  bucket): multiple probes/signals inside one minute count once and
  a negative dominates its cycle; the stability window starts at the
  later of state_since and the most recent negative cycle; an object
  with a DOWN/DEGRADED history whose evidence lapses goes to
  RECOVERING (recovery_after_expiry), not initial HEALTHY — UNKNOWN
  can no longer bypass recovery (test_m11r2_*).
- M-12-R2 the probe plan source is the cartesian truth of the probe
  system itself: points that actually reported in the last 7 days ×
  the full entry list the probes pull from the panel each round;
  reconciliation advances by watermark (from the latest materialised
  slot, at most 24h per run, no permanent holes); SUSPECT entries get
  additional 1-minute slots inside the live 2h window
  (test_m12r2_*; replica: 48 runs materialised, 42 done / 2 missed).
- M-16-R2 this matrix + the G4 replica evidence above.

## Earlier rounds (closed items, evidence unchanged)

- Round 1: M-01..M-16 raised; round 2 closed M-01, M-03, M-15.
- Round 2 R1 fixes (backend dependency set, bridge idempotency,
  registry dedupe/merge, real authoritative DNS, leg ownership,
  single-commit review branches, aggregation closure, per-node M1
  freshness, real recovery rounds + UTC parsing, per-entry probe
  plan, tri-state agent Alive, EXTERNAL contradiction guard) — see
  git history of this file; round 3 closed M-05, M-08, M-09, M-13,
  M-14 on that basis.

## Deviation list status

- D1 cn-alt missing: OPEN — no second mainland probe point exists in
  the current fleet (only the Shanghai box); a new mainland VPS is a
  purchase decision escalated to the user. Blocks final Gate-A
  sign-off only (GPT ruling, rounds 1–3); Gate-A stays closed.
- D2/D3 agent signals unknown / applied_version: as ruled, reported
  UNKNOWN, excluded from coverage.
- D4 recovery debounce: implemented and re-proven (M-11 series).
- D5 479 pre-screen skipped: not blocking (GPT ruling).

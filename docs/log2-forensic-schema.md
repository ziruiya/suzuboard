# LOG-2 forensic schema (diag.forensic.v1)

This is the panel-side contract for the R1 protocol. All timestamps are UTC. A
user fact is keyed by `(window_start_utc, node_id, user_id)`. A forensic shard
receipt is keyed by `(node_id, agent_generation, window_start_utc, shard_index)`.
The authoritative window metadata is keyed by
`(node_id, window_start_utc, agent_generation)` in `log_forensic_windows`.

## Wire and shard model

The JSON header carries `shard_index` (one-based) and `shard_total` (at least
one). All shards for a node/window/generation must declare the same total and
the same window-level header facts. A different total, conflicting header, or
different digest for an already-used shard index is rejected and counted; it
does not alter accepted window facts. A retry with the same digest is
`ALREADY_RECEIVED`.

`ForensicReport::fields()` accepts only the six flat histogram fields
`port_web`, `port_dns`, `port_mail`, `port_other_low`, `port_high`, and
`port_udp_other`. The nested `port_category_histogram` representation is
invalid. `ForensicReport::fields()` intentionally remains the panel parser.
The R1-E real Go-payload fixture is still required to close X-01; the panel
shape-rejection test is not a substitute for that joint fixture.

Each accepted shard is first stored as a staged receipt. Applying a shard
upserts its user facts by `(window_start_utc, node_id, user_id)` and increments
the applied-shard count in the same transaction. It never deletes and
reconstructs the window's user rows. The window row holds header statistics
once; they are not summed across shards. The six port histogram scalars and
three supported taxonomy counters are exact counts; the sketch estimates and
shares are nullable estimates.

A valid empty window is represented by at least one accepted shard with an
empty `forensic_rows` list. Once its declared shards are applied, that window
has measured coverage of `1.000000` even though it has no user fact rows.
Capability reporting uses valid active window receipts, not user-row
existence. The mapping-coverage command counts missing five-minute slots only
between active valid receipt windows; it does not invent a start/end range
before the first or after the last receipt. With no valid window receipt,
capability is `not_observed`; the panel does not infer `unsupported`.

## Window metadata and generations

`log_forensic_windows` is the single-truth store for
`declared_shard_total`, `received_shard_count`, and `applied_shard_count`.
Received and applied are separate counters. User facts carry a synchronized
copy of the window's coverage values, not independent per-shard coverage.
Header statistics such as `observed_connections`, `dropped_total`,
`dropped_events_ref`, `sketch_overflow_users`, `clock_offset_ms`, and
`clock_sync_state` live only on the window row;
they are never repeated or summed per shard or user.

Generations do not mix. When a later generation becomes effective, its
window data replaces the old generation's affected windows atomically:
old fact rows are removed, the previous window metadata records
`superseded_by_generation`, and the new generation's facts and evidence
quality are rebuilt. Shards that arrive late within the three-day retention
period are applied as window increments and trigger recomputation of coverage
and quality for the affected and subsequent windows. Retention removes
receipts, window metadata, and generation records after the same three-day
period; it does not extend retention for incomplete windows.

Receive, drain, and retention acquire the forensic state lock before the
window and receipt rows and commit receipt deletion/application and
`pending_count` changes atomically. The invariant is
`log_forensic_state.pending_count = COUNT(log_forensic_inbox WHERE status =
'pending')`.

## Coverage and dropped counter lineage (IF-05)

Coverage is **applied report-shard completeness for one node window and one
generation**, not connection, user, event, or collection coverage:

```
coverage_ratio = applied_shard_count / declared_shard_total
```

The denominator is the validated `shard_total` (at least one). The numerator
counts unique successfully applied shards only; received-but-pending, duplicate,
conflicting, and superseded-generation shards do not count. All rows in one
window share this value. Completeness is decided by integer equality
`applied_shard_count == declared_shard_total`, never by a rounded decimal.
A measured ratio of `1.0` proves only that every declared shard was applied; it
does not prove that the agent observed every connection or event.
It also does not restore sketch or count completeness. In a
`sketch_overflow_saturated=true` window, count values are successfully-recorded
observations and may be incomplete; they are not proven totals.

The only `coverage_state` values are:

| State | Meaning | `coverage_ratio` |
|---|---|---|
| `measured` | A valid declared shard set exists, including known zero applied shards. | Applied/declared ratio |
| `unknown_no_basis` | No valid declaration is available. | `NULL` |
| `unknown_generation` | The window cannot be assigned to one valid generation. | `NULL` |

Unknown is always `NULL`, never zero. A received one-of-three window begins at
measured `0.000000`; two applied shards are measured `0.666667`. An entirely
unreported window does not produce a fabricated forensic user row or a
zero-over-zero ratio. Empty windows use `shard_total >= 1`, never a zero
denominator.

`dropped_total` retains its existing cumulative diagnostic counter meaning and
does not enter coverage. `dropped_events_ref` is always `NULL` in LOG-2 Panel 2A R2-B. The wire and
persisted state have no boot/instance identity or persistent counter-lineage
token. Monotonicity and five-minute adjacency cannot prove that the counter was
not reinitialised or restored from an older backup, so no delta is claimed.
`dropped_total` remains recorded audit-only data and never enters coverage.
Machine-level drops are not assigned to a particular user's connection loss.

The optional header field `dropped_counter_base_unverified` is consumed without
persistence: `true` means the published dropped total is only a persisted
cumulative lower bound, `false` means baseline continuity is proven, and an
absent field means unknown. The panel never normalizes absent to `false` and
does not expose or query historical discontinuity state. It changes neither
coverage nor evidence quality, and `dropped_events_ref` remains unconditionally
`NULL`.

## Domain-session attribution facts (P-02)

`domain_target_sessions` is a row-level count of **newly-created-in-window
domain sessions** that have no obtainable real IP and therefore do not enter the
IP sketch. It is counted at attribution time and is non-retroactive: a session
that obtains a real IP later does not reduce the count, and closing a session
does not add or remove it. A new domain session with a real target IP does not
count. A real IP that was obtainable but could not be stored in the sketch due
to budget or overflow is also not counted here.

`carried_domain_unattributed_sessions` is the per-window carry-in count of
domain sessions whose domain identity cannot be re-derived in the current
window. It is counted when a carried session is admitted, and a carried
domain session counts once in each window it crosses. Closing the session does
not add another count.

## Mapping attribution (P-01)

`entry_mapping_id` identifies the mapping row effective for the full five
minutes. This schema has no mapping-row version field, so
`entry_mapping_version` is the stable string `<mapping_id>@<valid_from>`; it is
not the parent `log_entries.config_version`. A mapping must be the only row
overlapping the window, begin no later than its start, and remain valid through
its exclusive end. Multi-entry overlap, an in-window change, a gap, or
incomplete coverage yields `AMBIGUOUS` with no asserted mapping id/version.
Only a stable single mapping row with `VERIFIED_DIRECT` or `VERIFIED_RELAY`
confidence receives a verified confidence; `MAPPED_UNIQUE` remains
non-verified.

LOG-2A has no agent-side multi-entry attribution tag. Stable single-mapping
windows can use the mapping registry evidence, but multi-entry attribution
remains degraded to `AMBIGUOUS`. IF-03 is therefore not fully implemented by
this panel schema or by the 2A agent protocol; no full IF-03 capability claim
is made.

## Evidence quality (P-02)

Evidence quality starts at three points and subtracts missing or degraded
dimensions, clamping the result to `HIGH`, `MED`, or `LOW`. Missing dimensions
only downgrade. There are no additional disposition categories.

| Dimension | Deduction |
|---|---|
| Coverage | Complete integer shard set: 0; known incomplete set: 2; unknown coverage/generation: 1. |
| M1 activity | Missing M1 row or generation mismatch for `(window_start_utc, node_id, user_id)`: 1. The M1 join is guarded by `agent_generation`; facts are never spliced across generations. |
| Counts-only row | All estimate and share values are `NULL`: 1. |
| Target IP evidence | Both destination-IP estimates are `NULL`: 1. |
| Partial IP evidence | Exactly one IP family is present but destination-port estimate is missing and other target evidence exists: 1. |
| Carried-domain loss | `carried_domain_unattributed_sessions > 0`: 1 on every fact row in the window. |
| Late correction | A previously applied window is changed by a late shard or post-apply counter correction: 1. |
| Sketch overflow | `sketch_overflow_users > 0` or `sketch_overflow_saturated=true`: 1 on each row in the window. The header has no user attribution, so all rows are conservatively downgraded. |
| Observation | M1 `observed_seconds < 300` or absent: 1. |
| Clock | `synced`: 0; `uncertain` or absent: 1; `degraded`: 2. |
| Mapping | Verified direct/relay: 0; mapped-unique, ambiguous, or absent: 1. |
| Sampling | `sampled=true`: 1; 2A writes full-count rows and sets false. |

Counts-only, missing target-IP, overflow, missing M1, incomplete coverage, and
late correction remain independent limitations: a full report-shard set
cannot hide them. Coverage does not compensate estimates for unobserved data.

## Taxonomy, ports, and sketch scope

The supported taxonomy classes are `dial_fail`, `policy_close`, and
`established_close_undifferentiated`. `normal_close`, `client_abort`,
`idle_timeout`, and `upstream_reset` are unsupported and are not inferred or
represented as zero. A close belongs to the five-minute window in which it
occurred, even when its session opened earlier.

| Category | Rule |
|---|---|
| `web` | TCP or UDP destination port 80 or 443 |
| `dns` | TCP or UDP destination port 53 |
| `mail` | TCP or UDP destination port 25, 465, 587, 993, or 995 |
| `udp_other` | UDP port outside web, dns, and mail |
| `other_low` | Non-UDP port below 1024 outside web, dns, and mail |
| `high` | Non-UDP port 1024 or higher |

All distinct-count sketches are HLL p=10 (1024 registers) with
small-cardinality correction. The estimates describe a statistical population
of per-user, per-window target identities, with identity material salted per
window; they are not cross-window persistent identities. `dest_ip_est_v4` and `dest_ip_est_v6` describe
known destination IPs only; unresolved domain identities are absent from IP
and prefix estimates. Prefix estimates are IPv4 /24 and IPv6 /64. Destination
port cardinality is estimated separately. `dest_top1_share` and
`dest_top5_share` use SpaceSaving capacity 64 and are estimates, not exact
frequencies. Hashed target identity material is produced in the agent process;
raw destination addresses, ports, domains, source IPs, and sketches are not
stored or sent.

# LOG-2 forensic schema (diag.forensic.v1)

This document is the panel-side field and interpretation contract. Five-minute windows use UTC and are keyed by `(window_start_utc, node_id, user_id)`; a report is identified by `(node_id, agent_generation, window_start_utc)`.

## Fields

`log_user_node_forensic_5m` stores one row per user with forensic activity in a report:

| Field(s) | Meaning |
|---|---|
| `window_start_utc`, `window_end_utc` | Start and exclusive end of the five-minute window. |
| `node_id`, `user_id`, `agent_generation` | Node, user and collector generation. |
| `dest_ip_est_v4`, `dest_ip_est_v6` | HLL p=9 estimates of distinct destination identities in each address family. |
| `dest_prefix_est_v4`, `dest_prefix_est_v6` | HLL p=9 estimates of distinct IPv4 /24 and IPv6 /64 prefixes. Domain identities have no prefix semantics and are not counted in these estimates. |
| `dest_port_est` | HLL p=9 estimate of distinct destination ports. |
| `dest_top1_share`, `dest_top5_share` | SpaceSaving top-1/top-5 estimated target frequency divided by exact observed sessions for the user/window. Estimates use 64 counters; every target above 1/64 of the stream is retained. Shares are estimates and carry sketch error. |
| `port_web`, `port_dns`, `port_mail`, `port_other_low`, `port_high`, `port_udp_other` | Exact session counts in the six port categories below. |
| `taxonomy_dial_fail`, `taxonomy_policy_close`, `taxonomy_established_close_undifferentiated` | Exact close counts attributed to the window in which each close occurred. |
| `entry_mapping_id`, `entry_mapping_version`, `mapping_confidence` | Mapping snapshot frozen at ingest; version is the parent `log_entries.config_version`. A zero/multiple-row match has null mapping id/version and `AMBIGUOUS`. |
| `clock_offset_ms`, `clock_sync_state` | Optional panel-Date-derived offset and state. No successful panel contact means both are absent/null, never zero. |
| `observed_connections` | Report-header observed connections, with the same meaning as M1. |
| `dropped_events_ref`, `coverage_ratio`, `coverage_state` | Machine-window drop delta selected for coverage, its optional ratio, and the explicit measured/unknown state. |
| `evidence_quality` | Ingest-time `HIGH`, `MED`, or `LOW` synthesis. |
| `sampled` | Reserved sampling indicator; 2A reports are full-count (`false`). |

Five estimate columns and both share columns are nullable because an absent estimate is not a measured zero. Histogram and taxonomy values are fixed scalar columns, not JSON.

## Taxonomy and port categories

The only supported taxonomy classes are `dial_fail`, `policy_close`, and `established_close_undifferentiated`. The following classes are explicitly **UNSUPPORTED**: `normal_close`, `client_abort`, `idle_timeout`, and `upstream_reset`; they are not emitted, inferred, or represented as zero.

The close is assigned to the five-minute window in which it occurs, which may differ from the window in which its session opened.

| Category | Rule |
|---|---|
| `web` | TCP or UDP destination port 80 or 443 |
| `dns` | TCP or UDP destination port 53 |
| `mail` | TCP or UDP destination port 25, 465, 587, 993, or 995 |
| `udp_other` | UDP port not in web, dns, or mail, including otherwise low and high ports |
| `other_low` | Non-UDP port below 1024 not in web, dns, or mail |
| `high` | Non-UDP port 1024 or higher |

`udp_other` is the implemented transport override: special ports remain in their named category; every other UDP session is counted only in `udp_other`. Every observed session contributes exactly once.

## Coverage (IF-05)

Coverage scope is **machine_window**, because event loss occurs in the machine's diagnostic queue. A per-user stored copy is repeated context only; it is not node-level or user-level measured coverage.

Forensic `dropped_in_window` is the difference between the current cumulative `dropped_total` and the preceding accepted forensic report for that machine stream. The same-window M1 stream is an independent cross-check; when both deltas are known and differ, coverage uses the larger (more conservative) drop count and records the discrepancy in the ingest log.

`coverage_ratio = observed_connections / (observed_connections + dropped_in_window)`. No prior report, generation reset, counter rollback, or non-adjacent window yields null with `unknown_first` (no previous report) or `unknown_reset` (reset/gap). A zero denominator yields null with `undefined_empty`; it is not full coverage. A known zero drop delta with positive observations is measured `1.0`; positive drops with zero observations is measured `0.0`. Incomplete observation windows still receive a ratio when the drop delta is known, but lose one evidence-quality point when `observed_seconds < 300`. Coverage and delta calculations compare reports in chronological window order; reports arriving out of order are drained in that order.

## Evidence quality

Start at 3 points (`HIGH`), subtract defects, clamp to [1,3], then map 3→`HIGH`, 2→`MED`, 1→`LOW`. Missing dimensions only subtract points and never add points:

| Dimension | Deduction |
|---|---|
| Coverage | measured ≥0.99: 0; measured [0.95,0.99): 1; measured <0.95: 2; absent: 1 |
| Observation window | `observed_seconds < 300`: 1 |
| Clock | `synced`: 0; `uncertain`: 1; `degraded`: 2; absent: 1 |
| Mapping | `VERIFIED_DIRECT`/`VERIFIED_RELAY`: 0; `MAPPED_UNIQUE`: 1; `AMBIGUOUS`: 1 |
| Sampling | `sampled=true`: 1; 2A is always full-count and sets false |

The panel freezes the mapping and synthesized quality when applying the report; later mapping-registry edits do not rewrite historical rows.

## Precision and privacy limits

All distinct-count sketches are HLL p=9 (512 registers) with small-cardinality LinearCounting correction; expected relative standard error is about 4.6%. SpaceSaving has capacity 64 and shares are approximate. IP and domain identity material is salted and hashed in the agent process; no raw target address, port identity, domain, source IP, or sketch is stored or sent. Domain identities contribute as salted identities to their reported address-family cardinality; they do not have a prefix estimate. These estimates are not exact target inventories.

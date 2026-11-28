# LOG-1 M1 schema and wire contract

This is the counting and key reference for `diag.m1.v1` and the PANEL LOG-1 tables. LOG-2A uses these same session, window, user, and node definitions.

## Sessions and windows

A connection is one **inbound session**. One TCP session counts once. UDP packets belonging to an inbound session are grouped until the agent's inbound idle timeout ends that session. Inner multiplexed streams, requests, and packets do not count as connections. The agent uses full counts across its one-minute observation buckets and seals one five-minute report per node and generation. **User** means the account from the agent's successful inbound authentication. Unauthenticated sessions use the node-auth list exclusively, even if a failed credential resembles a known account.

All times are UTC. A five-minute window is half-open `[start, end)`; start is on a UTC minute divisible by five with second zero, and end is exactly five minutes later. An hourly window starts at UTC minute and second zero and includes the next 12 five-minute starts. A start or close counts once in the window containing that event. Directional bytes count as transferred in each window, including bytes from sessions opened in previous windows. Active sessions already open at the start contribute observation and concurrency while active. Windows with no row are missing or inactive observations, so consumers cannot infer a measured zero from an absent row.

`agent_generation` is the existing agent configuration generation for the reporting node. It increases across configuration generations and remains stable across restarts in the same generation. It is an integer, independent of the wall clock, report order, ASN table version, and machine credential. The panel never issues or infers a generation. The panel records its own first durable `received_at` timestamp separately from the agent's window clock.

## HTTP receive contract

Send `POST /api/v2/diagnostics/log1/ingest` over HTTPS with `Content-Type: application/json` and a single JSON body. Authenticate with the existing `machine_id` and machine `token` in that body. The machine must be active and own the enabled, deliverable `node_id`. Machine and node checks are read-only. The route has its own receipt and worker. Credentials and query strings are outside the durable diagnostic report.

The following is a complete example. The property tables below define the JSON schema, including types and constraints. Every listed property is required. Each object has `additionalProperties: false`, and each list may be empty. Integers are JSON integer numbers. `active_average` is a JSON number. The request cap is 4 MiB.

```json
{
  "type": "diag.m1.v1",
  "machine_id": 21,
  "token": "fixture-machine-token",
  "node_id": 42,
  "agent_generation": 7,
  "window_start_utc": "2026-11-28T11:00:00Z",
  "window_end_utc": "2026-11-28T11:05:00Z",
  "dropped_total": 3,
  "observed_connections": 9,
  "user_node_rows": [
    {
      "user_id": 10,
      "connections_opened": 8,
      "connections_closed": 6,
      "active_peak": 3,
      "active_average": 1.25,
      "bytes_up": 100,
      "bytes_down": 400,
      "short_connection_count": 3,
      "connect_error_count": 1,
      "observed_seconds": 300,
      "sample_quality": "full",
      "concurrent_source_count": 2,
      "distinct_client_ip_count": 3,
      "client_ip_churn_count": 1
    }
  ],
  "node_auth_rows": [
    {
      "inbound_protocol": "vless",
      "result_class": "policy_close",
      "auth_rejected_count": 1,
      "connections_total": 1
    }
  ],
  "category_rows": [
    {
      "category": "meta",
      "connections": 8,
      "bytes_up": 100,
      "bytes_down": 400,
      "active_users_estimate": 1,
      "asn_table_version": 2
    }
  ]
}
```

| Envelope property | JSON type and meaning |
|---|---|
| `type` | String constant `diag.m1.v1`. |
| `machine_id`, `node_id` | Integers 1–2,147,483,647. Existing machine and panel node identifiers. |
| `token` | Nonempty string up to 255 bytes. Existing machine credential. |
| `agent_generation` | Integer 0–2,147,483,647. See generation rules above and below. |
| `window_start_utc`, `window_end_utc` | Strings in literal `YYYY-MM-DDTHH:MM:SSZ` format, with the window boundaries defined above. Start must fall within the retained UTC partitions. End can be at most five minutes ahead of panel receipt time. Ahead-of-panel windows wait in the inbox until their end. |
| `dropped_total` | Nonnegative integer up to 9,007,199,254,740,991. Agent-lifetime cumulative dropped diagnostic events, persisted by the agent across restarts and reported even in an otherwise empty batch. |
| `observed_connections` | Nonnegative integer up to 9,007,199,254,740,991. Inbound sessions observed by the agent for this report across authenticated and unauthenticated observations, counted once per session in the batch. This and `dropped_total` are the coverage inputs. |
| `user_node_rows` | Array of up to 5,000 authenticated user objects, unique by `user_id`. |
| `node_auth_rows` | Array of up to 96 unauthenticated objects, unique by `(inbound_protocol, result_class)`. |
| `category_rows` | Array of up to six aggregate category objects, unique by `category` and all carrying the same `asn_table_version`. The node is inherited from the envelope and the panel resolves the entry. |

### User-node row

The envelope supplies `window_start_utc`, `window_end_utc`, `node_id`, and `agent_generation` to every `log_user_node_activity_5m` row. Database timestamps use UTC `DATETIME` and the primary key is `(window_start_utc, node_id, user_id)`.

| User field | JSON type and stored definition |
|---|---|
| `user_id` | Integer 1–9,007,199,254,740,991, stored as BIGINT. Authenticated panel account ID. |
| `connections_opened` | Count of authenticated inbound session starts assigned to the window, including starts whose connection setup fails. |
| `connections_closed` | Count of authenticated inbound session endings assigned to the window, including endings of sessions opened in earlier windows. |
| `active_peak` | Highest number of simultaneously active inbound sessions under observation. |
| `active_average` | Time-weighted mean of active inbound sessions during observed time, with at most two fractional digits, at most 999,999.99, and at most `active_peak`. Stored as DECIMAL(8,2). |
| `bytes_up`, `bytes_down` | BIGINT counts of bytes transferred during the window, client to upstream and upstream to client respectively. Each wire field is 0–100,000,000,000,000. |
| `short_connection_count` | Sessions ending this window whose inbound duration from opening to ending is strictly under three seconds. A subset of `connections_closed`. |
| `connect_error_count` | Authenticated session starts that failed connection setup, attributed to the opening window. A subset of `connections_opened`. |
| `observed_seconds` | Integer 1–300. Agent observation time used in the mean. |
| `sample_quality` | String `full` for all 300 seconds with complete observation, or `degraded` for partial time or known incompleteness. |
| `concurrent_source_count` | Peak simultaneous distinct client source IP count for this user's active inbound sessions in this node-window. Bounded by both `active_peak` and `distinct_client_ip_count`. |
| `distinct_client_ip_count` | Number of distinct client source IPs observed for this user-node window, including IPs of active sessions carried in from earlier windows. An IP seen multiple times in the window contributes one. |
| `client_ip_churn_count` | Number of this window's distinct client source IPs absent from the immediately preceding window for the same user and node. Each contributes once at first appearance in the current window. Bounded by `distinct_client_ip_count`. |

Unless specified otherwise, counts in this table are integers 0–4,294,967,295 and stored as unsigned INT where the database supports it. A sparse row needs at least one of opened, closed, peak, or directional bytes above zero. Source-IP counts describe addresses observed at the agent, including shared addresses. The panel receives and stores only these three aggregate counts for source IPs. The counters are contextual and never participate in anomaly rules. Source address membership is transient agent memory for deduplication and the adjacent-window comparison.

### Node-auth row

The envelope supplies `window_start_utc` and `node_id` to each `log_node_auth_5m` row. Its primary key is `(window_start_utc, node_id, inbound_protocol, result_class)`. It has no user dimension or address fields.

| Node-auth field | JSON type and stored definition |
|---|---|
| `inbound_protocol` | String, VARCHAR(16). One of `hysteria`, `vless`, `trojan`, `vmess`, `tuic`, `shadowsocks`, `anytls`, `socks`, `naive`, `http`, `mieru`, `v2ray`, `hysteria2`. |
| `result_class` | String enum. `normal_close` orderly close, `client_abort` client ended prematurely, `idle_timeout` inactivity, `upstream_reset` upstream reset, `dial_fail` connection establishment failed, `policy_close` rejection or closure by policy. These are anonymous outcome classes. |
| `connections_total` | Integer 1–4,294,967,295. Unauthenticated sessions assigned this protocol/outcome in the window. |
| `auth_rejected_count` | Integer 0–`connections_total`. Subset whose authentication was explicitly rejected. |

### Category row

Category data covers authenticated activity in aggregate. Category lists and category tables carry no user identifiers, source / destination addresses, destination ASN hits, domains, ports, DNS questions, SNI, URLs, or payloads. The classifier and its versioned ASN segment table live on the agent. Connections are attributed to their opening window. Category bytes are attributed to their transfer windows, using the same units and time attribution as the user-node rows. The agent accounts for each connection and each byte once across the six categories, using `unclassified` for unresolved observations. The panel preserves supplied totals. Compare the sum of all category rows to entry opened connections and directional bytes for the same window and entry, with a tolerance of 1% per metric.

| Category field | JSON type and stored definition |
|---|---|
| `category` | String enum defined below. |
| `connections` | Aggregate count of authenticated inbound session starts assigned to the category. |
| `bytes_up`, `bytes_down` | Aggregate directional transferred byte counts assigned to the category. |
| `active_users_estimate` | Count of distinct authenticated users active in this category and window, computed agent-side. Only the count is sent. A user can contribute to more than one category. |
| `asn_table_version` | Integer 1–2,147,483,647. Identity of the configured ASN table used to classify the report. The panel stores this supplied value and leaves the original classification unchanged across version changes. |

Category counts are integers 0–9,007,199,254,740,991 on the wire and BIGINT in storage. A report carries one ASN table version, including shape-only and unclassified rows. Category labels represent six disjoint buckets.

| Label | Definition |
|---|---|
| `meta` | Target ASN in the versioned Meta ASN group. |
| `streaming` | Target ASN in the versioned streaming/CDN group **and** the connection shape is long-lived with downstream-dominant bytes. |
| `p2p_shape` | High fan-out across target network segments, high UDP share, and many small packets across directions. Shape is independent of ASN. |
| `gaming` | Long-lived UDP session shape with low byte volume and periodic keepalive activity. |
| `other` | Classified traffic meeting none of the preceding categories. |
| `unclassified` | ASN coverage and shape evidence do not support a category. |

Shared CDNs and encryption make these categories approximate. A large unclassified share is normal. Category data supports aggregate trends and shares at entry scope. It cannot reliably identify a specific application.

### Acknowledgments, retries, and generation ordering

| HTTP | Response `code` | Meaning |
|---|---|---|
| 202 | `QUEUED` | `ack: true`. The validated receipt is stored durably for the diagnostic worker. |
| 200 | `ALREADY_RECEIVED` | `ack: true`. The same normalized report already occupies this node/generation/window. A larger `dropped_total` can advance the receipt's counter. Array order and object property order are immaterial. The first `received_at` is preserved. |
| 409 | `REPORT_CONFLICT` | `ack: false`. This node/generation/window already has different metrics or observed-connection count. The first receipt is authoritative. |
| 401 | `INVALID_MACHINE` | `ack: false`. Invalid machine credentials. |
| 403 | `MACHINE_DISABLED`, `NODE_NOT_DELIVERABLE` | `ack: false`. Inactive machine or node not deliverable to it. |
| 413 | `REPORT_TOO_LARGE` | `ack: false`. Body exceeds the route limit. |
| 415 | `JSON_BODY_REQUIRED` | `ack: false`. JSON content type and a body without query parameters are required. |
| 422 | `INVALID_REPORT` | `ack: false`. Parse, schema, or time validation failed. A field-safe `errors` object may be supplied. |
| 503 | `INBOX_FULL`, `DIAGNOSTIC_STORAGE_UNAVAILABLE` | `ack: false`. Retriable diagnostic backpressure or storage failure. Queue capacity is 512 pending reports by default. |

A successful ACK acknowledges diagnostic receipt only. Drain and rollups happen asynchronously. An agent can retry transport errors or 503 within the retained window and its own bounded buffering policy. A full inbox increments the panel's `refused_reports`; expiry of a pending report increments `expired_reports`. The protocol leaves source-side drop accounting to the agent.

For each node, the earliest accepted window of a generation is its cutover. Before a newer cutover, older generations can backfill their historical windows. At or after a newer cutover, a lower generation is superseded and cannot overwrite or reappear in rollups. If a newer report moves a cutover earlier, affected windows are queued for recomputation. The active read of user facts joins through the receipt in `applied` state on node, window, and generation. A superseded user fact can remain in the raw table until partition expiry if no replacement occupied that slot. Late or displaced user facts which cannot coexist under the raw primary key are retained in their superseded diagnostic receipt until the same cutoff. Node-auth windows are replaced as a single node/window unit when a newer generation supplies that slot. Historical unauthenticated details are cleared from receipts on drain. There is no authenticated attribution for those details.

## Rollup and mark tables

### `log_entry_activity_5m`

Primary key `(window_start_utc, entry_id)`. `entry_id` identifies the LOG-0 entry and `mapping_id` identifies its confirmed LOG-0 mapping at that window start. The join uses `valid_from <= window_start_utc < valid_to`, with NULL `valid_to` for an open interval. It requires a unique effective confirmed mapping for both the backend node and entry, and excludes mappings declared `AMBIGUOUS`. Missing or ambiguous mappings leave entry-level data absent. Diagnostic user-node observations remain available.

| Field | Definition |
|---|---|
| `active_users` | Number of distinct authenticated users with a sparse activity row at this entry/window. |
| `connections_opened` | Sum of those users' opened connections. |
| `active_peak` | Sum of the users' window peaks. An upper bound on the entry's simultaneous peak, since users can peak at different times. |
| `bytes_up`, `bytes_down` | Sums of the users' directional bytes. |
| `fail_ratio` | Sum of `connect_error_count` divided by sum of `connections_opened`. |
| `top5_conn_share` | Sum of the five largest user opened-connection counts divided by total opens. With fewer than five users, includes all users. |
| `top5_bytes_share` | Sum of the five largest user byte totals, ranked by up plus down, divided by total bytes. |

Ratios use DECIMAL(5,4), rounded to four decimal places. A zero denominator yields zero.

### `log_user_node_hourly`

Primary key `(hour_start_utc, node_id, user_id)`. `agent_generation` is the highest generation that contributed to the hour. Active rows from valid historical and current generation intervals may both contribute to an hour spanning a cutover. `active_peak` and `concurrent_source_count` take the hourly maximum of their five-minute values. `active_average` is the observed-seconds-weighted mean of the five-minute averages, rounded to two decimals. `sample_quality` is `full` when the 12 windows are full with 3,600 observed seconds and `degraded` otherwise. `connections_opened`, `connections_closed`, `bytes_up`, `bytes_down`, `short_connection_count`, `connect_error_count`, `observed_seconds`, `distinct_client_ip_count`, and `client_ip_churn_count` are summed. The sum of distinct counts counts IP/window occurrences and is an upper bound on distinct source IPs over the hour.

### `log_baseline_quantiles`

Primary key `(user_id, node_id, bucket)`. `bucket` is a UTC hour-of-week integer 0–167, calculated as `(ISO weekday − 1) × 24 + UTC hour`. Monday 00:00 is bucket 0. Each stored hourly row in the last 30 days of completed hours contributes one sample, including degraded rows. `p50_connections`, `p95_connections`, and `p99_connections` are nearest-rank percentiles of `connections_opened`. `p50_bytes`, `p95_bytes`, and `p99_bytes` are the corresponding percentiles of up plus down bytes. Nearest rank selects the sorted value at one-based index `ceil(p × n)`. `sample_windows` is the number of hourly samples used. `computed_at` is the UTC recompute time. Daily recomputation replaces the snapshot and omits empty buckets.

### `log_entry_category_5m` and `log_entry_category_hourly`

The five-minute primary key is `(window_start_utc, entry_id, mapping_id, category)`. It uses the same effective mapping as entry activity and stores the category fields defined above. The hourly primary key is `(hour_start_utc, entry_id, category)`. Hourly `connections`, `bytes_up`, and `bytes_down` are sums. Hourly `active_users_estimate` is the maximum of the contributing five-minute counts, an approximation for the hour. Hourly `mapping_id` and `asn_table_version` each retain their common value when all contributing windows agree and are NULL for a mixed hour. Each five-minute row keeps its original mapping and version.

### `log_anomaly_marks`

Each row carries the generated BIGINT `id`, detection `window_start_utc`, `rule_key`, `subject_type` (`user_node` or `entry`), `subject_id` (`node_id:user_id` or the decimal entry ID), `observed_value`, nullable `baseline_value` (both DECIMAL(14,4)), and nullable static `note`. MySQL's primary key includes `window_start_utc` for partitioning. The verdict key is `(window_start_utc, rule_key, subject_type, subject_id)`. A reevaluation can replace or remove a verdict and allocate a new ID.

During the first seven days from migration, the system stores the ordinary observations and builds summaries. It emits verdicts only for windows starting at or after the end of that period, including on replay. The threshold constants are in `config/log1.php`. The rules operate on five-minute rows. Historical comparisons use available full five-minute observations from the preceding seven UTC dates. Missing baseline data suppresses the comparative rule. The separate daily hourly summary serves hourly statistical consumers.

| Rule | Condition and stored values |
|---|---|
| `connections_above_median` | Opens exceed 5× the median of the same UTC five-minute slot on the preceding seven dates. Stores opens and their unscaled median. |
| `concurrency_above_p99` | Both this window and its immediate predecessor exceed the current window's historical P99 for active peak across the same UTC hour on the preceding seven dates. The windows must have the same generation. Records the second window's peak and unscaled P99. |
| `short_connection_ratio` | Short closes divided by all closes exceeds 0.80. Stores the ratio and threshold. |
| `connect_error_ratio` | Failed starts divided by all starts exceeds 0.50 in this and the immediately preceding window of the same generation. Records the second window's ratio and threshold. |
| `bytes_above_p99` | Up plus down bytes exceed 3× historical P99 across comparable five-minute samples in the same UTC hour on the preceding seven dates. Stores observed bytes and the unscaled P99 in MiB to fit DECIMAL(14,4). |
| `entry_user_concentration` | The largest single-user share of an entry's opened connections is at least 0.50. Stores the share and threshold at entry scope. |

A zero denominator cannot trigger a ratio rule. Each two-window rule evaluates only adjacent windows with rows for the same subject. The anomaly task writes flag rows and updates its diagnostic work markers. It has no enforcement or user notification side effects.

## Diagnostic infrastructure and retention

| Record | Retention |
|---|---|
| `log_user_node_activity_5m`, `log_node_auth_5m`, `log_entry_activity_5m`, `log_entry_category_5m` | 7 days, UTC daily partitions. |
| `log_user_node_hourly`, `log_entry_category_hourly`, `log_anomaly_marks` | 30 days, UTC daily partitions. |
| `log_baseline_quantiles` | One snapshot from the rolling 30-day cohort. Stale snapshot rows are removed by recompute or cleanup of `computed_at`. |
| `log_m1_inbox` | Same 7-day cutoff as its time window, including receipt metadata and any superseded user rows. |
| `log_m1_generations`, `log_m1_state` | Persistent cutover and operational metadata. |

`log_m1_inbox` stores its generated `id`, report key `(node_id, agent_generation, window_start_utc)`, first `received_at`, normalized metric `digest`, `dropped_total`, `observed_connections`, `categories` (normalized category rows), `report_rows` (allowlisted pending facts or superseded user rows), `status` (`pending`, `applied`, `superseded`, `expired`), and the `rollup_pending` and `mark_pending` work flags. Applied receipts clear the queued user and auth payload. Superseded receipts retain displaced user rows where needed. `log_m1_generations` stores `node_id`, `agent_generation`, and `first_window_utc`. Singleton `log_m1_state` stores `id`, learning `started_at`, `pending_count`, cumulative `refused_reports` and `expired_reports`, `cleanup_status` (`idle`, `running`, `ok`, `failed`), `cleanup_started_at`, and `cleanup_finished_at`. All diagnostic times in these tables are UTC.

On MySQL, a daily partition expires once its entire UTC day is outside the retention horizon. The boundary day is kept until the next UTC midnight, so records can remain visible for up to one extra partial day. Daily ranges are provisioned ahead of time and any remaining future rows are routed to a `p_future` partition. Cleanup splits future daily partitions out of it and drops expired partitions using `DROP PARTITION`. SQLite uses the same UTC day cutoff with row deletes.

`log1:drain`, `log1:maintain rollup`, and `log1:maintain anomalies` run every minute. The baseline and retention tasks run daily at 00:10 and 00:20 UTC, respectively. `log1:maintain status` reports the last cleanup result, pending and dropped-report counts, and the latest daily partition per MySQL table. To rederive a retained entry window after a LOG-0 mapping correction, run `log1:maintain rollup --window=YYYY-MM-DDTHH:MM:00Z` with the original UTC start. CLI task exit status is nonzero on a failed run.

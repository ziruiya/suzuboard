-- =====================================================================
-- AUTOHEAL P-09 — dedicated least-privilege DB identities (H1 gate)
-- Batch: WS-P09EVID (2026-12-06), branch fix/autoheal-p09-20261206
--
-- Authority: AUTOHEAL H1 admission standard frozen 2026-11-30
-- (GPT thread 6b0afd7b, markers autoheal-h1-preplan-20261130 /
-- autoheal-h1-preplan-freeze-20261130), section 2 DB_IDENTITY:
-- four identities (runtime / maintenance / migration / executor),
-- per-category grant matrix, GRANT-01..GRANT-10 evidence set.
-- Full text: deployment-side AUTOHEAL H1 preplan record, section 2
-- (held by the deploy coordinator; not stored in this repository).
--
-- THIS SCRIPT IS APPLIED AT DEPLOY TIME ONLY (by the coordinator).
-- It contains NO plaintext password: the deploy step substitutes the
-- token __AUTOHEAL_RUNTIME_PASSWORD__ (and, if the optional
-- maintenance section is enabled, __AUTOHEAL_MAINTENANCE_PASSWORD__)
-- from the deployment environment / secret store, e.g.:
--   sed -e "s/__AUTOHEAL_RUNTIME_PASSWORD__/$AUTOHEAL_DB_PASSWORD/g" \
--       database/autoheal-p09-grants.sql | mysql -u <admin> <panel_db>
-- If a token is left unsubstituted this script NOW FAILS CLOSED BY
-- ITSELF: the placeholder guard in section 0 below runs inside MySQL
-- before any CREATE USER and SIGNALs an error that aborts execution
-- (F-D-01-01). The deploy wrapper SHOULD still grep for '__AUTOHEAL'
-- and abort when any token remains, but that is now defence in depth,
-- not the only check.
--
-- Placeholders to set at deploy time (documented, not secrets):
--   __PANEL_DB__        panel database name (same DB the panel uses)
--   __APP_HOST__        host the panel app connects FROM as seen by
--                       MySQL (e.g. the docker bridge / app host). The
--                       runtime identity is host-scoped on purpose:
--                       credential use from any other host is refused.
--
-- Idempotency & rotation: CREATE USER IF NOT EXISTS + GRANT are
-- idempotent, but CREATE USER IF NOT EXISTS alone does NOT rotate
-- an existing account's password or host. Each CREATE below is
-- therefore paired with an ALTER USER ... IDENTIFIED BY using the
-- same substituted token: re-running this script DOES apply the
-- currently substituted password to existing accounts (that is the
-- rotation path), while a changed __APP_HOST__ still requires
-- creating the new host-scoped account (the CREATE statements do
-- that; retire the old host entry operationally).
-- Re-running does NOT remove extra privileges granted out of band;
-- the REVOKE block at the end re-asserts the frozen negative space
-- (no DELETE for runtime anywhere, no writes outside autoheal_*,
-- no DDL / GRANT OPTION) and is safe to re-run.
-- =====================================================================

-- ---------------------------------------------------------------------
-- 0. PLACEHOLDER GUARD (F-D-01-01) — this script aborts ITSELF, inside
--    MySQL, if any deploy-time token below is still unsubstituted.
--    The would-be values are first captured into session variables;
--    sed substitution (see header) rewrites the SET literals AND every
--    other occurrence, so an unsubstituted run leaves the literal
--    token text in the variables. The expected token strings are built
--    with CONCAT() from fragments on purpose: the full token text must
--    NOT appear in the comparisons, otherwise sed would rewrite the
--    expectation as well and the guard could never fire.
--    SIGNAL makes the mysql client abort the script at this point,
--    before any CREATE USER / GRANT is reached.
-- ---------------------------------------------------------------------
SET @autoheal_runtime_password     := '__AUTOHEAL_RUNTIME_PASSWORD__';
SET @autoheal_maintenance_password := '__AUTOHEAL_MAINTENANCE_PASSWORD__';
SET @autoheal_panel_db             := '__PANEL_DB__';
SET @autoheal_app_host             := '__APP_HOST__';

DROP PROCEDURE IF EXISTS `autoheal_assert_placeholders_substituted`;
DELIMITER $$
CREATE PROCEDURE `autoheal_assert_placeholders_substituted`()
BEGIN
    IF @autoheal_runtime_password = CONCAT('__AUTOHEAL', '_RUNTIME_PASSWORD__')
        OR @autoheal_maintenance_password = CONCAT('__AUTOHEAL', '_MAINTENANCE_PASSWORD__')
        OR @autoheal_panel_db = CONCAT('__PANEL', '_DB__')
        OR @autoheal_app_host = CONCAT('__APP', '_HOST__')
        OR @autoheal_runtime_password LIKE '%AUTOHEAL%'
        OR @autoheal_maintenance_password LIKE '%AUTOHEAL%' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'autoheal grants: placeholder token not substituted, aborting';
    END IF;
END$$
DELIMITER ;
CALL `autoheal_assert_placeholders_substituted`();
DROP PROCEDURE IF EXISTS `autoheal_assert_placeholders_substituted`;

-- ---------------------------------------------------------------------
-- 1. autoheal_runtime — the ONLY identity the AUTOHEAL runtime uses.
--    Per the frozen matrix (h1-reply.txt §2.1):
--      registry / edges / health : SELECT, INSERT, UPDATE
--      raw observations          : SELECT, INSERT        (no UPDATE)
--      judgement records         : SELECT, INSERT        (no UPDATE)
--      probe plans / results     : SELECT, INSERT, UPDATE
--      root events / impact      : SELECT, INSERT, UPDATE (duty-scoped;
--                                  state-transition legality is enforced
--                                  by the H1a transaction layer, not SQL)
--      transaction ledger        : SELECT, INSERT, UPDATE on the
--                                  state-progression columns ONLY
--      step history / audit      : SELECT, INSERT        (immutable)
--      config snapshot index     : SELECT, INSERT
--      DELETE                    : NOWHERE (retention is maintenance's)
--      DDL / GRANT OPTION        : NOWHERE
-- ---------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'autoheal_runtime'@'__APP_HOST__'
    IDENTIFIED BY '__AUTOHEAL_RUNTIME_PASSWORD__';
-- Rotation on re-run: CREATE USER IF NOT EXISTS leaves an existing
-- account's password untouched, so apply the substituted token
-- explicitly (F-D-01-04).
ALTER USER 'autoheal_runtime'@'__APP_HOST__'
    IDENTIFIED BY '__AUTOHEAL_RUNTIME_PASSWORD__';

-- 1a. Registry & dependency edges (资产注册、依赖关系): S/I/U
GRANT SELECT, INSERT, UPDATE ON `__PANEL_DB__`.`autoheal_objects`
    TO 'autoheal_runtime'@'__APP_HOST__';
GRANT SELECT, INSERT, UPDATE ON `__PANEL_DB__`.`autoheal_object_edges`
    TO 'autoheal_runtime'@'__APP_HOST__';

-- 1b. Health & recovery state (健康状态、恢复状态): S/I/U
GRANT SELECT, INSERT, UPDATE ON `__PANEL_DB__`.`autoheal_health_states`
    TO 'autoheal_runtime'@'__APP_HOST__';

-- 1c. Raw observations (原始观测): S/I only — history is append-only
GRANT SELECT, INSERT ON `__PANEL_DB__`.`autoheal_observations`
    TO 'autoheal_runtime'@'__APP_HOST__';
GRANT SELECT, INSERT ON `__PANEL_DB__`.`autoheal_external_events`
    TO 'autoheal_runtime'@'__APP_HOST__';

-- 1d. Judgement records (判定记录): S/I only
GRANT SELECT, INSERT ON `__PANEL_DB__`.`autoheal_evaluations`
    TO 'autoheal_runtime'@'__APP_HOST__';

-- 1e. Probe plans & result state (探针计划及结果状态): S/I/U
GRANT SELECT, INSERT, UPDATE ON `__PANEL_DB__`.`autoheal_probe_runs`
    TO 'autoheal_runtime'@'__APP_HOST__';

-- 1f. Root-cause events & impact estimates (根因事件、影响估算): S/I/U
GRANT SELECT, INSERT, UPDATE ON `__PANEL_DB__`.`autoheal_root_events`
    TO 'autoheal_runtime'@'__APP_HOST__';
GRANT SELECT, INSERT, UPDATE ON `__PANEL_DB__`.`autoheal_root_event_objects`
    TO 'autoheal_runtime'@'__APP_HOST__';
GRANT SELECT, INSERT, UPDATE ON `__PANEL_DB__`.`autoheal_impact_estimates`
    TO 'autoheal_runtime'@'__APP_HOST__';

-- 1g. Transaction ledger (事务主账本): S/I + UPDATE restricted to the
--     state-progression columns (status / result / updated_at).
GRANT SELECT, INSERT ON `__PANEL_DB__`.`autoheal_sim_transactions`
    TO 'autoheal_runtime'@'__APP_HOST__';
GRANT UPDATE (status, result, updated_at)
    ON `__PANEL_DB__`.`autoheal_sim_transactions`
    TO 'autoheal_runtime'@'__APP_HOST__';

-- 1h. Audit trail (动作审计记录): S/I only — immutable within retention
GRANT SELECT, INSERT ON `__PANEL_DB__`.`autoheal_shadow_audit`
    TO 'autoheal_runtime'@'__APP_HOST__';

-- 1i. System checks & credential checks: S/I/U (status bookkeeping of
--     AUTOHEAL's own check rows; written via ShadowAudit guard)
GRANT SELECT, INSERT, UPDATE ON `__PANEL_DB__`.`autoheal_system_checks`
    TO 'autoheal_runtime'@'__APP_HOST__';
GRANT SELECT, INSERT, UPDATE ON `__PANEL_DB__`.`autoheal_credential_checks`
    TO 'autoheal_runtime'@'__APP_HOST__';

-- 1j. Alerts (AUTOHEAL's own notification ledger): S/I/U
GRANT SELECT, INSERT, UPDATE ON `__PANEL_DB__`.`autoheal_alerts`
    TO 'autoheal_runtime'@'__APP_HOST__';

-- 1k. Config snapshot index (配置快照索引 — cert registry): S/I +
--     UPDATE on the check bookkeeping columns only
GRANT SELECT, INSERT ON `__PANEL_DB__`.`autoheal_cert_registry`
    TO 'autoheal_runtime'@'__APP_HOST__';
GRANT UPDATE (expires_at, source, last_checked_at, updated_at)
    ON `__PANEL_DB__`.`autoheal_cert_registry`
    TO 'autoheal_runtime'@'__APP_HOST__';

-- 1l. SC-02 correction audit ledger (migration 2026_12_06_000001):
--     SELECT, INSERT only - append-only audit written by
--     autoheal:sc02-remediate via ShadowAudit::insert. No UPDATE /
--     DELETE: correction rows are immutable evidence. Added by the
--     R-05 grants fix (GRANT-BLOCKER-2, WS-R05: without this grant
--     SC-02 fails with 1142 INSERT denied on autoheal_corrections).
GRANT SELECT, INSERT ON `__PANEL_DB__`.`autoheal_corrections`
    TO 'autoheal_runtime'@'__APP_HOST__';

-- ---------------------------------------------------------------------
-- 2. Business read-only surface for the runtime identity (frozen
--    matrix §2.2): column-level SELECT on exactly the sources AUTOHEAL
--    reads. Authentication secrets are EXCLUDED by construction:
--    v2_server_machine.token, v2_server.protocol_settings / code,
--    v2_user password/token/uuid columns are NOT in any list below.
--    NOTE for this batch: panel code keeps business reads on the
--    default connection (read-only usage); these grants are the
--    least-privilege ceiling for the dedicated identity and take
--    effect for any future read migration without widening.
-- ---------------------------------------------------------------------
-- Machines (ID, lifecycle, last heartbeat, runtime status)
GRANT SELECT (id, name, is_active, last_seen_at, load_status, created_at, updated_at)
    ON `__PANEL_DB__`.`v2_server_machine` TO 'autoheal_runtime'@'__APP_HOST__';
-- Nodes (ID, machine ownership, protocol type, ports, enable flags)
GRANT SELECT (id, type, parent_id, machine_id, group_ids, route_ids, name,
              host, port, server_port, `show`, enabled, created_at, updated_at)
    ON `__PANEL_DB__`.`v2_server` TO 'autoheal_runtime'@'__APP_HOST__';
-- Relay rules (rule ID, owning machine, target identity, enabled state)
GRANT SELECT (id, rule_code, machine_id, name, transport, listen_ip, listen_port,
              target_type, target_node_id, target_port, target_resolve_mode,
              enabled, created_at, updated_at)
    ON `__PANEL_DB__`.`suzu_relay_rules` TO 'autoheal_runtime'@'__APP_HOST__';
-- LOG-0 entry registry & mapping confidence
GRANT SELECT (entry_id, provider, entry_key, hostname, kind, shared_flag,
              config_version, created_at, updated_at)
    ON `__PANEL_DB__`.`log_entries` TO 'autoheal_runtime'@'__APP_HOST__';
GRANT SELECT (mapping_id, entry_id, entry_ip, ingress_port, relay_rule_id,
              backend_node_id, backend_port, valid_from, valid_to, provenance,
              mapping_confidence, created_at)
    ON `__PANEL_DB__`.`log_entry_mappings` TO 'autoheal_runtime'@'__APP_HOST__';
GRANT SELECT (id, entry_id, resolved_ip, ip_family, resolver, first_seen_at,
              last_seen_at, source)
    ON `__PANEL_DB__`.`log_entry_dns_history` TO 'autoheal_runtime'@'__APP_HOST__';
GRANT SELECT (id, entry_id, probe_point, checked_at, received_at, target_ip,
              dns_state, tcp_state, handshake_state, loss_pct, rtt_ms, error_class)
    ON `__PANEL_DB__`.`log_probe_results` TO 'autoheal_runtime'@'__APP_HOST__';
-- LOG-1 activity projection (node + de-dup user identifiers only)
GRANT SELECT (window_start_utc, window_end_utc, node_id, user_id, agent_generation)
    ON `__PANEL_DB__`.`log_user_node_activity_5m` TO 'autoheal_runtime'@'__APP_HOST__';
-- User<->node assignment (de-dup estimation): NO GRANT issued.
-- The table v2_server_user does NOT exist in the production schema
-- (verified WS-R05 2026-12-06: 127 tables, no such table; the
-- user<->node relation is carried by v2_server.group_ids, already
-- granted above). Its only code reader, ImpactEstimator, guards
-- with Schema::hasTable() and falls back when the table is absent.
-- The phantom GRANT that stood here aborted this script with
-- ERROR 1146 (GRANT-BLOCKER-1, WS-R05) before the REVOKE block and
-- the maintenance section could run; removed by the R-05 grants fix.
-- De-dup estimation reads log_user_node_activity_5m (granted above).
-- Patrol account (uid 429) validity ONLY: existence / banned / expiry.
-- No email, password, token or uuid columns are granted.
GRANT SELECT (id, banned, expired_at)
    ON `__PANEL_DB__`.`v2_user` TO 'autoheal_runtime'@'__APP_HOST__';

-- ---------------------------------------------------------------------
-- 3. Negative-space re-assertion (idempotent): runtime must never hold
--    DELETE anywhere in this DB, nor any write outside autoheal_*.
--    (REVOKE of a privilege the user does not hold is a no-op warning
--    on MySQL 8 when issued per-table; the deploy wrapper may ignore
--    "no such grant" warnings for this block only.)
-- ---------------------------------------------------------------------
REVOKE DELETE ON `__PANEL_DB__`.`autoheal_objects` FROM 'autoheal_runtime'@'__APP_HOST__';
REVOKE DELETE ON `__PANEL_DB__`.`autoheal_object_edges` FROM 'autoheal_runtime'@'__APP_HOST__';
REVOKE DELETE ON `__PANEL_DB__`.`autoheal_health_states` FROM 'autoheal_runtime'@'__APP_HOST__';
REVOKE DELETE ON `__PANEL_DB__`.`autoheal_probe_runs` FROM 'autoheal_runtime'@'__APP_HOST__';
REVOKE DELETE ON `__PANEL_DB__`.`autoheal_root_events` FROM 'autoheal_runtime'@'__APP_HOST__';
REVOKE DELETE ON `__PANEL_DB__`.`autoheal_root_event_objects` FROM 'autoheal_runtime'@'__APP_HOST__';
REVOKE DELETE ON `__PANEL_DB__`.`autoheal_impact_estimates` FROM 'autoheal_runtime'@'__APP_HOST__';
REVOKE DELETE ON `__PANEL_DB__`.`autoheal_sim_transactions` FROM 'autoheal_runtime'@'__APP_HOST__';
REVOKE DELETE ON `__PANEL_DB__`.`autoheal_system_checks` FROM 'autoheal_runtime'@'__APP_HOST__';
REVOKE DELETE ON `__PANEL_DB__`.`autoheal_credential_checks` FROM 'autoheal_runtime'@'__APP_HOST__';
REVOKE DELETE ON `__PANEL_DB__`.`autoheal_alerts` FROM 'autoheal_runtime'@'__APP_HOST__';
REVOKE DELETE ON `__PANEL_DB__`.`autoheal_cert_registry` FROM 'autoheal_runtime'@'__APP_HOST__';
-- F-D-01-02: the five autoheal_* tables below were granted to runtime
-- above (SELECT/INSERT or SELECT/INSERT/UPDATE) but were missing from
-- this REVOKE list, so an out-of-band DELETE grant on them would have
-- survived this negative-space re-assertion.
REVOKE DELETE ON `__PANEL_DB__`.`autoheal_observations` FROM 'autoheal_runtime'@'__APP_HOST__';
REVOKE DELETE ON `__PANEL_DB__`.`autoheal_external_events` FROM 'autoheal_runtime'@'__APP_HOST__';
REVOKE DELETE ON `__PANEL_DB__`.`autoheal_evaluations` FROM 'autoheal_runtime'@'__APP_HOST__';
REVOKE DELETE ON `__PANEL_DB__`.`autoheal_shadow_audit` FROM 'autoheal_runtime'@'__APP_HOST__';
REVOKE DELETE ON `__PANEL_DB__`.`autoheal_corrections` FROM 'autoheal_runtime'@'__APP_HOST__';

-- =====================================================================
-- 4. autoheal_maintenance — ENABLED by R-03 (GPT SC review 2026-12-06).
--    Runtime-compatibility audit found DELETE on scheduled runtime
--    paths: ObjectRegistry::syncEdges() deletes stale registry edges
--    inside the every-5-minutes autoheal:sync, and
--    SystemChecks::retention() (autoheal:maintain retention, daily)
--    deletes expired observations/evaluations. Both go through
--    ShadowAudit::deleteWhere(), which R-03 routes to this identity
--    via the `autoheal_maintenance` connection (AUTOHEAL_MAINT_DB_*).
--    The runtime identity keeps NO DELETE anywhere.
--    Scope is the frozen matrix section 2.3 whitelist only: retention
--    tables + registry edges. Audit rows are never DELETED by this
--    identity; it only INSERTs the delete_bulk audit row that
--    ShadowAudit::deleteWhere() writes atomically with the delete
--    (end-of-retention audit archival remains a separately authorised
--    operation per frozen matrix section 2.3).
-- ---------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'autoheal_maintenance'@'__APP_HOST__'
    IDENTIFIED BY '__AUTOHEAL_MAINTENANCE_PASSWORD__';
-- Rotation on re-run: same ALTER USER pairing as the runtime
-- identity above (F-D-01-04).
ALTER USER 'autoheal_maintenance'@'__APP_HOST__'
    IDENTIFIED BY '__AUTOHEAL_MAINTENANCE_PASSWORD__';
GRANT SELECT, DELETE ON `__PANEL_DB__`.`autoheal_observations`
    TO 'autoheal_maintenance'@'__APP_HOST__';
GRANT SELECT, DELETE ON `__PANEL_DB__`.`autoheal_evaluations`
    TO 'autoheal_maintenance'@'__APP_HOST__';
-- F-D-01-03: maintenance previously held full DML (SELECT, INSERT,
-- UPDATE, DELETE) on autoheal_objects / autoheal_object_edges, beyond
-- the section 2.3 whitelist (retention tables + registry edges).
-- Ground truth (code): the ONLY maintenance-connection write path is
-- ShadowAudit::deleteWhere(), whose call sites delete from
-- autoheal_object_edges (ObjectRegistry::syncEdges),
-- autoheal_observations and autoheal_evaluations
-- (SystemChecks::retention) and INSERT the audit row into
-- autoheal_shadow_audit. Object/edge INSERT and UPDATE always run on
-- the runtime connection (ShadowAudit::insert()/update()), never on
-- the maintenance connection, so INSERT/UPDATE are removed here;
-- SELECT, DELETE is retained so deleteWhere() keeps working.
GRANT SELECT, DELETE ON `__PANEL_DB__`.`autoheal_objects`
    TO 'autoheal_maintenance'@'__APP_HOST__';
GRANT SELECT, DELETE ON `__PANEL_DB__`.`autoheal_object_edges`
    TO 'autoheal_maintenance'@'__APP_HOST__';
GRANT SELECT, INSERT ON `__PANEL_DB__`.`autoheal_shadow_audit`
    TO 'autoheal_maintenance'@'__APP_HOST__';
-- =====================================================================

-- ---------------------------------------------------------------------
-- 5. NOT created here (by design):
--    - autoheal_migration: schema changes keep running through the
--      existing deploy pipeline identity; a dedicated migration user
--      is provisioned by the deployment step that first needs it.
--    - autoheal_executor: H1b-only; does not exist before H1b admission.
--    Creating either early would widen the live credential surface
--    against the frozen standard.
--
-- 6. Panel main identity dependency note (回收主身份对 autoheal 表依赖):
--    After this script is applied AND the panel is redeployed with
--    AUTOHEAL_DB_* pointing at autoheal_runtime, the panel MAIN
--    identity's privileges on autoheal_* tables are no longer used by
--    any AUTOHEAL code path (all autoheal_* reads/writes in
--    app/Services/Autoheal, app/Console/Commands/Autoheal* and the
--    LOG-0 ingest controller go through the `autoheal` connection).
--    Revoking the main identity's autoheal_* grants is a SEPARATE,
--    post-verification deploy step (after GRANT-01/02 readback on the
--    runtime identity and one full shadow cycle on the dedicated
--    identity), because the main identity also serves migrations and
--    non-AUTOHEAL panel features. Do NOT revoke in the same change
--    window as first enablement; rollback = clear AUTOHEAL_DB_* and
--    redeploy (runtime falls back to the default connection, and the
--    P-09 dedicated check reports FAIL until the dedicated identity
--    is restored — fallback is availability, never silent privilege).
--
-- 7. Evidence readback after applying (GRANT-01 / GRANT-02):
--    SELECT CURRENT_USER();  -- as autoheal_runtime, from the app host
--    SHOW GRANTS FOR 'autoheal_runtime'@'__APP_HOST__';
-- =====================================================================

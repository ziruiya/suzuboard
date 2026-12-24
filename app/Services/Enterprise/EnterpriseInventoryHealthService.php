<?php

namespace App\Services\Enterprise;

use App\Models\EnterpriseInventoryAlert;
use App\Models\EnterpriseInventoryKit;
use App\Models\EnterpriseInventoryLog;
use App\Models\EnterpriseInventoryNode;
use App\Models\EnterpriseInventoryRule;
use App\Models\EnterprisePurpose;
use App\Models\Server;
use App\Models\User;
use App\Services\ServerService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Kit verification (SB-ENT-INV-01): content correctness from panel data,
 * reachability through the KitProbe edge. A kit enters READY only after
 * three consecutive full passes; a READY kit that fails three consecutive
 * checks is quarantined.
 *
 * Full-mode tunnel probes run under the probe identity, whose kit-group
 * membership the landing agents only pick up on their next user pull
 * (~60 s cycle). Probing immediately after the group change therefore
 * reports the sync lag as a tunnel failure (v1.3.7 acceptance: a probe
 * 75 s after the group change passed both nodes cleanly). The probe
 * section retries with bounded backoff while the probe user stays in
 * the kit group — the same doctrine as delivery verification (v1.3.5) —
 * and only the exhausted final attempt is recorded as a health result,
 * so a lagging first attempt never counts as a kit failure.
 */
class EnterpriseInventoryHealthService
{
    /** Historical default; the live value comes from config (F-P-19-01). */
    public const PROBE_EMAIL = 'enterprise-probe@suzu.internal';

    private function probeEmail(): string
    {
        // F-P-19-01: the probe identity mailbox (including its
        // deployment-specific internal domain) is a deployment
        // parameter (config suzu_enterprise.probe_email /
        // SUZU_ENT_PROBE_EMAIL), not a source literal, so the source
        // tree and its fingerprints no longer identify the deployment.
        return (string) config('suzu_enterprise.probe_email', self::PROBE_EMAIL);
    }

    public function __construct(
        private KitProbe $probe,
        private EnterpriseInventoryService $inventory,
    ) {
    }

    /** The dedicated probe identity (V07: never the patrol account 429). */
    public function probeUser(): User
    {
        // F-P-19-02: the probe identity's uuid/token are REAL subscription
        // credentials (verifyDelivery compares node passwords against the
        // uuid), so a permanent 1 TiB / 5-year account is a standing
        // high-value credential if it ever leaks. The probe only ever
        // fetches generate_204 responses, so its quota is capped at a
        // small operational allowance and its credentials live on a
        // short rolling TTL: every probeUser() call converges an existing
        // account back inside the cap, and when the credential window
        // runs down (expired, missing, or < 24 h left) the uuid/token are
        // ROTATED and the window renewed — no code path may widen the
        // account back beyond the configured cap/TTL.
        $cap = max(1, (int) config('suzu_enterprise.probe_transfer_enable_bytes', 10 * 1024 * 1024));
        $ttlDays = max(1, (int) config('suzu_enterprise.probe_credential_ttl_days', 7));
        $user = User::where('email', $this->probeEmail())->first();
        if (!$user) {
            // D-P1-18: system-internal probe identity; privileged fields are
            // written via forceCreate() (the create-form of forceFill()).
            return User::forceCreate([
                'email' => $this->probeEmail(),
                'password' => bcrypt(Str::random(48)),
                'uuid' => Str::uuid()->toString(),
                'token' => Str::random(32),
                'transfer_enable' => $cap,
                'expired_at' => now()->addDays($ttlDays)->timestamp,
                'banned' => 0,
                'is_admin' => 0,
            ]);
        }
        $dirty = false;
        if ((int) $user->transfer_enable > $cap) {
            $user->transfer_enable = $cap;
            $dirty = true;
        }
        if ($user->expired_at === null
            || (int) $user->expired_at < now()->addDay()->timestamp
            || (int) $user->expired_at > now()->addDays($ttlDays)->timestamp) {
            // Rotate when the window is missing, running down (< 24 h
            // left), or LONGER than policy (a legacy multi-year expiry:
            // its credentials were minted under the old standing-account
            // regime and are retired on first sight).
            $user->uuid = Str::uuid()->toString();
            $user->token = Str::random(32);
            $user->expired_at = now()->addDays($ttlDays)->timestamp;
            $user->u = 0;
            $user->d = 0;
            $dirty = true;
        }
        if ($dirty) {
            $user->save();
        }
        return $user;
    }

    /**
     * Verify a stock kit. $mode = 'full' (content + TCP + through-tunnel
     * 204/exit) or 'light' (content + TCP only).
     *
     * @return array{ok: bool, checks: array<int, array{name: string, ok: bool, detail: string}>}
     */
    public function verifyKit(EnterpriseInventoryKit $kit, string $mode = 'full', bool $manageTransitions = true): array
    {
        $result = $this->probeKit($kit, $mode);
        return $this->recordResult($kit, $mode, $result['checks'], $manageTransitions, (bool) ($result['deferred'] ?? false));
    }

    /**
     * Run the verification probes WITHOUT writing any health truth
     * (ENT-R1-R2 M-5-R1): no probe timestamps, no fail counters, no
     * health pass/fail logs, no transitions. The recovery state
     * machine uses this path — a round whose result later turns out
     * stale must not have polluted the kit's health record; the
     * recovery service writes the health truth itself, inside its
     * protected commit transaction, via recordRecoveryResult(), and
     * only for results that are actually committed.
     *
     * ENT-PROBE-01: if the probe-identity lock cannot be acquired,
     * the result carries 'deferred' => true (ok=false, but neither a
     * pass nor a health failure) — see the LockTimeoutException
     * branch below.
     *
     * @return array{ok: bool, checks: array, deferred?: bool}
     */
    public function probeKit(EnterpriseInventoryKit $kit, string $mode = 'full'): array
    {
        $checks = [];
        $nodes = $kit->nodes()->with('server')->get();
        if ($nodes->count() !== 2) {
            $checks[] = ['name' => 'kit_nodes', 'ok' => false, 'detail' => 'kit must have exactly 2 nodes, has ' . $nodes->count()];
            return ['ok' => false, 'checks' => $checks];
        }

        foreach ($nodes as $invNode) {
            $checks = array_merge($checks, $this->contentChecks($kit, $invNode));
        }

        $probeUser = $this->probeUser();
        // Retries only make sense in full mode: light checks (content +
        // TCP) do not depend on the probe identity's group membership.
        $backoff = $mode === 'full'
            ? array_map('intval', (array) config('suzu_enterprise.health_verify_backoff_seconds', [20, 40, 60, 90]))
            : [];
        $maxAttempts = count($backoff) + 1;
        // The probe-user lock must outlive the whole retry window,
        // otherwise a concurrent verifier could steal the identity
        // mid-verification and restore a stale group under us.
        $lock = Cache::lock('enterprise-probe-user', 120 + array_sum($backoff) + 120);
        try {
            $lock->block(30);
            $originalGroup = $probeUser->group_id;
            $probeUser->group_id = $kit->stock_group_id;
            $probeUser->save();
            try {
                $probeChecks = [];
                for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                    $probeChecks = $this->probeNodes($kit, $nodes, $probeUser, $mode);
                    if (collect($probeChecks)->every(fn($c) => $c['ok'])) {
                        break;
                    }
                    if ($attempt < $maxAttempts) {
                        $delay = (int) ($backoff[$attempt - 1] ?? 0);
                        EnterpriseInventoryLog::record($kit->id, 'health.verify.retry', "health verification attempt {$attempt}/{$maxAttempts} failed; retrying in {$delay}s (agent sync may lag)");
                        if ($delay > 0) {
                            sleep($delay);
                        }
                    }
                }
                $checks = array_merge($checks, $probeChecks);
            } finally {
                $probeUser->group_id = $originalGroup;
                $probeUser->save();
                $probeUser->refresh();
                if ((int) $probeUser->group_id !== (int) $originalGroup) {
                    $probeUser->group_id = $originalGroup;
                    $probeUser->save();
                    EnterpriseInventoryLog::record($kit->id, 'health.probe_group_restore_failed', 'probe user group restore did not read back after verification; re-applied');
                }
            }
        } catch (LockTimeoutException $e) {
            // ENT-PROBE-01: probe-identity lock contention is an
            // infrastructure DEFERRAL, not a health result — the probe
            // never ran, so the verification must count neither as a
            // PASS nor as a FAIL. (In ENT-R3, concurrent recovery
            // drivers recorded four probe_lock FAILs against kits
            // whose checks had never executed; one real failure plus
            // lock noise could then quarantine a healthy kit, and a
            // recovery episode died on contention alone.) The mutex
            // itself is unchanged; the contention is audited on the
            // kit log and the caller decides when to retry — patrol
            // writes no health truth for a deferred round and the
            // recovery machine finalizes the attempt as DEFERRED
            // with the episode left open.
            EnterpriseInventoryLog::record($kit->id, 'health.probe_deferred', 'probe identity busy (lock contention); verification deferred: ' . $e->getMessage());
            $checks[] = ['name' => 'probe_lock', 'ok' => false, 'classification' => 'infrastructure', 'detail' => 'probe identity lock contention; verification deferred (not a health result)'];
            return ['ok' => false, 'deferred' => true, 'checks' => $checks];
        } catch (\Throwable $e) {
            // F-P-19-03: a REAL execution error (DB failure, code error)
            // is not lock contention. It gets its own check name and
            // classification plus a kit-log event, so post-hoc log
            // analysis can tell "never ran (deferred)" apart from
            // "ran and blew up" — previously both wore 'probe_lock'.
            EnterpriseInventoryLog::record($kit->id, 'health.probe_error', 'verification execution error: ' . $e->getMessage());
            $checks[] = ['name' => 'probe_error', 'ok' => false, 'classification' => 'error', 'detail' => $e->getMessage()];
        } finally {
            $lock->release();
        }

        return ['ok' => collect($checks)->every(fn($c) => $c['ok']), 'checks' => $checks];
    }

    /**
     * Persist the health truth of a COMMITTED recovery round
     * (ENT-R1-R2 M-5-R1). Same fact fields recordResult() writes —
     * probe timestamps, freshness window, fail counter — but under
     * recovery-specific log events (patrol streak logic never counts
     * recovery rounds) and with NO transitions ever: the recovery
     * service owns every state decision for episode kits. Called by
     * the recovery service inside its commit transaction, after the
     * episode/status/assignment re-verification has passed.
     */
    public function recordRecoveryResult(EnterpriseInventoryKit $kit, array $result): void
    {
        if (($result['deferred'] ?? false) === true) {
            // ENT-PROBE-01 (defense in depth): a deferred round
            // carries no health truth at all. The recovery service
            // finalizes such attempts as DEFERRED without calling
            // this; if one ever arrives here, write nothing.
            return;
        }
        $ok = (bool) ($result['ok'] ?? false);
        $kit->last_probe_at = now();
        if ($ok) {
            $kit->last_probe_ok_at = now();
            $kit->health_fail_count = 0;
            $kit->last_full_probe_at = now();
            $kit->verify_expires_at = now()->addHours(24);
        } else {
            $kit->health_fail_count = (int) $kit->health_fail_count + 1;
        }
        $kit->save();
        EnterpriseInventoryLog::record($kit->id, $ok ? 'health.full.recovery_pass' : 'health.full.recovery_fail', json_encode($result['checks'] ?? []));
    }

    /**
     * One probe attempt over both kit nodes under the probe identity
     * (which the caller has already grouped into the kit). TCP first,
     * then — in full mode — the through-tunnel 204 and exit-IP checks.
     *
     * @return array<int, array{name: string, ok: bool, detail: string}>
     */
    private function probeNodes(EnterpriseInventoryKit $kit, iterable $nodes, User $probeUser, string $mode): array
    {
        $checks = [];
        foreach ($nodes as $invNode) {
            $host = $invNode->dns_alias ?: ($invNode->server?->host ?? '');
            $tcpOk = $host && $this->probe->tcpReachable($host, (int) $invNode->port);
            $checks[] = [
                'name' => "tcp_{$invNode->node_role}",
                'ok' => (bool) $tcpOk,
                'detail' => $tcpOk ? "{$host}:{$invNode->port} reachable" : "{$host}:{$invNode->port} unreachable",
            ];
            if ($mode === 'full' && $invNode->server_id) {
                $result = $this->probe->probeThroughNode($kit, (int) $invNode->server_id, $probeUser);
                $checks[] = [
                    'name' => "tunnel204_{$invNode->node_role}",
                    'ok' => $result['ok'] && $result['status'] === 204,
                    // F-P-19-04: the detail must describe the actual
                    // verdict — a tunnel that answered a non-204 status
                    // FAILED this check, so its detail says so instead
                    // of repeating the success wording.
                    'detail' => !$result['ok']
                        ? ('probe failed: ' . ($result['error'] ?? 'unknown'))
                        : ($result['status'] === 204
                            ? 'generate_204 through tunnel'
                            : 'tunnel answered status ' . ($result['status'] ?? 'unknown') . ' (expected 204)'),
                ];
                $expectedExit = $this->expectedExitIp($kit, $invNode->node_role);
                if ($result['ok'] && $expectedExit) {
                    $checks[] = [
                        'name' => "exit_ip_{$invNode->node_role}",
                        'ok' => $result['exit_ip'] === $expectedExit,
                        'detail' => "exit {$result['exit_ip']} " . ($result['exit_ip'] === $expectedExit ? 'matches' : "!= expected {$expectedExit}"),
                    ];
                } elseif ($mode === 'full') {
                    // F-P-19-05: the exit-IP check must never be silently
                    // ABSENT in full mode. With no recorded expectation
                    // (kit rule missing / target_ip empty) or a failed
                    // tunnel, the exit was not verified — that is a
                    // failed check, not a missing one, so an
                    // every()-style aggregate can no longer pass a kit
                    // whose exit was never compared.
                    $checks[] = [
                        'name' => "exit_ip_{$invNode->node_role}",
                        'ok' => false,
                        'detail' => $result['ok']
                            ? 'no exit IP expectation recorded for this kit (inventory rule missing or target_ip empty); exit not verified'
                            : 'exit IP not verified: tunnel probe did not succeed',
                    ];
                }
            }
        }
        return $checks;
    }

    /**
     * Post-assignment delivery verification: render the CUSTOMER-facing
     * subscription through the probe identity (temporarily grouped into the
     * kit) and probe both nodes end to end.
     *
     * @return array{ok: bool, checks: array<int, array{name: string, ok: bool, detail: string}>}
     */
    public function verifyDelivery(EnterpriseInventoryKit $kit): array
    {
        $checks = [];
        $deferred = false;
        $probeUser = $this->probeUser();
        $lock = Cache::lock('enterprise-probe-user', 120);
        try {
            $lock->block(30);
            $originalGroup = $probeUser->group_id;
            $probeUser->group_id = $kit->stock_group_id;
            $probeUser->save();
            try {
                $servers = ServerService::getAvailableServers($probeUser->fresh());
                $byId = collect($servers)->keyBy('id');
                foreach ($kit->nodes()->get() as $invNode) {
                    $row = $byId->get($invNode->server_id);
                    $checks[] = [
                        'name' => "subscription_{$invNode->node_role}",
                        'ok' => $row !== null
                            && (int) $row['port'] === (int) $invNode->port
                            && ($row['password'] ?? null) === $probeUser->uuid,
                        'detail' => $row ? "node {$invNode->server_id} rendered at port {$row['port']}" : "node {$invNode->server_id} missing from subscription",
                    ];
                    if ($invNode->server_id) {
                        $result = $this->probe->probeThroughNode($kit, (int) $invNode->server_id, $probeUser);
                        $checks[] = [
                            'name' => "delivery204_{$invNode->node_role}",
                            'ok' => $result['ok'] && $result['status'] === 204,
                            // F-P-19-04: same truthful-detail rule as probeNodes.
                            'detail' => !$result['ok']
                                ? ('probe failed: ' . ($result['error'] ?? 'unknown'))
                                : ($result['status'] === 204
                                    ? 'generate_204 through tunnel'
                                    : 'tunnel answered status ' . ($result['status'] ?? 'unknown') . ' (expected 204)'),
                        ];
                    }
                }
            } finally {
                $probeUser->group_id = $originalGroup;
                $probeUser->save();
                // F-P-19-06: same restore verification probeKit() has —
                // read the group back, re-apply and log if the save did
                // not land, so the probe identity can never silently
                // stay parked inside a kit's stock group.
                $probeUser->refresh();
                if ((int) $probeUser->group_id !== (int) $originalGroup) {
                    $probeUser->group_id = $originalGroup;
                    $probeUser->save();
                    EnterpriseInventoryLog::record($kit->id, 'delivery.probe_group_restore_failed', 'probe user group restore did not read back after delivery verification; re-applied');
                }
            }
        } catch (LockTimeoutException $e) {
            // ENT-PROBE-01: same classification as probeKit — lock
            // contention on the probe identity is an infrastructure
            // deferral, never a delivery failure. The delivery job
            // re-queues the same attempt without consuming its
            // failure budget.
            $deferred = true;
            $checks[] = ['name' => 'probe_lock', 'ok' => false, 'classification' => 'infrastructure', 'detail' => 'probe identity lock contention; delivery verification deferred (not a delivery result)'];
        } catch (\Throwable $e) {
            // F-P-19-03: real execution errors are not lock contention
            // (see probeKit) — distinct name/classification here too.
            EnterpriseInventoryLog::record($kit->id, 'delivery.probe_error', 'delivery verification execution error: ' . $e->getMessage());
            $checks[] = ['name' => 'delivery_error', 'ok' => false, 'classification' => 'error', 'detail' => $e->getMessage()];
        } finally {
            $lock->release();
        }
        if ($deferred) {
            EnterpriseInventoryLog::record($kit->id, 'delivery.probe_deferred', json_encode($checks));
            return ['ok' => false, 'deferred' => true, 'checks' => $checks];
        }
        $ok = collect($checks)->every(fn($c) => $c['ok']);
        EnterpriseInventoryLog::record($kit->id, $ok ? 'delivery.verify.pass' : 'delivery.verify.fail', json_encode($checks));
        return ['ok' => $ok, 'checks' => $checks];
    }

    /** @return array<int, array{name: string, ok: bool, detail: string}> */
    private function contentChecks(EnterpriseInventoryKit $kit, EnterpriseInventoryNode $invNode): array
    {
        $checks = [];
        $server = $invNode->server;
        $role = $invNode->node_role;
        if (!$server) {
            return [['name' => "node_{$role}", 'ok' => false, 'detail' => 'server row missing']];
        }
        // AUD-015 isolation: a kit node may belong to the kit group ONLY.
        $groupIds = array_map('strval', $server->group_ids ?? []);
        $checks[] = [
            'name' => "group_isolation_{$role}",
            'ok' => $groupIds === [(string) $kit->stock_group_id],
            'detail' => 'group_ids=' . json_encode($groupIds) . ' expected [' . $kit->stock_group_id . ']',
        ];
        $checks[] = [
            'name' => "entry_port_{$role}",
            'ok' => (int) $server->port === (int) $invNode->port && (int) $server->server_port === (int) $invNode->landing_port,
            'detail' => "client port {$server->port}, listen port {$server->server_port}",
        ];
        $checks[] = [
            'name' => "entry_host_{$role}",
            'ok' => $server->host === $invNode->dns_alias,
            'detail' => "host {$server->host}",
        ];
        $settings = $server->protocol_settings ?? [];
        $snapshot = \App\Models\EnterpriseKitContractSnapshot::where('kit_id', $kit->id)
            ->where('server_id', $server->id)
            ->orderByDesc('contract_version')
            ->first();
        if ($kit->purpose?->protocol === EnterprisePurpose::PROTOCOL_SW1) {
            // F-P-19-07: the qualifying WS path is the deployment's
            // configured path (config suzu_enterprise.sw1_ws_path),
            // shared with the builder — not a brand literal frozen
            // into the health check.
            $wsPath = (string) config('suzu_enterprise.sw1_ws_path', '/SuzuWebSocket');
            $checks[] = [
                'name' => "sw1_path_{$role}",
                'ok' => ($settings['network_settings']['path'] ?? null) === $wsPath
                    && ($snapshot?->ws_path === null || $snapshot->ws_path === $wsPath),
                'detail' => 'ws path ' . ($settings['network_settings']['path'] ?? 'null'),
            ];
            $checks[] = [
                'name' => "sw1_sni_{$role}",
                'ok' => !empty($settings['tls_settings']['server_name'])
                    && ($snapshot?->sni === null || $snapshot->sni === $settings['tls_settings']['server_name']),
                'detail' => 'sni ' . ($settings['tls_settings']['server_name'] ?? 'null'),
            ];
        } else {
            $reality = $settings['reality_settings'] ?? [];
            $checks[] = [
                'name' => "reality_key_{$role}",
                'ok' => !empty($reality['public_key'])
                    && ($snapshot?->public_key === null || hash_equals((string) $snapshot->public_key, (string) $reality['public_key'])),
                'detail' => 'reality public key ' . (!empty($reality['public_key']) ? 'present' : 'MISSING'),
            ];
            $checks[] = [
                'name' => "reality_shortid_{$role}",
                'ok' => ($snapshot?->short_id === null || ($reality['short_id'] ?? null) === $snapshot->short_id)
                    && !empty($reality['server_name']),
                'detail' => 'short_id ' . ($reality['short_id'] ?? 'null') . ', sni ' . ($reality['server_name'] ?? 'null'),
            ];
        }
        return $checks;
    }

    private function expectedExitIp(EnterpriseInventoryKit $kit, string $role): ?string
    {
        $rule = EnterpriseInventoryRule::where('kit_id', $kit->id)
            ->where('node_role', $role)
            ->first();
        return $rule?->target_ip;
    }

    private function recordResult(EnterpriseInventoryKit $kit, string $mode, array $checks, bool $manageTransitions = true, bool $deferred = false): array
    {
        $ok = collect($checks)->every(fn($c) => $c['ok']);
        // ENT-R1-R3 M-5-R2: the probe ran outside any lock, possibly
        // for minutes; its result is applied ONLY against the kit row
        // re-read under the kit cache lock + a row lock inside one
        // short transaction. Health facts, the three-strike counter,
        // the episode check, the ordinary promotion and the health
        // quarantine are all (re-)decided on that locked state — a
        // slow probe can neither promote a kit that has since entered
        // a recovery episode nor overwrite a MANUAL quarantine (and
        // its source) formed in the meantime.
        $levelPurpose = null;
        $this->inventory->withKitLock($kit, function () use ($kit, $mode, $checks, $ok, $manageTransitions, $deferred, &$levelPurpose) {
            DB::transaction(function () use ($kit, $mode, $checks, $ok, $manageTransitions, $deferred, &$levelPurpose) {
                $fresh = EnterpriseInventoryKit::lockForUpdate()->find($kit->id);
                if (!$fresh) {
                    return;
                }
                if ($deferred) {
                    // ENT-PROBE-01: a deferred verification writes NO
                    // health truth — no probe timestamps, no fail
                    // counter, no pass/fail log (the streak derivation
                    // reads only pass/fail events), no transitions.
                    // The probe never ran; only the audit event lands.
                    EnterpriseInventoryLog::record($fresh->id, "health.{$mode}.deferred", json_encode($checks));
                    return;
                }
                $fresh->last_probe_at = now();
                if ($ok) {
                    // SB-ER-007: only a PASS stamps the freshness
                    // clock. A failing probe updates last_probe_at
                    // (attempt) but must never refresh assignment
                    // eligibility.
                    $fresh->last_probe_ok_at = now();
                    $fresh->health_fail_count = 0;
                    if ($mode === 'full') {
                        $fresh->last_full_probe_at = now();
                        $fresh->verify_expires_at = now()->addHours(24);
                    }
                } else {
                    $fresh->health_fail_count = (int) $fresh->health_fail_count + 1;
                }
                $fresh->save();
                EnterpriseInventoryLog::record($fresh->id, "health.{$mode}." . ($ok ? 'pass' : 'fail'), json_encode($checks));

                // ENT-R1-R1 M-4: while a recovery episode is open,
                // patrol results are evidence only — they must never
                // drive the ordinary build-flow promotion (or any
                // other automatic transition) underneath the recovery
                // service. Decided here, on the locked row.
                if (!$manageTransitions || $fresh->hasOpenRecoveryEpisode()) {
                    return;
                }
                if ($ok && $fresh->status === EnterpriseInventoryKit::STATUS_VERIFYING && $mode === 'full'
                    && $this->fullPassStreak($fresh) >= 3) {
                    $this->inventory->transitionInLock($fresh, EnterpriseInventoryKit::STATUS_READY, 'kit.ready', 'three consecutive full verifications passed');
                    $levelPurpose = (int) $fresh->purpose_id;
                } elseif (!$ok && $fresh->status === EnterpriseInventoryKit::STATUS_READY && $fresh->health_fail_count >= 3) {
                    // The whole trigger condition is re-evaluated on
                    // the locked row (status still READY, counter
                    // still >= 3, no open episode) before the Locked
                    // quarantine entry re-reads and stamps — a kit
                    // quarantined manually in the meantime keeps its
                    // MANUAL source.
                    $this->inventory->quarantineWithSourceLocked($fresh, 'kit.quarantined', 'three consecutive health check failures', EnterpriseInventoryKit::SOURCE_HEALTH_FAILURE);
                    EnterpriseInventoryAlert::raise($fresh->purpose_id, $fresh->id, EnterpriseInventoryAlert::TYPE_HEALTH_QUARANTINED, "Kit #{$fresh->id} quarantined after 3 consecutive health failures");
                    $levelPurpose = (int) $fresh->purpose_id;
                }
            });
        });
        if ($levelPurpose !== null) {
            $this->inventory->refreshLevel($levelPurpose);
        }
        $out = ['ok' => $ok, 'checks' => $checks];
        if ($deferred) {
            $out['deferred'] = true;
        }
        return $out;
    }

    /** Consecutive full-pass streak, derived from the kit log. */
    private function fullPassStreak(EnterpriseInventoryKit $kit): int
    {
        $events = EnterpriseInventoryLog::where('kit_id', $kit->id)
            ->whereIn('event', ['health.full.pass', 'health.full.fail'])
            ->orderByDesc('id')
            ->limit(10)
            ->pluck('event');
        $streak = 0;
        foreach ($events as $event) {
            if ($event === 'health.full.pass') {
                $streak++;
            } else {
                break;
            }
        }
        return $streak;
    }
}

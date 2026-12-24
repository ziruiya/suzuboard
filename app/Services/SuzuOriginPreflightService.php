<?php

namespace App\Services;

use App\Models\Server;
use App\Models\SuzuEndpointBinding;
use App\Models\SuzuEndpointChange;
use App\Models\SuzuEndpointContract;
use App\Models\User;
use App\Services\Endpoint\PhpNativeProbes;
use App\Services\Endpoint\SingBoxProbe;
use Illuminate\Support\Facades\DB;

/**
 * Origin preflight: before a DNS cutover points a frozen client hostname
 * at a new origin machine, prove the candidate origin actually serves the
 * contract — same origin port, same protocol semantics, same exit IP.
 *
 * Verdicts:
 *  - passed:   every applicable check passed, including a real protocol
 *              handshake (sing-box engine, or PHP-native for B/C groups).
 *  - degraded: endpoint is alive and consistent, but one check could not
 *              be fully verified (Reality auth with no sing-box binary).
 *              A cutover must NOT proceed on a degraded preflight.
 *  - failed:   at least one check failed (wrong port, wrong key, wrong
 *              service name, contract drift, wrong exit IP...).
 *  - error:    the preflight itself could not run (no probe user, ...).
 *
 * Every run is persisted to the binding (health_status + last_preflight)
 * and to the audit trail.
 */
class SuzuOriginPreflightService
{
    public function __construct(
        private SuzuEndpointContractService $contracts,
    ) {
    }

    /**
     * @return array{contract_id: int, target_ip: string, origin_port: ?int, engine: string,
     *               overall: string, checks: array, started_at: string, finished_at: string}
     */
    public function run(SuzuEndpointContract $contract, string $targetIp, ?int $actorId = null): array
    {
        $startedAt = now();
        $checks = [];
        $overall = null;
        $engine = 'none';
        $originPort = $contract->server_port ?? $contract->client_port;

        $binding = SuzuEndpointBinding::firstOrCreate(
            ['contract_id' => $contract->id],
            ['entry_mode' => SuzuEndpointBinding::ENTRY_DNS, 'health_status' => SuzuEndpointBinding::HEALTH_UNKNOWN, 'revision' => 1]
        );

        // 1. The live node must still match the frozen contract; probing a
        //    drifted contract would validate the wrong thing.
        $integrity = $this->contracts->verifyIntegrity($contract);
        $checks[] = [
            'name' => 'contract_integrity',
            'ok' => $integrity['ok'],
            'detail' => $integrity['ok']
                ? 'live node matches frozen contract hash'
                : 'live node drifted from contract: ' . implode(', ', array_keys($integrity['drift'])),
        ];
        if (!$integrity['ok']) {
            $overall = SuzuEndpointBinding::HEALTH_FAILED;
        }

        // F-P-32-06: the target must be a syntactically valid IP before
        // any probe touches it. Callers are restricted to the privileged
        // admin entry (SuzuEndpointController); private/loopback ranges
        // are deliberately NOT rejected here because preflighting an
        // internal candidate origin is a legitimate admin use and the
        // pinned EndpointPreflightTest fixtures probe 127.0.0.1 —
        // range policy is registered for main-review adjudication.
        if (filter_var($targetIp, FILTER_VALIDATE_IP) === false) {
            $checks[] = ['name' => 'target_ip', 'ok' => false, 'detail' => 'target_ip is not a valid IP address'];
            $overall = SuzuEndpointBinding::HEALTH_ERROR;
        }

        // F-P-32-03: a contract with neither port cannot be probed; the
        // native fallback declares int $originPort and would mask this
        // contract defect as a generic probe_engine TypeError.
        if ($overall === null && $originPort === null) {
            $checks[] = ['name' => 'contract_port', 'ok' => false, 'detail' => 'contract has neither server_port nor client_port'];
            $overall = SuzuEndpointBinding::HEALTH_ERROR;
        }

        $server = Server::find($contract->logical_node_id);
        if ($overall === null && !$server) {
            $checks[] = ['name' => 'node_exists', 'ok' => false, 'detail' => 'logical node no longer exists'];
            $overall = SuzuEndpointBinding::HEALTH_ERROR;
        }

        // 2. Probe credential: the patrol user's uuid, borrowed at runtime.
        $probeUuid = null;
        if ($overall === null) {
            $probeUserId = config('suzu_endpoint.probe.user_id');
            $probeUserId = is_numeric($probeUserId) ? (int) $probeUserId : 0;
            $probeUser = $probeUserId > 0 ? User::find($probeUserId) : null;
            $probeUuid = $probeUser?->uuid;
            // F-P-32-04: a missing probe credential is a preflight
            // configuration error for every contract, not only the ones
            // whose auth namespace currently needs it — running the
            // probes with an empty credential misreports the failure as
            // a protocol failure of the candidate origin. (Merged form:
            // F-04 unconditional check + the DA-12-era two-case detail
            // distinguishing unconfigured from missing/uuid-less.)
            if (!$probeUuid) {
                $checks[] = ['name' => 'probe_credential', 'ok' => false, 'detail' => $probeUserId > 0
                    ? "probe user {$probeUserId} missing or has no uuid"
                    : 'probe user is not configured (SUZU_ENDPOINT_PROBE_USER_ID is unset)'];
                $overall = SuzuEndpointBinding::HEALTH_ERROR;
            }
        }

        // 3. Protocol checks.
        if ($overall === null) {
            try {
                // F-P-32-02: no hard-coded host path as a fallback. An
                // unconfigured binary simply means the sing-box engine
                // is unavailable and the PHP-native probes run instead;
                // available() performs the existence/executability
                // precheck for a configured path.
                $singBoxBinary = (string) config('suzu_endpoint.probe.singbox_binary', '');
                $singBox = $singBoxBinary !== '' ? new SingBoxProbe(
                    $singBoxBinary,
                    (int) config('suzu_endpoint.probe.singbox_timeout', 30),
                ) : null;
                if ($singBox !== null && $singBox->available()) {
                    $engine = 'sing-box';
                    $probeChecks = $singBox->run(
                        $contract,
                        $server,
                        (string) $probeUuid,
                        $targetIp,
                        (string) config('suzu_endpoint.probe.http_check_url'),
                        (string) config('suzu_endpoint.probe.ip_echo_url'),
                    );
                    $checks = array_merge($checks, $probeChecks);
                } else {
                    $engine = 'php-native';
                    $checks = array_merge($checks, $this->phpNativeChecks($contract, $targetIp, $originPort, (string) $probeUuid));
                }
            } catch (\Throwable $e) {
                $checks[] = ['name' => 'probe_engine', 'ok' => false, 'detail' => $e->getMessage()];
                $overall = SuzuEndpointBinding::HEALTH_ERROR;
            }
        }

        if ($overall === null) {
            $hasFailure = collect($checks)->contains(fn ($c) => empty($c['ok']) && empty($c['degraded']));
            $hasDegraded = collect($checks)->contains(fn ($c) => !empty($c['degraded']));
            $overall = $hasFailure
                ? SuzuEndpointBinding::HEALTH_FAILED
                : ($hasDegraded ? SuzuEndpointBinding::HEALTH_DEGRADED : SuzuEndpointBinding::HEALTH_PASSED);
        }

        $result = [
            'contract_id' => $contract->id,
            'target_ip' => $targetIp,
            'origin_port' => $originPort,
            'engine' => $engine,
            'overall' => $overall,
            'checks' => $checks,
            'started_at' => $startedAt->toIso8601String(),
            'finished_at' => now()->toIso8601String(),
        ];

        DB::transaction(function () use ($binding, $contract, $overall, $result, $actorId) {
            $binding->health_status = $overall;
            $binding->last_preflight = $result;
            $binding->save();

            SuzuEndpointChange::create([
                'contract_id' => $contract->id,
                'action' => SuzuEndpointChange::ACTION_PREFLIGHT,
                'actor_id' => $actorId,
                'from_revision' => $binding->revision,
                'to_revision' => $binding->revision,
                'postcheck_result' => $result,
                'rollback_status' => SuzuEndpointChange::ROLLBACK_NONE,
            ]);
        });

        return $result;
    }

    /**
     * F-P-32-05: SAN coverage with correct wildcard semantics. A
     * wildcard entry (*.example.com) covers exactly one label
     * (a.example.com) — never the bare domain and never multiple
     * labels (a.b.example.com). A plain entry covers only itself.
     * (The previous ltrim($name, '*.') character-set strip turned a
     * wildcard into a plain suffix match and over-claimed coverage.)
     */
    private static function sanMatches(string $sanName, string $sni): bool
    {
        if (str_starts_with($sanName, '*.')) {
            $base = substr($sanName, 2);
            if (!str_ends_with($sni, '.' . $base)) {
                return false;
            }
            $label = substr($sni, 0, -strlen($base) - 1);
            return $label !== '' && !str_contains($label, '.');
        }
        return $sni === $sanName;
    }

    private function needsCredential(SuzuEndpointContract $contract): bool
    {
        return in_array($contract->auth_namespace, ['user-uuid', 'user-pass'], true);
    }

    /**
     * PHP-native fallback checks (no sing-box binary on the host).
     *
     * @return array<int, array>
     */
    private function phpNativeChecks(SuzuEndpointContract $contract, string $targetIp, int $originPort, string $probeUuid): array
    {
        $probes = new PhpNativeProbes(
            (int) config('suzu_endpoint.probe.connect_timeout', 5),
            (int) config('suzu_endpoint.probe.io_timeout', 8),
        );
        $checkUrl = (string) config('suzu_endpoint.probe.http_check_url', 'http://www.gstatic.com/generate_204');
        $checkHost = parse_url($checkUrl, PHP_URL_HOST) ?: 'www.gstatic.com';
        $checkPath = parse_url($checkUrl, PHP_URL_PATH) ?: '/generate_204';

        $tcp = $probes->tcpConnect($targetIp, $originPort);
        $checks = [$tcp];
        if (!$tcp['ok']) {
            return $checks;
        }

        // WS transport variant — full native semantic verification.
        if ($contract->protocol === Server::TYPE_VLESS && $contract->transport === 'ws') {
            $tls = $probes->tlsConnect($targetIp, $originPort, $contract->sni ?? $contract->legacy_hostname);
            if (!$tls['ok']) {
                $checks[] = ['name' => 'tls_handshake', 'ok' => false, 'detail' => $tls['error']];
                return $checks;
            }
            $checks[] = ['name' => 'tls_handshake', 'ok' => true, 'detail' => 'tls established with contract sni'];
            $settings = Server::find($contract->logical_node_id)?->protocol_settings ?? [];
            $hostHeader = $settings['network_settings']['headers']['Host'] ?? $contract->legacy_hostname;
            $checks[] = $probes->wsVlessCheck($tls['stream'], $hostHeader, (string) $contract->ws_path, $probeUuid, $checkHost, $checkPath);
            fclose($tls['stream']);
            return $checks;
        }

        // gRPC transport variant — full native semantic verification via curl HTTP/2.
        if ($contract->protocol === Server::TYPE_TROJAN && $contract->transport === 'grpc') {
            $checks[] = $probes->grpcGunCheck(
                $targetIp,
                $originPort,
                $contract->sni ?? $contract->legacy_hostname,
                (string) $contract->grpc_service_name,
                $probeUuid,
                $checkHost,
                $checkPath
            );
            return $checks;
        }

        // Reality variant — native PHP cannot do the Reality auth
        // handshake. Verify the unauthenticated fallback behaviour (the
        // camouflage site's certificate is served for the Reality SNI)
        // and report degraded, never passed.
        if ($contract->protocol === Server::TYPE_VLESS && $contract->reality_public_key_fingerprint) {
            $tls = $probes->tlsConnect($targetIp, $originPort, $contract->sni, true);
            if (!$tls['ok']) {
                $checks[] = ['name' => 'tls_handshake', 'ok' => false, 'detail' => $tls['error']];
                return $checks;
            }
            $san = $tls['cert_san'] ?? [];
            fclose($tls['stream']);
            $sni = (string) $contract->sni;
            $matches = collect($san)->contains(fn ($name) => self::sanMatches((string) $name, $sni));
            $checks[] = [
                'name' => 'reality_dest_certificate',
                'ok' => $matches,
                'degraded' => $matches,
                'detail' => $matches
                    ? "endpoint serves camouflage certificate for {$sni} (san: " . implode(',', $san) . '); reality auth NOT verified without sing-box engine'
                    : "certificate SAN (" . implode(',', $san) . ") does not cover reality sni {$sni}",
            ];
            return $checks;
        }

        // Anything else: alive, but not semantically verified natively.
        $checks[] = [
            'name' => 'protocol_semantic',
            'ok' => true,
            'degraded' => true,
            'detail' => "no native semantic probe for {$contract->protocol}/{$contract->transport}; install sing-box for full verification",
        ];
        return $checks;
    }
}

<?php

namespace App\Services\Enterprise;

use App\Models\EnterpriseInventoryKit;
use App\Models\EnterpriseInventoryNode;
use App\Models\Server;
use App\Models\User;

/**
 * Production KitProbe: builds a short-lived sing-box client for one kit
 * node (same engine as the SB-Endpoint-01 preflight probes) and checks the
 * tunnel end to end — generate_204 plus the observed exit IP. When the
 * sing-box binary is unavailable the through-probe reports failure with an
 * explicit error instead of faking a pass.
 */
class SingBoxKitProbe implements KitProbe
{
    /**
     * F-P-20-17: this probe runs on the panel host, so an unrestricted
     * host/port pair is a server-side request forgery / internal port
     * scan primitive. The target is therefore converged before any
     * socket is opened:
     *  - the port must be a valid TCP port (1..65535);
     *  - the host must be an IP literal or a resolvable hostname whose
     *    EVERY resolved address is a public address — loopback,
     *    private, link-local, CGNAT, documentation, multicast and
     *    reserved ranges are refused, and a name that resolves to any
     *    non-public address is refused outright (no partial trust);
     *  - the connection is made to a validated resolved address, not
     *    re-resolved by fsockopen, so the checked address is the
     *    connected address.
     * Hosts an operator deliberately needs to probe despite a
     * non-public address must be listed exactly in the
     * suzu_endpoint.probe.tcp_allowed_hosts config allowlist.
     */
    public function tcpReachable(string $host, int $port): bool
    {
        $targetIps = $this->validatedTcpTargets($host, $port);
        if ($targetIps === []) {
            return false;
        }
        // R-1 (rework of F-P-20-17): try every validated address in
        // turn — an AAAA-first (or AAAA-only) name whose first answer
        // is not listening must not mask a later validated address
        // that is. IPv6 literals must be bracketed for fsockopen or
        // the connection can never be attempted at all.
        foreach ($targetIps as $targetIp) {
            $connectHost = str_contains($targetIp, ':') ? "[{$targetIp}]" : $targetIp;
            $conn = @fsockopen($connectHost, $port, $errno, $errstr, 5);
            if ($conn) {
                fclose($conn);
                return true;
            }
        }
        return false;
    }

    /** Exact-host allowlist escape hatch (config), default empty. */
    private function tcpTargetAllowlisted(string $host): bool
    {
        $allowed = (array) config('suzu_endpoint.probe.tcp_allowed_hosts', []);
        return in_array(strtolower(trim($host)), array_map(fn($h) => strtolower(trim((string) $h)), $allowed), true);
    }

    /**
     * Resolve and validate a tcpReachable target.
     *
     * @return list<string> public (or explicitly allowlisted) IP literals to connect to, empty when refused
     */
    private function validatedTcpTargets(string $host, int $port): array
    {
        if ($port < 1 || $port > 65535) {
            return [];
        }
        $host = trim($host);
        if ($host === '' || preg_match('/^[A-Za-z0-9.\-:]+$/', $host) !== 1) {
            return [];
        }
        $allowlisted = $this->tcpTargetAllowlisted($host);
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return ($allowlisted || self::isPublicIpAddress($host)) ? [$host] : [];
        }
        // Hostname: resolve every A/AAAA record and refuse the name if
        // any answer is non-public (a name that points inside even
        // partially is never probed).
        $ips = [];
        $records = @dns_get_record($host, DNS_A + DNS_AAAA) ?: [];
        foreach ($records as $record) {
            if (!empty($record['ip'])) {
                $ips[] = $record['ip'];
            }
            if (!empty($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }
        if ($ips === []) {
            $v4 = @gethostbynamel($host);
            $ips = $v4 === false ? [] : $v4;
        }
        if ($ips === []) {
            return [];
        }
        foreach ($ips as $ip) {
            if (!$allowlisted && !self::isPublicIpAddress($ip)) {
                return [];
            }
        }
        return array_values(array_unique($ips));
    }

    /** True only for globally routable unicast addresses. */
    public static function isPublicIpAddress(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16) {
            // R-2 (rework of F-P-20-17): IPv4-mapped (::ffff:0:0/96)
            // and IPv4-compatible (0:0:0:0:0:0::/96) addresses are
            // judged by their embedded IPv4 address — a mapped
            // loopback/private address is NOT public just because its
            // 16-byte form matches none of the IPv6 deny ranges, and
            // (with the R-1 bracket fix) fsockopen really would reach
            // the embedded IPv4 target. :: and ::1 fall in the
            // compatible range and stay refused via 0.0.0.0/8.
            $isMapped = substr($packed, 0, 10) === str_repeat("\x00", 10)
                && substr($packed, 10, 2) === "\xff\xff";
            $isCompatible = substr($packed, 0, 12) === str_repeat("\x00", 12);
            if ($isMapped || $isCompatible) {
                $embedded = inet_ntop(substr($packed, 12));
                return $embedded !== false && self::isPublicIpAddress($embedded);
            }
        }
        if (strlen($packed) === 4) {
            $deny = [
                ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8],
                ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24],
                ['192.168.0.0', 16], ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24],
                ['224.0.0.0', 4], ['240.0.0.0', 4],
            ];
        } else {
            $deny = [
                ['::', 128], ['::1', 128], ['100::', 64], ['2001:db8::', 32],
                ['fc00::', 7], ['fe80::', 10], ['ff00::', 8],
            ];
        }
        foreach ($deny as [$network, $bits]) {
            if (self::cidrContains($packed, (string) inet_pton($network), $bits)) {
                return false;
            }
        }
        return true;
    }

    private static function cidrContains(string $packedIp, string $packedNetwork, int $bits): bool
    {
        $fullBytes = intdiv($bits, 8);
        $restBits = $bits % 8;
        if ($fullBytes > 0 && substr($packedIp, 0, $fullBytes) !== substr($packedNetwork, 0, $fullBytes)) {
            return false;
        }
        if ($restBits === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $restBits)) & 0xFF;
        return (ord($packedIp[$fullBytes]) & $mask) === (ord($packedNetwork[$fullBytes]) & $mask);
    }

    public function probeThroughNode(EnterpriseInventoryKit $kit, int $serverId, User $probeUser): array
    {
        // R2-P3-064 F-P-20-19: freePort() releases the port before
        // sing-box binds it (classic TOCTOU) — another process can
        // steal it in between. A stolen port shows up as sing-box
        // failing to start or its inbound never coming up, so retry
        // the whole attempt with a fresh port instead of reporting
        // an unreliable one-shot failure.
        $result = null;
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $result = $this->probeThroughNodeOnce($kit, $serverId, $probeUser);
            if ($result['ok'] || $attempt === 3) {
                return $result;
            }
            $error = (string) ($result['error'] ?? '');
            if (!str_starts_with($error, 'sing-box exited early')
                && !str_starts_with($error, 'sing-box inbound did not come up')
                && !str_starts_with($error, 'failed to start sing-box')) {
                return $result;
            }
        }
        return $result;
    }

    private function probeThroughNodeOnce(EnterpriseInventoryKit $kit, int $serverId, User $probeUser): array
    {
        $binary = (string) config('suzu_endpoint.probe.singbox_binary', '/usr/local/bin/sing-box');
        if (!is_file($binary) || !is_executable($binary)) {
            return ['ok' => false, 'exit_ip' => null, 'status' => null, 'error' => 'sing-box binary not available'];
        }
        $server = Server::find($serverId);
        $invNode = EnterpriseInventoryNode::where('kit_id', $kit->id)->where('server_id', $serverId)->first();
        if (!$server || !$invNode) {
            return ['ok' => false, 'exit_ip' => null, 'status' => null, 'error' => 'kit node not found'];
        }
        try {
            $outbound = $this->buildOutbound($server, $invNode, $probeUser);
        } catch (\Throwable $e) {
            return ['ok' => false, 'exit_ip' => null, 'status' => null, 'error' => $e->getMessage()];
        }

        $port = $this->freePort();
        $config = [
            'log' => ['level' => 'error'],
            'inbounds' => [[
                'type' => 'mixed',
                'tag' => 'in',
                'listen' => '127.0.0.1',
                'listen_port' => $port,
            ]],
            'outbounds' => [$outbound, ['type' => 'direct', 'tag' => 'direct']],
            'route' => ['final' => 'proxy'],
        ];
        $dir = storage_path('app/enterprise-probes');
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
                return ['ok' => false, 'exit_ip' => null, 'status' => null, 'error' => 'failed to create probe config directory'];
            }
        } elseif ((fileperms($dir) & 0777) !== 0700) {
            // F-P-20-18: a pre-existing directory's permissions are
            // re-verified (and tightened) too, not only freshly
            // created ones — the config below carries the probe uuid.
            @chmod($dir, 0700);
            clearstatcache(true, $dir);
            if ((fileperms($dir) & 0777) !== 0700) {
                return ['ok' => false, 'exit_ip' => null, 'status' => null, 'error' => 'probe config directory permissions are not 0700'];
            }
        }
        $file = $dir . '/probe-' . bin2hex(random_bytes(6)) . '.json';
        // F-P-20-18: create the file with its final 0600 permissions
        // BEFORE any secret bytes are written (exclusive create +
        // chmod on the still-empty file), and verify the write landed
        // in full. The old file_put_contents()+chmod() sequence left a
        // default-permissions window in which the uuid-bearing config
        // was readable, and silently continued with a missing/truncated
        // config when the write failed.
        $json = json_encode($config);
        if ($json === false) {
            return ['ok' => false, 'exit_ip' => null, 'status' => null, 'error' => 'failed to encode probe config'];
        }
        $handle = @fopen($file, 'xb');
        if ($handle === false) {
            return ['ok' => false, 'exit_ip' => null, 'status' => null, 'error' => 'failed to write probe config'];
        }
        // Permissions are tightened while the file is still EMPTY:
        // the uuid-bearing bytes are only written afterwards, so the
        // secret never exists in a default-permissions file.
        chmod($file, 0600);
        clearstatcache(true, $file);
        if ((fileperms($file) & 0777) !== 0600) {
            fclose($handle);
            @unlink($file);
            return ['ok' => false, 'exit_ip' => null, 'status' => null, 'error' => 'probe config permissions are not 0600'];
        }
        $written = 0;
        $length = strlen($json);
        while ($written < $length) {
            $chunk = fwrite($handle, substr($json, $written));
            if ($chunk === false || $chunk === 0) {
                fclose($handle);
                @unlink($file);
                return ['ok' => false, 'exit_ip' => null, 'status' => null, 'error' => 'failed to write probe config'];
            }
            $written += $chunk;
        }
        if (!fclose($handle)) {
            @unlink($file);
            return ['ok' => false, 'exit_ip' => null, 'status' => null, 'error' => 'failed to write probe config'];
        }
        clearstatcache(true, $file);
        if ((fileperms($file) & 0777) !== 0600) {
            @unlink($file);
            return ['ok' => false, 'exit_ip' => null, 'status' => null, 'error' => 'probe config permissions are not 0600'];
        }

        $process = null;
        try {
            $process = proc_open(
                [$binary, 'run', '-c', $file],
                [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                $pipes
            );
            if (!is_resource($process)) {
                return ['ok' => false, 'exit_ip' => null, 'status' => null, 'error' => 'failed to start sing-box'];
            }
            fclose($pipes[0]);
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $deadline = microtime(true) + 10;
            $ready = false;
            while (microtime(true) < $deadline) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $stderr = trim(substr(stream_get_contents($pipes[2]) ?: '', 0, 300));
                    return ['ok' => false, 'exit_ip' => null, 'status' => null, 'error' => 'sing-box exited early: ' . $stderr];
                }
                $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.3);
                if ($conn) {
                    fclose($conn);
                    $ready = true;
                    break;
                }
                usleep(150000);
            }
            if (!$ready) {
                return ['ok' => false, 'exit_ip' => null, 'status' => null, 'error' => 'sing-box inbound did not come up'];
            }
            $checkUrl = (string) config('suzu_endpoint.probe.check_url', 'http://www.gstatic.com/generate_204');
            $echoUrl = (string) config('suzu_endpoint.probe.echo_url', 'https://api.ipify.org');
            [$code, , $error] = $this->httpThroughProxy($port, $checkUrl);
            if ($code !== 204) {
                return ['ok' => false, 'exit_ip' => null, 'status' => $code ?: null, 'error' => $error ?: "generate_204 returned HTTP {$code}"];
            }
            [$echoCode, $echoBody] = $this->httpThroughProxy($port, $echoUrl);
            $exitIp = $echoCode === 200 ? trim((string) $echoBody) : null;
            // R2-P3-064 F-P-20-20: a 200 from the echo service is not
            // proof the body is an IP — an error page or hijacked
            // response must never be reported as the exit IP.
            if ($exitIp !== null && filter_var($exitIp, FILTER_VALIDATE_IP) === false) {
                return ['ok' => false, 'exit_ip' => null, 'status' => 204, 'error' => 'exit IP echo returned a non-IP body'];
            }
            return ['ok' => true, 'exit_ip' => $exitIp, 'status' => 204, 'error' => null];
        } finally {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            @unlink($file); // contains the probe uuid — never leave it behind
        }
    }

    private function buildOutbound(Server $server, EnterpriseInventoryNode $invNode, User $probeUser): array
    {
        $settings = $server->protocol_settings ?? [];
        $outbound = [
            'type' => 'vless',
            'tag' => 'proxy',
            'server' => $invNode->dns_alias ?: $server->host,
            'server_port' => (int) $invNode->port,
            'uuid' => $probeUser->uuid,
        ];
        if (($settings['network'] ?? null) === 'ws') {
            $outbound['tls'] = [
                'enabled' => true,
                'server_name' => $settings['tls_settings']['server_name'] ?? $invNode->dns_alias,
            ];
            $outbound['transport'] = [
                'type' => 'ws',
                // R2-P3-064 F-P-20-21: the fallback WS path is a
                // deployment fingerprint — it comes from config, not
                // a hard-coded brand string in source.
                'path' => $settings['network_settings']['path'] ?? (string) config('suzu_endpoint.probe.ws_fallback_path', '/SuzuWebSocket'),
                'headers' => ['Host' => $settings['network_settings']['headers']['Host'] ?? $invNode->dns_alias],
            ];
            return $outbound;
        }
        $reality = $settings['reality_settings'] ?? [];
        if (empty($reality['public_key'])) {
            throw new \RuntimeException('kit node has no reality public key to probe with');
        }
        if (!empty($settings['flow'])) {
            $outbound['flow'] = $settings['flow'];
        }
        // R2-P3-064 F-P-20-22: a Reality probe without a server_name
        // cannot succeed — fail here with the real cause instead of
        // letting sing-box reject the config and reporting a generic
        // "node unreachable" false negative.
        $realityServerName = $reality['server_name'] ?? null;
        if (!is_string($realityServerName) || trim($realityServerName) === '') {
            throw new \RuntimeException('kit node reality server_name is missing; cannot build a Reality probe');
        }
        $outbound['tls'] = [
            'enabled' => true,
            'server_name' => $realityServerName,
            'utls' => ['enabled' => true, 'fingerprint' => $settings['utls']['fingerprint'] ?? 'chrome'],
            'reality' => [
                'enabled' => true,
                'public_key' => $reality['public_key'],
                'short_id' => $reality['short_id'] ?? '',
            ],
        ];
        return $outbound;
    }

    /** @return array{0: int, 1: ?string, 2: ?string} */
    private function httpThroughProxy(int $port, string $url): array
    {
        if (!function_exists('curl_init')) {
            return [0, null, 'ext-curl unavailable'];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_PROXY => "http://127.0.0.1:{$port}",
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_RETURNTRANSFER => true,
            // R2-P3-064 F-P-20-21: probe User-Agent is config-driven
            // (see config/suzu_endpoint.php) instead of a hard-coded
            // brand fingerprint in source.
            CURLOPT_USERAGENT => (string) config('suzu_endpoint.probe.user_agent', 'enterprise-kit-probe'),
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_errno($ch) ? curl_error($ch) : null;
        curl_close($ch);
        return [$code, $body === false ? null : (string) $body, $error];
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            throw new \RuntimeException('cannot allocate probe port: ' . $errstr);
        }
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        return (int) substr($name, strrpos($name, ':') + 1);
    }
}

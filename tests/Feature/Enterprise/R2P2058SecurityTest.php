<?php

namespace Tests\Feature\Enterprise;

use App\Models\EnterpriseInventoryNode;
use App\Services\Enterprise\EnterpriseRelayMigrationService;
use App\Services\Enterprise\SingBoxKitProbe;
use Illuminate\Support\Facades\File;

/**
 * R2-P2-058 regression suite for the P-20 singles:
 *  - F-P-20-02 external-write guard is fail-closed in the migration
 *    service (no guard installed => external write refused; the guard
 *    can no longer be uninstalled with null).
 *  - F-P-20-17 SingBoxKitProbe::tcpReachable only probes public
 *    targets (private/loopback/link-local/documentation ranges and
 *    names resolving to them are refused; explicit config allowlist
 *    is the only exception).
 *  - F-P-20-18 the uuid-bearing sing-box probe config is created with
 *    0600 before any bytes land, its directory is re-tightened to
 *    0700, and a failed write aborts the probe instead of starting
 *    sing-box against a missing/truncated config.
 */
class R2P2058SecurityTest extends EnterpriseTestCase
{
    // F-P-20-02 tests live in EnterpriseRelayMigrationR2Test (the
    // frozen-world fixture owner) as
    // test_external_writes_refused_without_an_installed_guard and
    // test_external_write_guard_cannot_be_uninstalled_with_null.

    // ---------------------------------------------------------------
    // F-P-20-17
    // ---------------------------------------------------------------

    public function test_tcp_reachable_refuses_non_public_targets_even_when_listening(): void
    {
        $probe = new SingBoxKitProbe();
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($server);
        $name = stream_socket_get_name($server, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        try {
            // A live listener on loopback must still be refused: the
            // old implementation happily connected (SSRF/port-scan).
            $this->assertFalse($probe->tcpReachable('127.0.0.1', $port));
            $this->assertFalse($probe->tcpReachable('localhost', $port));
            $this->assertFalse($probe->tcpReachable('10.0.0.1', $port));
            $this->assertFalse($probe->tcpReachable('172.16.0.5', $port));
            $this->assertFalse($probe->tcpReachable('192.168.1.1', $port));
            $this->assertFalse($probe->tcpReachable('169.254.1.1', $port));
            $this->assertFalse($probe->tcpReachable('100.64.0.1', $port));
            $this->assertFalse($probe->tcpReachable('203.0.113.10', $port));
            $this->assertFalse($probe->tcpReachable('::1', $port));
            $this->assertFalse($probe->tcpReachable('fe80::1', $port));
            $this->assertFalse($probe->tcpReachable('8.8.8.8', 0));
            $this->assertFalse($probe->tcpReachable('8.8.8.8', 65536));
            $this->assertFalse($probe->tcpReachable('http://127.0.0.1', $port));
            // Explicit operator allowlist is the only way back in, and
            // then the live loopback listener really is reached.
            config(['suzu_endpoint.probe.tcp_allowed_hosts' => ['127.0.0.1']]);
            $this->assertTrue($probe->tcpReachable('127.0.0.1', $port));
        } finally {
            fclose($server);
        }
    }

    public function test_is_public_ip_address_classification(): void
    {
        $this->assertTrue(SingBoxKitProbe::isPublicIpAddress('8.8.8.8'));
        $this->assertTrue(SingBoxKitProbe::isPublicIpAddress('203.0.113.10') === false);
        $this->assertTrue(SingBoxKitProbe::isPublicIpAddress('2606:4700:4700::1111'));
        $this->assertFalse(SingBoxKitProbe::isPublicIpAddress('192.168.0.1'));
        $this->assertFalse(SingBoxKitProbe::isPublicIpAddress('198.18.0.1'));
        $this->assertFalse(SingBoxKitProbe::isPublicIpAddress('fc00::1'));
        $this->assertFalse(SingBoxKitProbe::isPublicIpAddress('not-an-ip'));
    }

    // R-1 (rework): an allowlisted IPv6 loopback literal must really
    // connect — before the fix the unbracketed IPv6 literal handed to
    // fsockopen could never connect, so every IPv6 target (literal or
    // AAAA-resolved) was misjudged unreachable.
    public function test_tcp_reachable_connects_to_allowlisted_ipv6_loopback_listener(): void
    {
        $probe = new SingBoxKitProbe();
        $server = @stream_socket_server('tcp://[::1]:0', $errno, $errstr);
        if ($server === false) {
            $this->markTestSkipped('IPv6 loopback unavailable on this host: ' . $errstr);
        }
        $name = stream_socket_get_name($server, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        try {
            // Without the allowlist ::1 is non-public and refused.
            $this->assertFalse($probe->tcpReachable('::1', $port));
            config(['suzu_endpoint.probe.tcp_allowed_hosts' => ['::1']]);
            $this->assertTrue($probe->tcpReachable('::1', $port));
        } finally {
            fclose($server);
        }
    }

    // R-1 (rework): a PUBLIC IPv6 literal must be reachable without
    // any allowlist. Simulated with a listener bound to this host's
    // own global IPv6 address (discovered from the interface list).
    public function test_tcp_reachable_connects_to_public_ipv6_literal_listener(): void
    {
        $publicV6 = null;
        $ifconfig = (string) @shell_exec('/sbin/ifconfig 2>/dev/null');
        foreach (preg_split('/\s+/', $ifconfig) ?: [] as $token) {
            $candidate = trim($token, ',');
            if (str_contains($candidate, ':') && SingBoxKitProbe::isPublicIpAddress($candidate)) {
                $publicV6 = $candidate;
                break;
            }
        }
        if ($publicV6 === null) {
            $this->markTestSkipped('no global IPv6 address on this host to simulate a public literal');
        }
        $probe = new SingBoxKitProbe();
        $server = @stream_socket_server('tcp://[' . $publicV6 . ']:0', $errno, $errstr);
        if ($server === false) {
            $this->markTestSkipped('cannot bind global IPv6 address: ' . $errstr);
        }
        $name = stream_socket_get_name($server, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        try {
            $this->assertTrue(SingBoxKitProbe::isPublicIpAddress($publicV6));
            $this->assertTrue($probe->tcpReachable($publicV6, $port));
        } finally {
            fclose($server);
        }
    }

    // R-2 (rework): IPv4-mapped / IPv4-compatible IPv6 forms are
    // judged by the embedded IPv4 address. Before the fix both
    // ::ffff:127.0.0.1 and ::ffff:10.0.0.1 were misjudged public —
    // and with the R-1 bracket fix in place that misjudgement would
    // have become a live internal-network bypass.
    public function test_is_public_ip_address_rejects_ipv4_mapped_and_compatible_ipv6(): void
    {
        $this->assertFalse(SingBoxKitProbe::isPublicIpAddress('::ffff:127.0.0.1'));
        $this->assertFalse(SingBoxKitProbe::isPublicIpAddress('::ffff:10.0.0.1'));
        $this->assertFalse(SingBoxKitProbe::isPublicIpAddress('::ffff:192.168.1.1'));
        $this->assertFalse(SingBoxKitProbe::isPublicIpAddress('::ffff:169.254.1.1'));
        $this->assertFalse(SingBoxKitProbe::isPublicIpAddress('::127.0.0.1'));
        $this->assertFalse(SingBoxKitProbe::isPublicIpAddress('::10.0.0.1'));
        // Embedded public IPv4 stays public (judged by the embedded
        // address, per the rework prescription).
        $this->assertTrue(SingBoxKitProbe::isPublicIpAddress('::ffff:8.8.8.8'));
        $this->assertTrue(SingBoxKitProbe::isPublicIpAddress('::8.8.8.8'));
        // Existing IPv4 classification must not regress.
        $this->assertTrue(SingBoxKitProbe::isPublicIpAddress('8.8.8.8'));
        $this->assertFalse(SingBoxKitProbe::isPublicIpAddress('10.0.0.1'));
        $this->assertFalse(SingBoxKitProbe::isPublicIpAddress('127.0.0.1'));

        // End to end: a live loopback listener must NOT be reached
        // through its mapped form, even though the bracketed connect
        // would physically succeed.
        $probe = new SingBoxKitProbe();
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($server);
        $name = stream_socket_get_name($server, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        try {
            $this->assertFalse($probe->tcpReachable('::ffff:127.0.0.1', $port));
            $this->assertFalse($probe->tcpReachable('::ffff:10.0.0.1', $port));
        } finally {
            fclose($server);
        }
    }

    // ---------------------------------------------------------------
    // F-P-20-18
    // ---------------------------------------------------------------

    public function test_probe_config_is_written_0600_and_directory_retightened_to_0700(): void
    {
        $kit = $this->buildReadyKit();
        $node = EnterpriseInventoryNode::where('kit_id', $kit->id)->whereNotNull('server_id')->firstOrFail();
        $probeUser = $this->makeUser();

        $dir = storage_path('app/enterprise-probes');
        File::ensureDirectoryExists($dir);
        foreach (glob($dir . '/probe-*.json') ?: [] as $stale) {
            unlink($stale); // leftovers from earlier crashed runs are not this test's evidence
        }
        chmod($dir, 0755); // pre-existing loose directory: must be re-tightened
        $marker = storage_path('app/probe-perms-' . bin2hex(random_bytes(4)) . '.txt');

        $fake = storage_path('app/fake-singbox-' . bin2hex(random_bytes(4)) . '.php');
        $script = '#!/usr/bin/env php' . "\n" . <<<'PHP'
<?php
$args = $argv;
$idx = array_search('-c', $args, true);
$file = $args[$idx + 1];
$config = json_decode(file_get_contents($file), true);
$port = $config['inbounds'][0]['listen_port'];
$marker = getenv('PROBE_PERM_MARKER');
file_put_contents($marker, json_encode([
    'file_perms' => substr(sprintf('%o', fileperms($file)), -4),
    'dir_perms' => substr(sprintf('%o', fileperms(dirname($file))), -4),
]));
$server = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
$deadline = time() + 20;
while (time() < $deadline) {
    $conn = @stream_socket_accept($server, 1);
    if ($conn) {
        fwrite($conn, "HTTP/1.1 502 Bad Gateway\r\nContent-Length: 0\r\n\r\n");
        fclose($conn);
    }
}
PHP;
        file_put_contents($fake, $script);
        chmod($fake, 0755);
        putenv('PROBE_PERM_MARKER=' . $marker);
        config(['suzu_endpoint.probe.singbox_binary' => $fake]);
        try {
            $result = (new SingBoxKitProbe())->probeThroughNode($kit, (int) $node->server_id, $probeUser);
            // The fake engine is not a real proxy, so the tunnel check
            // itself fails — what matters is the config file state the
            // engine observed while it ran.
            $this->assertFalse($result['ok']);
            $this->assertFileExists($marker);
            $observed = json_decode(file_get_contents($marker), true);
            $this->assertSame('0600', $observed['file_perms']);
            $this->assertSame('0700', $observed['dir_perms']);
            // The uuid-bearing config is never left behind.
            $this->assertSame([], glob($dir . '/probe-*.json') ?: []);
        } finally {
            putenv('PROBE_PERM_MARKER');
            @unlink($fake);
            @unlink($marker);
        }
    }

    public function test_probe_aborts_cleanly_when_config_write_fails(): void
    {
        $kit = $this->buildReadyKit();
        $node = EnterpriseInventoryNode::where('kit_id', $kit->id)->whereNotNull('server_id')->firstOrFail();
        $probeUser = $this->makeUser();

        $dir = storage_path('app/enterprise-probes');
        File::ensureDirectoryExists($dir);
        chmod($dir, 0700);
        // A real (fake) sing-box binary so the probe gets past the
        // binary check and actually reaches the config write.
        $fake = storage_path('app/fake-singbox-' . bin2hex(random_bytes(4)) . '.php');
        file_put_contents($fake, "#!/usr/bin/env php\n<?php sleep(1);\n");
        chmod($fake, 0755);
        config(['suzu_endpoint.probe.singbox_binary' => $fake]);
        // Block the config write by putting a regular file where the
        // probe directory must be created.
        $backup = $dir . '-bak-' . bin2hex(random_bytes(4));
        rename($dir, $backup);
        file_put_contents($dir, 'not a directory');
        try {
            $result = (new SingBoxKitProbe())->probeThroughNode($kit, (int) $node->server_id, $probeUser);
            $this->assertFalse($result['ok']);
            $this->assertStringContainsString('probe config', (string) $result['error']);
        } finally {
            @unlink($dir);
            rename($backup, $dir);
            @unlink($fake);
        }
    }
}

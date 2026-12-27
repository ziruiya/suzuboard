<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Services\CertCredentialReference;
use App\Services\NodeConfigProjection;
use App\Support\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * BF-B: new nodes are issued their TLS certificate by the panel
 * (central ACME DNS-01) and receive only cert+key content — never
 * a DNS-01 credential.
 *
 * The ACME server and the Cloudflare API are both faked at the
 * Http layer, but the fake ACME server really signs the client's
 * CSR with a test CA, so the whole issuance is cryptographic end
 * to end: order → DNS-01 digest presented as a Cloudflare TXT
 * record → finalize → download → stored pair verifies.
 */
class CentralCertIssuanceTest extends TestCase
{
    use RefreshDatabase;

    private string $caCertPem;
    private string $caKeyPem;
    private string $accountKeyPath;
    private \stdClass $fake;

    protected function setUp(): void
    {
        parent::setUp();

        $setting = new class extends Setting
        {
            public function get(string $key, mixed $default = null): mixed
            {
                return $key === 'machine_cert_email' ? 'ops@suzu.example' : $default;
            }
        };
        app()->instance(Setting::class, $setting);

        $this->accountKeyPath = sys_get_temp_dir() . '/bf-b-acme-' . uniqid() . '/acme-account.pem';
        config()->set('suzu_endpoint.cloudflare.api_token', 'panel-cf-token-not-a-secret');
        config()->set('suzu_endpoint.cloudflare.central_cert', [
            'enabled' => true,
            'acme_directory' => 'https://acme.test/directory',
            'account_key_path' => $this->accountKeyPath,
            'renew_before_days' => 30,
            'propagation_poll_seconds' => 0,
            'propagation_timeout_seconds' => 5,
            'poll_attempts' => 30,
            'poll_interval_seconds' => 0,
            'public_doh_endpoints' => [
                'https://cloudflare-dns.com/dns-query',
                'https://dns.google/resolve',
            ],
            'public_poll_initial_seconds' => 0,
            'public_poll_max_seconds' => 0,
            'public_timeout_seconds' => 5,
            'public_request_timeout_seconds' => 5,
        ]);

        // Test CA used by the fake ACME server (and to seed
        // pre-existing certificates for the renewal tests).
        $caKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($caKey, $caKeyPem);
        $this->caKeyPem = $caKeyPem;
        $caCsr = openssl_csr_new(['commonName' => 'BF-B Test CA'], $caKey, ['digest_alg' => 'sha256']);
        $caCert = openssl_csr_sign($caCsr, null, $caKey, 3650, ['digest_alg' => 'sha256'], 1000);
        openssl_x509_export($caCert, $caCertPem);
        $this->caCertPem = $caCertPem;

        $this->fake = new \stdClass();
        $this->resetFakeState();
    }

    protected function tearDown(): void
    {
        @unlink($this->accountKeyPath);
        @unlink($this->accountKeyPath . '.json');
        @rmdir(dirname($this->accountKeyPath));
        parent::tearDown();
    }

    private function resetFakeState(): void
    {
        $this->fake->acmeDown = false;
        $this->fake->orderDomain = null;
        $this->fake->challengeAnswered = false;
        $this->fake->issuedCertPem = null;
        $this->fake->txtCreate = null;
        $this->fake->txtDeleted = false;
        $this->fake->publicVisibility = 'both';
    }

    // ─── Fakes ────────────────────────────────────────────────────

    private function installFakes(bool $acmeDown = false): void
    {
        $this->resetFakeState();
        $this->fake->acmeDown = $acmeDown;
        Http::fake([
            'acme.test/*' => fn (Request $request) => $this->fakeAcme($request),
            'api.cloudflare.com/*' => fn (Request $request) => $this->fakeCloudflare($request),
            'cloudflare-dns.com/*' => fn (Request $request) => $this->fakeDoh($request, 'cloudflare'),
            'dns.google/*' => fn (Request $request) => $this->fakeDoh($request, 'google'),
            '*' => Http::response(['error' => 'unexpected url'], 404),
        ]);
    }

    private function fakeAcme(Request $request): mixed
    {
        $url = $request->url();
        $nonce = ['Replay-Nonce' => 'nonce-' . bin2hex(random_bytes(6))];
        if ($this->fake->acmeDown) {
            return Http::response(['type' => 'urn:ietf:params:acme:error:serverInternal', 'detail' => 'down'], 500, $nonce);
        }
        if (str_ends_with($url, '/directory')) {
            return Http::response([
                'newNonce' => 'https://acme.test/new-nonce',
                'newAccount' => 'https://acme.test/new-account',
                'newOrder' => 'https://acme.test/new-order',
            ], 200, $nonce);
        }
        if (str_ends_with($url, '/new-nonce')) {
            return Http::response('', 200, $nonce);
        }
        if (str_ends_with($url, '/new-account')) {
            return Http::response(['status' => 'valid'], 201, $nonce + ['Location' => 'https://acme.test/acct/1']);
        }
        if (str_ends_with($url, '/new-order')) {
            $payload = $this->jwsPayload($request);
            $this->fake->orderDomain = $payload['identifiers'][0]['value'] ?? null;
            return Http::response([
                'status' => 'pending',
                'identifiers' => $payload['identifiers'] ?? [],
                'authorizations' => ['https://acme.test/authz/1'],
                'finalize' => 'https://acme.test/finalize/1',
            ], 201, $nonce + ['Location' => 'https://acme.test/order/1']);
        }
        if (str_ends_with($url, '/authz/1')) {
            if ($this->fake->challengeAnswered) {
                return Http::response(['status' => 'valid', 'identifier' => ['type' => 'dns', 'value' => $this->fake->orderDomain]], 200, $nonce);
            }
            return Http::response([
                'status' => 'pending',
                'identifier' => ['type' => 'dns', 'value' => $this->fake->orderDomain],
                'challenges' => [[
                    'type' => 'dns-01', 'status' => 'pending',
                    'url' => 'https://acme.test/chal/1', 'token' => 'test-token-123',
                ]],
            ], 200, $nonce);
        }
        if (str_ends_with($url, '/chal/1')) {
            $this->fake->challengeAnswered = true;
            return Http::response(['type' => 'dns-01', 'status' => 'valid', 'url' => 'https://acme.test/chal/1', 'token' => 'test-token-123'], 200, $nonce);
        }
        if (str_ends_with($url, '/finalize/1')) {
            $payload = $this->jwsPayload($request);
            $der = base64_decode(strtr((string) ($payload['csr'] ?? ''), '-_', '+/'), true);
            $csrPem = "-----BEGIN CERTIFICATE REQUEST-----\n"
                . chunk_split(base64_encode($der), 64, "\n")
                . "-----END CERTIFICATE REQUEST-----\n";
            $this->fake->issuedCertPem = $this->signCsr($csrPem, (string) $this->fake->orderDomain, 90);
            return Http::response([
                'status' => 'valid',
                'authorizations' => ['https://acme.test/authz/1'],
                'finalize' => 'https://acme.test/finalize/1',
                'certificate' => 'https://acme.test/cert/1',
            ], 200, $nonce);
        }
        if (str_ends_with($url, '/order/1')) {
            return Http::response([
                'status' => 'valid',
                'certificate' => 'https://acme.test/cert/1',
            ], 200, $nonce);
        }
        if (str_ends_with($url, '/cert/1')) {
            return Http::response((string) $this->fake->issuedCertPem, 200, $nonce + ['Content-Type' => 'application/pem-certificate-chain']);
        }
        return Http::response(['type' => 'urn:ietf:params:acme:error:malformed', 'detail' => 'unknown acme url ' . $url], 404, $nonce);
    }

    private function fakeCloudflare(Request $request): mixed
    {
        $url = $request->url();
        if (str_contains($url, '/dns_records')) {
            if ($request->method() === 'POST') {
                $this->fake->txtCreate = $request->data();
                return Http::response(['success' => true, 'result' => ['id' => 'rec-1'] + $request->data()]);
            }
            if ($request->method() === 'DELETE') {
                $this->fake->txtDeleted = true;
                return Http::response(['success' => true, 'result' => ['id' => 'rec-1']]);
            }
            $records = $this->fake->txtCreate === null ? [] : [[
                'id' => 'rec-1', 'type' => 'TXT',
                'name' => $this->fake->txtCreate['name'] ?? '',
                'content' => $this->fake->txtCreate['content'] ?? '',
            ]];
            return Http::response(['success' => true, 'result' => $records]);
        }
        return Http::response([
            'success' => true,
            'result' => [['id' => 'zone-suzu', 'name' => 'example.test']],
            'result_info' => ['total_pages' => 1],
        ]);
    }

    /**
     * Public DoH view of the presented TXT record. Which sources
     * serve the digest is steered by $this->fake->publicVisibility
     * ('both' | 'cloudflare' | 'google' | 'none'); a source that
     * does not serve it answers NXDOMAIN, like a resolver that
     * has not converged yet.
     */
    private function fakeDoh(Request $request, string $source): mixed
    {
        $visible = $this->fake->txtCreate !== null
            && ($this->fake->publicVisibility === 'both' || $this->fake->publicVisibility === $source);
        if (!$visible) {
            return Http::response(['Status' => 3, 'Answer' => []], 200);
        }
        return Http::response([
            'Status' => 0,
            'Answer' => [[
                'name' => (string) ($this->fake->txtCreate['name'] ?? ''),
                'type' => 16,
                'TTL' => 60,
                'data' => '"' . (string) ($this->fake->txtCreate['content'] ?? '') . '"',
            ]],
        ], 200);
    }

    private function jwsPayload(Request $request): array
    {
        $payload = (string) ($request['payload'] ?? '');
        if ($payload === '') {
            return [];
        }
        $decoded = json_decode((string) base64_decode(strtr($payload, '-_', '+/')), true);
        return is_array($decoded) ? $decoded : [];
    }

    // ─── Crypto helpers ───────────────────────────────────────────

    private function signCsr(string $csrPem, string $domain, int $days): string
    {
        $cnf = tempnam(sys_get_temp_dir(), 'bf-b-sign-');
        file_put_contents($cnf, "[v3]\nsubjectAltName = DNS:{$domain}\n");
        try {
            $cert = openssl_csr_sign($csrPem, $this->caCertPem, $this->caKeyPem, $days, [
                'config' => $cnf, 'x509_extensions' => 'v3', 'digest_alg' => 'sha256',
            ]);
            $this->assertNotFalse($cert, 'test CA failed to sign: ' . openssl_error_string());
            openssl_x509_export($cert, $pem);
            return $pem;
        } finally {
            @unlink($cnf);
        }
    }

    /** @return array{0: string, 1: string} [cert PEM, key PEM] freshly minted by the test CA */
    private function makeCert(string $domain, int $days): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($key, $keyPem);
        $cnf = tempnam(sys_get_temp_dir(), 'bf-b-csr-');
        file_put_contents($cnf, "[req]\ndistinguished_name = dn\nreq_extensions = ext\n[dn]\n[ext]\nsubjectAltName = DNS:{$domain}\n");
        try {
            $csr = openssl_csr_new(['commonName' => $domain], $key, ['config' => $cnf, 'digest_alg' => 'sha256']);
            openssl_csr_export($csr, $csrPem);
        } finally {
            @unlink($cnf);
        }
        return [$this->signCsr($csrPem, $domain, $days), $keyPem];
    }

    private function seedServer(array $certConfig, string $name = 'node'): Server
    {
        return Server::create([
            'name' => $name, 'type' => Server::TYPE_TROJAN, 'host' => '203.0.113.10',
            'port' => 8443, 'server_port' => 8443, 'rate' => '1', 'group_id' => [1], 'enabled' => true,
            'protocol_settings' => [
                'tls' => 1, 'flow' => null, 'network' => 'grpc',
                'network_settings' => ['serviceName' => 'SuzuStream'],
                'tls_settings' => ['server_name' => (string) ($certConfig['domain'] ?? ''), 'allow_insecure' => false],
                'multiplex' => ['enabled' => false],
            ],
            'cert_config' => $certConfig,
        ]);
    }

    private function centralConfig(string $domain, array $extra = []): array
    {
        return array_merge([
            'cert_mode' => 'content',
            'domain' => $domain,
            'managed_by' => 'central',
            'email' => 'ops@suzu.example',
        ], $extra);
    }

    // ─── Tests ────────────────────────────────────────────────────

    public function test_new_node_config_shapes_carry_no_dns01_credential(): void
    {
        $named = CertCredentialReference::newNodeCertConfig('node1.example.test');
        $this->assertSame('content', $named['cert_mode']);
        $this->assertSame('central', $named['managed_by']);
        $this->assertArrayNotHasKey('dns_env', $named);
        $this->assertArrayNotHasKey('dns_provider', $named);
        $this->assertStringNotContainsString('dns_env', (string) json_encode($named));

        // IP-literal: agent self-issues via HTTP-01, still no DNS-01 credential.
        $ip = CertCredentialReference::newNodeCertConfig('203.0.113.10');
        $this->assertSame('http', $ip['cert_mode']);
        $this->assertSame('central', $ip['managed_by']);
        $this->assertArrayNotHasKey('dns_env', $ip);

        // Switch off: the legacy D-P1-03 shape comes back byte-for-byte in kind.
        config()->set('suzu_endpoint.cloudflare.central_cert.enabled', false);
        Http::fake();
        $legacy = CertCredentialReference::newNodeCertConfig('node1.example.test');
        $this->assertSame('dns', $legacy['cert_mode']);
        $this->assertSame('cloudflare', $legacy['dns_provider']);
        // The byte-for-byte claim above is now actually pinned
        // (F-TP-17-29): domain and email are asserted, and the key set
        // is exact — dns_env joins the shape only when a per-domain
        // token could be minted, which the fakes cannot do, so a
        // regression dropping email or dns_env fails here.
        // R2-P3-C-DA-03 replaced the production root domain in these
        // fixtures with example.test; dnsCertConfig echoes the domain
        // it is given, so the F-TP-17-29 pin follows the fixture input.
        $this->assertSame('node1.example.test', $legacy['domain']);
        $this->assertSame('ops@suzu.example', $legacy['email']);
        $this->assertSame(['cert_mode', 'domain', 'dns_provider', 'email'], array_keys($legacy));
    }

    public function test_projection_delivers_cert_content_and_no_credential(): void
    {
        [$certPem, $keyPem] = $this->makeCert('node1.example.test', 80);
        $server = $this->seedServer($this->centralConfig('node1.example.test', [
            'cert_content' => $certPem, 'key_content' => $keyPem,
        ]));
        $projection = NodeConfigProjection::project($server);
        $this->assertSame($certPem, $projection['cert_config']['cert_content']);
        $this->assertSame($keyPem, $projection['cert_config']['key_content']);
        $this->assertStringNotContainsString('dns_env', (string) json_encode($projection));
        $this->assertStringNotContainsString('CLOUDFLARE_DNS_API_TOKEN', (string) json_encode($projection));
    }

    public function test_maintain_issues_certificate_end_to_end(): void
    {
        $server = $this->seedServer($this->centralConfig('node1.example.test'));
        $this->installFakes();

        $exit = Artisan::call('certs:central-maintain');
        $this->assertSame(0, $exit, Artisan::output());

        $fresh = $server->fresh();
        $cert = $fresh->cert_config;
        $this->assertNotEmpty($cert['cert_content']);
        $this->assertNotEmpty($cert['key_content']);
        $this->assertArrayNotHasKey('dns_env', $cert);
        $this->assertSame('panel-central', $cert['cert_issuer']);
        $this->assertTrue(openssl_x509_check_private_key($cert['cert_content'], $cert['key_content']));
        $parsed = openssl_x509_parse($cert['cert_content']);
        $this->assertStringContainsString('DNS:node1.example.test', (string) ($parsed['extensions']['subjectAltName'] ?? ''));
        $this->assertGreaterThan(time() + 80 * 86400, (int) $parsed['validTo_time_t']);

        // The DNS-01 digest presented to Cloudflare is exactly the
        // RFC 8555 digest for the fake challenge token + the account
        // key the panel generated at the configured path.
        $this->assertNotNull($this->fake->txtCreate);
        $this->assertSame('_acme-challenge.node1.example.test', $this->fake->txtCreate['name']);
        $accountKey = openssl_pkey_get_private((string) file_get_contents($this->accountKeyPath));
        $details = openssl_pkey_get_details($accountKey);
        $b64u = fn (string $bin) => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
        $thumbprint = $b64u(hash('sha256', (string) json_encode([
            'crv' => 'P-256', 'kty' => 'EC',
            'x' => $b64u(str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)),
            'y' => $b64u(str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT)),
        ]), true));
        $expectedDigest = $b64u(hash('sha256', 'test-token-123.' . $thumbprint, true));
        $this->assertSame($expectedDigest, $this->fake->txtCreate['content']);
        // …and the challenge record was cleaned up afterwards.
        $this->assertTrue($this->fake->txtDeleted);
    }

    public function test_maintain_renews_expiring_and_leaves_fresh_alone(): void
    {
        [$oldCert, $oldKey] = $this->makeCert('node2.example.test', 5);
        $expiring = $this->seedServer($this->centralConfig('node2.example.test', [
            'cert_content' => $oldCert, 'key_content' => $oldKey,
        ]), 'expiring');
        [$freshCert, $freshKey] = $this->makeCert('node3.example.test', 80);
        $fresh = $this->seedServer($this->centralConfig('node3.example.test', [
            'cert_content' => $freshCert, 'key_content' => $freshKey,
        ]), 'fresh');
        $this->installFakes();

        $exit = Artisan::call('certs:central-maintain');
        $this->assertSame(0, $exit, Artisan::output());

        $renewed = $expiring->fresh()->cert_config;
        $this->assertNotSame($oldCert, $renewed['cert_content']);
        $this->assertGreaterThan(time() + 60 * 86400, CertCredentialReference::centralContentExpiry($renewed));
        $this->assertSame($freshCert, $fresh->fresh()->cert_config['cert_content']);
    }

    public function test_maintain_failure_keeps_the_stored_certificate(): void
    {
        [$oldCert, $oldKey] = $this->makeCert('node4.example.test', 5);
        $server = $this->seedServer($this->centralConfig('node4.example.test', [
            'cert_content' => $oldCert, 'key_content' => $oldKey,
        ]));
        $this->installFakes(acmeDown: true);

        $exit = Artisan::call('certs:central-maintain');
        $this->assertSame(1, $exit, Artisan::output());
        // Central side down → stored cert_config is byte-identical:
        // the node keeps serving its previous certificate.
        $this->assertSame($oldCert, $server->fresh()->cert_config['cert_content']);
        $this->assertSame($oldKey, $server->fresh()->cert_config['key_content']);
    }

    public function test_maintain_public_visibility_timeout_is_failure_safe(): void
    {
        [$oldCert, $oldKey] = $this->makeCert('node7.example.test', 5);
        $server = $this->seedServer($this->centralConfig('node7.example.test', [
            'cert_content' => $oldCert, 'key_content' => $oldKey,
        ]));
        $before = $server->fresh()->cert_config;

        // The record reads back from the Cloudflare API instantly
        // but no public resolver ever serves it — the 2026-12-13
        // staging failure (F-BFB-3). Issuance must not proceed.
        $config = (array) config('suzu_endpoint.cloudflare.central_cert');
        $config['public_timeout_seconds'] = 1;
        config()->set('suzu_endpoint.cloudflare.central_cert', $config);
        $this->installFakes();
        $this->fake->publicVisibility = 'none';

        $exit = Artisan::call('certs:central-maintain');
        $this->assertSame(1, $exit, Artisan::output());
        // The challenge was never answered...
        $this->assertFalse($this->fake->challengeAnswered);
        // ...the presented TXT record was cleaned up...
        $this->assertTrue($this->fake->txtDeleted);
        // ...and the stored cert_config is byte-identical.
        $this->assertSame($before, $server->fresh()->cert_config);
    }

    public function test_maintain_never_touches_legacy_nodes(): void
    {
        $legacyDns = [
            'cert_mode' => 'dns', 'domain' => 'old.example.test', 'dns_provider' => 'cloudflare',
            'dns_env' => ['CLOUDFLARE_DNS_API_TOKEN' => 'legacy-token'], 'email' => 'ops@suzu.example',
        ];
        $dnsServer = $this->seedServer($legacyDns, 'legacy-dns');
        $httpServer = $this->seedServer(['cert_mode' => 'http', 'domain' => '203.0.113.11'], 'legacy-http');
        $this->installFakes();

        $exit = Artisan::call('certs:central-maintain');
        $this->assertSame(0, $exit, Artisan::output());
        $this->assertSame($legacyDns, $dnsServer->fresh()->cert_config);
        $this->assertSame(['cert_mode' => 'http', 'domain' => '203.0.113.11'], $httpServer->fresh()->cert_config);
    }

    public function test_is_complete_matrix(): void
    {
        [$certPem, $keyPem] = $this->makeCert('node5.example.test', 80);
        [$otherCert, $otherKey] = $this->makeCert('node6.example.test', 80);

        $this->assertFalse(CertCredentialReference::isComplete($this->centralConfig('node5.example.test')));
        $this->assertTrue(CertCredentialReference::isComplete($this->centralConfig('node5.example.test', [
            'cert_content' => $certPem, 'key_content' => $keyPem,
        ])));
        $this->assertFalse(CertCredentialReference::isComplete($this->centralConfig('node5.example.test', [
            'cert_content' => $certPem, 'key_content' => $otherKey, // mismatched pair
        ])));
        $this->assertTrue(CertCredentialReference::isComplete([
            'cert_mode' => 'http', 'domain' => '203.0.113.10', 'managed_by' => 'central',
        ]));
        // Legacy rules unchanged.
        $this->assertTrue(CertCredentialReference::isComplete([
            'cert_mode' => 'dns', 'domain' => 'old.example.test', 'dns_provider' => 'cloudflare',
            'dns_env' => ['CLOUDFLARE_DNS_API_TOKEN' => 'x'], 'email' => 'ops@suzu.example',
        ]));
        $this->assertFalse(CertCredentialReference::isComplete([
            'cert_mode' => 'dns', 'domain' => 'old.example.test', 'dns_provider' => 'cloudflare',
            'email' => 'ops@suzu.example',
        ]));
    }
}

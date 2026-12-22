<?php

namespace Tests\Feature\Server;

use App\Exceptions\ApiException;
use App\Models\Coupon;
use App\Models\Server;
use App\Services\Autoheal\SystemChecks;
use App\Services\Cert\AcmeClient;
use App\Services\Cert\AcmeException;
use App\Services\Cert\CentralCertIssuer;
use App\Services\CertCredentialReference;
use App\Services\CouponService;
use App\Support\Setting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * R2-P2-055 (P-17 singles): F-P-17-01, 10, 11, 14, 22, 23, 25, 30.
 */
class R2P2055P17Test extends TestCase
{
    use RefreshDatabase;

    // F-P-17-01: missing retention config must fall back to the
    // documented 14d/90d, never collapse to 0 (delete-everything).
    public function test_retention_missing_config_uses_documented_defaults(): void
    {
        config()->set('autoheal.retention', []);
        $now = CarbonImmutable::parse('2026-12-01T12:00:00Z');
        $mkObs = function (int $daysAgo) use ($now) {
            DB::table('autoheal_observations')->insert([
                'object_id' => 1, 'source' => 'panel', 'signal' => 'probe.handshake',
                'value' => '{}',
                'observed_at' => $now->subDays($daysAgo)->toDateTimeString(),
                'received_at' => $now->subDays($daysAgo)->toDateTimeString(),
                'evidence_expires_at' => $now->addDays(1)->toDateTimeString(),
            ]);
        };
        $mkEval = function (int $daysAgo) use ($now) {
            DB::table('autoheal_evaluations')->insert([
                'object_id' => 1, 'from_state' => 'HEALTHY', 'to_state' => 'DEGRADED',
                'rule' => 'r', 'evidence' => '{}',
                'evaluated_at' => $now->subDays($daysAgo)->toDateTimeString(),
            ]);
        };
        $mkObs(10);  // inside 14d -> keep
        $mkObs(20);  // outside 14d -> delete
        $mkEval(30); // inside 90d -> keep
        $mkEval(100); // outside 90d -> delete

        $result = (new SystemChecks())->retention($now);

        $this->assertSame(1, $result['observations_deleted']);
        $this->assertSame(1, $result['evaluations_deleted']);
        $this->assertSame(1, DB::table('autoheal_observations')->count());
        $this->assertSame(1, DB::table('autoheal_evaluations')->count());
    }

    // F-P-17-10: exact SAN entry match in AcmeClient.
    public function test_acme_san_check_is_exact_not_substring(): void
    {
        $this->assertFalse(AcmeClient::sanCoversDomain('DNS:example.com.attacker.example', 'example.com'));
        $this->assertTrue(AcmeClient::sanCoversDomain('DNS:example.com', 'example.com'));
        $this->assertTrue(AcmeClient::sanCoversDomain('DNS:other.example, DNS:EXAMPLE.com', 'example.com'));
        $this->assertFalse(AcmeClient::sanCoversDomain('DNS:example.com', 'ample.com'));
    }

    // F-P-17-11: buildCsr rejects cnf-injecting domains, accepts valid ones.
    public function test_build_csr_rejects_injected_domain(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($key, $pem);
        $client = new AcmeClient('https://acme.invalid/directory', $pem);
        $m = new \ReflectionMethod($client, 'buildCsr');
        $m->setAccessible(true);
        try {
            $m->invoke($client, "example.com\n[ext]\nsubjectAltName=DNS:evil.example");
            $this->fail('injected domain must be rejected');
        } catch (\Throwable $e) {
            $this->assertInstanceOf(AcmeException::class, $e instanceof \ReflectionException ? $e->getPrevious() : $e);
        }
        $out = $m->invoke($client, 'node.example.com');
        $this->assertNotEmpty($out[0] ?? $out['csr_pem'] ?? null);
    }

    // F-P-17-14: account key lands with 0600 from the start.
    public function test_account_key_file_is_0600(): void
    {
        $dir = sys_get_temp_dir() . '/p17-key-' . Str::random(8);
        $path = $dir . '/acme-account.pem';
        $m = new \ReflectionMethod(CentralCertIssuer::class, 'loadOrCreateAccountKey');
        $m->setAccessible(true);
        $pem = $m->invoke(null, $path);
        $this->assertStringContainsString('PRIVATE KEY', $pem);
        clearstatcache(true, $path);
        $this->assertSame(0600, fileperms($path) & 0777);
        // second call loads the same key
        $this->assertSame($pem, $m->invoke(null, $path));
        @unlink($path);
        @rmdir($dir);
    }

    private function seedFleetNode(): Server
    {
        return Server::create([
            'name' => 'fleet-node', 'type' => Server::TYPE_VLESS, 'host' => '127.0.0.1',
            'port' => 443, 'server_port' => 443, 'rate' => '1', 'group_id' => [1], 'enabled' => true,
            'cert_config' => [
                'cert_mode' => 'dns', 'domain' => 'old.suzu.club',
                'dns_provider' => 'cloudflare',
                'dns_env' => ['CLOUDFLARE_DNS_API_TOKEN' => 'fleet-secret-token'],
                'email' => 'ops@suzu.example',
            ],
        ]);
    }

    // F-P-17-22: majority() must never hand out the fleet credential.
    public function test_majority_never_returns_dns_env(): void
    {
        $this->seedFleetNode();
        $majority = CertCredentialReference::majority();
        $this->assertNotNull($majority);
        $this->assertArrayNotHasKey('dns_env', $majority);
        $this->assertStringNotContainsString('fleet-secret-token', (string) json_encode($majority));
        $this->assertSame('ops@suzu.example', CertCredentialReference::majorityEmail());
    }

    private function makeCertPem(array $sans): string
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $cnf = tempnam(sys_get_temp_dir(), 'p17-cnf-');
        file_put_contents($cnf, "[req]\ndistinguished_name = dn\nreq_extensions = ext\n[dn]\n[ext]\nsubjectAltName = "
            . implode(',', array_map(fn ($s) => 'DNS:' . $s, $sans)) . "\n");
        try {
            $csr = openssl_csr_new(['commonName' => $sans[0]], $key, ['config' => $cnf, 'digest_alg' => 'sha256']);
            $cert = openssl_csr_sign($csr, null, $key, 365, ['config' => $cnf, 'x509_extensions' => 'ext'], random_int(1000, 999999));
            openssl_x509_export($cert, $pem);
            return $pem;
        } finally {
            @unlink($cnf);
        }
    }

    // F-P-17-23: centralContentCovers exact SAN match.
    public function test_central_content_covers_is_exact_not_substring(): void
    {
        $attacker = ['cert_content' => $this->makeCertPem(['example.com.attacker.example'])];
        $this->assertFalse(CertCredentialReference::centralContentCovers($attacker, 'example.com'));
        $real = ['cert_content' => $this->makeCertPem(['example.com', 'www.example.com'])];
        $this->assertTrue(CertCredentialReference::centralContentCovers($real, 'example.com'));
    }

    // F-P-17-25: unresolvable domain gets NO token even when fleet
    // fallback zones are configured (previously it minted a token
    // scoped to the whole fallback set).
    public function test_mint_for_unresolvable_domain_mints_nothing_even_with_fallback_zones(): void
    {
        $setting = new class extends Setting
        {
            public function get(string $key, mixed $default = null): mixed
            {
                return $default;
            }
        };
        app()->instance(Setting::class, $setting);
        config()->set('suzu_endpoint.cloudflare.node_token', [
            'minting_enabled' => true, 'minter_token' => 'minter-credential',
            'account_id' => 'acc-1', 'name_prefix' => 'suzu-node-',
            'zones' => ['suzu.club', 'example.com'],
        ]);
        Http::fake([
            'api.cloudflare.com/client/v4/zones*' => Http::response([
                'success' => true,
                'result' => [
                    ['id' => 'zone-suzu', 'name' => 'suzu.club'],
                    ['id' => 'zone-other', 'name' => 'example.com'],
                ],
                'result_info' => ['total_pages' => 1],
            ]),
            'api.cloudflare.com/client/v4/accounts/acc-1/tokens/permission_groups*' => Http::response([
                'success' => true,
                'result' => [['id' => 'grp-dns-write', 'name' => 'DNS Write']],
            ]),
            'api.cloudflare.com/client/v4/accounts/acc-1/tokens' => Http::response([
                'success' => true, 'result' => ['value' => 'should-never-be-minted'],
            ]),
        ]);

        $config = CertCredentialReference::dnsCertConfig('node.unrelated.net');

        $this->assertArrayNotHasKey('dns_env', $config);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/accounts/acc-1/tokens') && $r->method() === 'POST');
    }

    // F-P-17-30: negative fixed-amount coupon is rejected, never
    // produces a negative discount that raises the payable total.
    public function test_negative_fixed_coupon_is_rejected(): void
    {
        $now = time();
        $coupon = Coupon::create([
            'code' => 'NEG-' . strtoupper(Str::random(6)), 'name' => 'neg', 'type' => 1,
            'value' => -500, 'show' => 1, 'limit_use' => 100, 'limit_use_with_user' => null,
            'limit_plan_ids' => null, 'limit_period' => null,
            'started_at' => $now - 600, 'ended_at' => $now + 3600,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $service = new CouponService($coupon->code);
        $this->expectException(ApiException::class);
        $service->check();
    }
}

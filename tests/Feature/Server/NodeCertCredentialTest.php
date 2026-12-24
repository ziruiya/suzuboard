<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Services\CertCredentialReference;
use App\Support\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * D-P1-03: a new node's DNS-01 credential is minted for that node
 * alone — never cloned from the fleet's shared token.
 *
 * The anti-clone assertions seed a node carrying the "fleet token"
 * and then prove the issued config neither equals it nor was even
 * influenced by it (minting disabled → no dns_env at all).
 */
class NodeCertCredentialTest extends TestCase
{
    use RefreshDatabase;

    private const FLEET_TOKEN = 'fleet-shared-token-carried-by-37-nodes';
    private const MINTED_TOKEN = 'minted-per-node-token';

    protected function setUp(): void
    {
        parent::setUp();

        // admin_setting() without Redis: an in-memory Setting stub.
        $setting = new class extends Setting
        {
            public function get(string $key, mixed $default = null): mixed
            {
                return $key === 'machine_cert_email' ? 'ops@suzu.example' : $default;
            }
        };
        app()->instance(Setting::class, $setting);

        config()->set('suzu_endpoint.cloudflare.node_token', [
            'minting_enabled' => true,
            'minter_token' => 'minter-credential',
            'account_id' => 'acc-1',
            'name_prefix' => 'suzu-node-',
        ]);
    }

    private function seedFleetNode(): Server
    {
        return Server::create([
            'name' => 'fleet-node', 'type' => Server::TYPE_VLESS, 'host' => '127.0.0.1',
            'port' => 443, 'server_port' => 443, 'rate' => '1', 'group_id' => [1], 'enabled' => true,
            'cert_config' => [
                'cert_mode' => 'dns',
                'domain' => 'old.example.test',
                'dns_provider' => 'cloudflare',
                'dns_env' => ['CLOUDFLARE_DNS_API_TOKEN' => self::FLEET_TOKEN],
                'email' => 'ops@suzu.example',
            ],
        ]);
    }

    private function fakeCloudflareOk(): void
    {
        Http::fake([
            'api.cloudflare.com/client/v4/zones*' => Http::response([
                'success' => true,
                'result' => [
                    ['id' => 'zone-suzu', 'name' => 'example.test'],
                    ['id' => 'zone-other', 'name' => 'example.com'],
                ],
                'result_info' => ['total_pages' => 1],
            ]),
            'api.cloudflare.com/client/v4/accounts/acc-1/tokens/permission_groups*' => Http::response([
                'success' => true,
                'result' => [
                    ['id' => 'grp-read', 'name' => 'DNS Read'],
                    ['id' => 'grp-dns-write', 'name' => 'DNS Write'],
                ],
            ]),
            'api.cloudflare.com/client/v4/accounts/acc-1/tokens' => Http::response([
                'success' => true,
                'result' => ['value' => self::MINTED_TOKEN],
            ]),
        ]);
    }

    public function test_new_node_gets_its_own_minted_token_not_the_fleet_token(): void
    {
        $this->seedFleetNode();
        $this->fakeCloudflareOk();

        $config = CertCredentialReference::dnsCertConfig('hkb.example.test');

        $this->assertSame('dns', $config['cert_mode']);
        $this->assertSame(['CLOUDFLARE_DNS_API_TOKEN' => self::MINTED_TOKEN], $config['dns_env']);
        $this->assertNotSame(self::FLEET_TOKEN, $config['dns_env']['CLOUDFLARE_DNS_API_TOKEN']);
        $this->assertTrue(CertCredentialReference::isComplete($config));

        // The minted token is scoped to the node's own zone only.
        Http::assertSent(function (Request $request) {
            if (!str_ends_with($request->url(), '/accounts/acc-1/tokens') || $request->method() !== 'POST') {
                return false;
            }
            $policies = $request->data()['policies'] ?? [];
            $resources = $policies[0]['resources'] ?? [];
            return array_keys($resources) === ['com.cloudflare.api.account.zone.zone-suzu']
                && ($policies[0]['permission_groups'][0]['id'] ?? null) === 'grp-dns-write'
                && str_contains($request->data()['name'] ?? '', 'hkb.example.test');
        });
    }

    public function test_minting_disabled_issues_no_credential_and_clones_nothing(): void
    {
        $this->seedFleetNode();
        config()->set('suzu_endpoint.cloudflare.node_token.minting_enabled', false);
        Http::fake();

        $config = CertCredentialReference::dnsCertConfig('hkb.example.test');

        $this->assertArrayNotHasKey('dns_env', $config, 'no credential may be issued — least of all a cloned one');
        $this->assertFalse(CertCredentialReference::isComplete($config));
        Http::assertNothingSent();
    }

    public function test_cloudflare_failure_issues_no_credential_and_clones_nothing(): void
    {
        $this->seedFleetNode();
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => false], 500)]);

        $config = CertCredentialReference::dnsCertConfig('hkb.example.test');

        $this->assertArrayNotHasKey('dns_env', $config);
        $this->assertFalse(CertCredentialReference::isComplete($config));
    }

    public function test_domain_outside_all_zones_issues_no_credential(): void
    {
        $this->seedFleetNode();
        $this->fakeCloudflareOk();

        $config = CertCredentialReference::dnsCertConfig('node.unrelated.net');

        $this->assertArrayNotHasKey('dns_env', $config);
    }

    public function test_email_falls_back_to_the_fleet_contact_without_borrowing_its_credential(): void
    {
        $this->seedFleetNode();
        // machine_cert_email unset → the fleet's ACME contact email
        // (metadata, not a secret) may be reused; the token may not.
        $setting = new class extends Setting
        {
            public function get(string $key, mixed $default = null): mixed
            {
                return $default;
            }
        };
        app()->instance(Setting::class, $setting);
        config()->set('suzu_endpoint.cloudflare.node_token.minting_enabled', false);
        Http::fake();

        $config = CertCredentialReference::dnsCertConfig('hkb.example.test');

        $this->assertSame('ops@suzu.example', $config['email']);
        $this->assertArrayNotHasKey('dns_env', $config);
    }
}

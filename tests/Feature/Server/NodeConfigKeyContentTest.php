<?php

namespace Tests\Feature\Server;

use App\Http\Controllers\V1\Server\UniProxyController;
use App\Models\Server;
use App\Models\ServerMachine;
use Illuminate\Http\Request;
use App\Services\NodeCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Redis;
use Tests\Support\NodeRedisFake;
use Tests\TestCase;

/**
 * F-C-01-1 regression: under the v1 UniProxy contract the global server
 * token could pull any node's cert_config.key_content (TLS private key);
 * the "own node only" constraint only held for machine credentials and
 * NodeCredentialService::classify() accepts the global token as 'legacy'.
 * The config response must therefore withhold key_content from legacy
 * (global-token) callers while node-bound credentials (per-node
 * credential, owning machine) keep receiving the full config.
 */
class NodeConfigKeyContentTest extends TestCase
{
    use RefreshDatabase;

    private const CERT = 'FIXTURE-CERT-CONTENT';
    private const KEY = 'FIXTURE-PRIVATE-KEY-CONTENT';

    protected function setUp(): void
    {
        parent::setUp();
        Redis::swap(new NodeRedisFake());
        // Same Redis-less test-environment workaround as NodeCredentialTest.
        config()->set('cache.stores.redis', ['driver' => 'array']);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
        config()->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));
        admin_setting([
            'server_token' => 'global-token',
            'server_ws_enable' => 0,
        ]);
        Bus::fake();
    }

    private function makeServer(array $overrides = []): Server
    {
        return Server::create(array_merge([
            'name' => 'key-node',
            'type' => Server::TYPE_VLESS,
            'host' => 'node.example.test',
            'port' => '443',
            'server_port' => 443,
            'rate' => 1,
            'group_ids' => ['1'],
            'show' => true,
            'enabled' => true,
            'protocol_settings' => [
                'tls' => 2,
                'flow' => 'xtls-rprx-vision',
                'network' => 'tcp',
                'network_settings' => null,
                'tls_settings' => ['server_name' => null, 'allow_insecure' => false],
                'reality_settings' => [
                    'server_name' => 'www.example.test',
                    'server_port' => '443',
                    'public_key' => 'pub',
                    'private_key' => 'priv',
                    'short_id' => 'ab12cd34',
                ],
            ],
            'cert_config' => [
                'cert_mode' => 'content',
                'cert_content' => self::CERT,
                'key_content' => self::KEY,
            ],
        ], $overrides));
    }

    private function v1Config(array $params): \Illuminate\Testing\TestResponse
    {
        return $this->getJson('/api/v1/server/UniProxy/config?' . http_build_query($params));
    }

    private function v2Config(array $params): \Illuminate\Testing\TestResponse
    {
        return $this->getJson('/api/v2/server/config?' . http_build_query($params));
    }

    public function test_global_token_v1_config_omits_key_content(): void
    {
        $node = $this->makeServer();

        $response = $this->v1Config(['token' => 'global-token', 'node_id' => $node->id])
            ->assertOk()
            ->assertJsonPath('cert_config.cert_content', self::CERT);

        $this->assertArrayNotHasKey('key_content', $response->json('cert_config') ?? []);
        $this->assertStringNotContainsString(self::KEY, $response->getContent());
    }

    public function test_node_credential_v1_config_includes_key_content(): void
    {
        $node = $this->makeServer();
        $plain = NodeCredentialService::issue($node);

        $this->v1Config(['token' => $plain, 'node_id' => $node->id])
            ->assertOk()
            ->assertJsonPath('cert_config.cert_content', self::CERT)
            ->assertJsonPath('cert_config.key_content', self::KEY);
    }

    public function test_global_token_v2_config_omits_key_content(): void
    {
        $node = $this->makeServer();

        $response = $this->v2Config(['token' => 'global-token', 'node_id' => $node->id])
            ->assertOk()
            ->assertJsonPath('cert_config.cert_content', self::CERT);

        $this->assertArrayNotHasKey('key_content', $response->json('cert_config') ?? []);
        $this->assertStringNotContainsString(self::KEY, $response->getContent());
    }

    public function test_node_credential_v2_config_includes_key_content(): void
    {
        $node = $this->makeServer();
        $plain = NodeCredentialService::issue($node);

        $this->v2Config(['token' => $plain, 'node_id' => $node->id])
            ->assertOk()
            ->assertJsonPath('cert_config.key_content', self::KEY);
    }

    public function test_machine_credential_v2_config_includes_key_content(): void
    {
        $machine = ServerMachine::create([
            'name' => 'MACHINE-1',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $node = $this->makeServer(['machine_id' => $machine->id]);

        $this->v2Config(['machine_id' => $machine->id, 'token' => 'machine-token', 'node_id' => $node->id])
            ->assertOk()
            ->assertJsonPath('cert_config.key_content', self::KEY);
    }

    public function test_missing_or_wrong_credential_is_rejected_without_key(): void
    {
        $node = $this->makeServer();

        $missing = $this->v1Config(['node_id' => $node->id]);
        $missing->assertUnprocessable();
        $missing->assertJsonValidationErrors(['token']);
        $this->assertStringNotContainsString(self::KEY, $missing->getContent());

        $wrong = $this->v1Config(['token' => 'not-a-token', 'node_id' => $node->id]);
        $wrong->assertUnprocessable();
        $this->assertStringNotContainsString(self::KEY, $wrong->getContent());
    }

    public function test_machine_credential_cannot_pull_other_node_key_content(): void
    {
        $machine = ServerMachine::create([
            'name' => 'MACHINE-OTHER',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $owned = $this->makeServer(['machine_id' => $machine->id]);
        $other = $this->makeServer();

        // A machine credential is bound to the nodes it owns: asking for
        // another node's config must be refused or, at minimum, stripped.
        $response = $this->v2Config(['machine_id' => $machine->id, 'token' => 'machine-token', 'node_id' => $other->id]);

        $this->assertStringNotContainsString(self::KEY, $response->getContent());
        $this->assertTrue(
            $response->getStatusCode() !== 200 || !isset($response->json('cert_config')['key_content']),
            'machine credential received another node key_content (status ' . $response->getStatusCode() . ')'
        );

        // Sanity: the owned node still receives its full config.
        $this->v2Config(['machine_id' => $machine->id, 'token' => 'machine-token', 'node_id' => $owned->id])
            ->assertOk()
            ->assertJsonPath('cert_config.key_content', self::KEY);
    }

    public function test_may_receive_key_content_fails_closed_without_class(): void
    {
        $this->assertFalse(NodeCredentialService::mayReceiveKeyContent(null));
        $this->assertFalse(NodeCredentialService::mayReceiveKeyContent(''));
        $this->assertFalse(NodeCredentialService::mayReceiveKeyContent('legacy'));
        $this->assertFalse(NodeCredentialService::mayReceiveKeyContent('invalid'));
        $this->assertFalse(NodeCredentialService::mayReceiveKeyContent('handshake'));
        $this->assertTrue(NodeCredentialService::mayReceiveKeyContent('node'));
        $this->assertTrue(NodeCredentialService::mayReceiveKeyContent('machine'));
    }

    public function test_controller_without_credential_class_attribute_omits_key_content(): void
    {
        $node = $this->makeServer();

        // Bypass the middleware entirely: no credential_class attribute is
        // recorded on the request, so the controller must fail closed and
        // strip key_content even though the node itself is deliverable.
        $request = Request::create('/api/v1/server/UniProxy/config', 'GET');
        $request->attributes->set('node_info', $node);
        $this->assertNull($request->attributes->get('credential_class'));

        $response = app(UniProxyController::class)->config($request);
        $data = json_decode($response->getContent(), true);

        $this->assertSame(self::CERT, $data['cert_config']['cert_content'] ?? null);
        $this->assertArrayNotHasKey('key_content', $data['cert_config'] ?? []);
        $this->assertStringNotContainsString(self::KEY, $response->getContent());
    }
}

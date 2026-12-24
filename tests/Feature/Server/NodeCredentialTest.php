<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Services\NodeCredentialService;
use App\Services\NodeRegistry;
use App\WebSocket\NodeWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Mockery;
use Tests\TestCase;
use Workerman\Connection\TcpConnection;

class NodeCredentialTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // App\Support\Setting hardcodes Cache::store('redis'); back that
        // store with array so the suite runs without a Redis server.
        // Pattern copied from AgentNodeVisibilityTest.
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

    private function makeServer(string $name): Server
    {
        return Server::create([
            'name' => $name,
            'type' => Server::TYPE_VMESS,
            'host' => '127.0.0.1',
            'port' => 443,
            'server_port' => 443,
            'rate' => '1',
            'group_id' => [1],
            'enabled' => true,
        ]);
    }

    public function test_credential_is_stored_only_as_hash(): void
    {
        $node = $this->makeServer('a');
        $plain = NodeCredentialService::issue($node);
        $node->refresh();
        $this->assertSame(hash('sha256', $plain), $node->node_token_hash);
        $this->assertStringNotContainsString($plain, (string) $node->node_token_hash);
        $this->assertArrayNotHasKey('node_token_hash', $node->toArray());
    }

    public function test_node_credential_authenticates_own_node_v2(): void
    {
        $node = $this->makeServer('a');
        $plain = NodeCredentialService::issue($node);
        $this->postJson('/api/v2/server/report', ['token' => $plain, 'node_id' => $node->id])
            ->assertOk();
    }

    public function test_node_credential_cannot_impersonate_other_node(): void
    {
        $a = $this->makeServer('a');
        $b = $this->makeServer('b');
        $plainA = NodeCredentialService::issue($a);
        NodeCredentialService::issue($b);
        $this->postJson('/api/v2/server/report', ['token' => $plainA, 'node_id' => $b->id])
            ->assertUnprocessable();
    }

    public function test_global_token_rejected_once_node_has_credential(): void
    {
        $node = $this->makeServer('a');
        NodeCredentialService::issue($node);
        $this->postJson('/api/v2/server/report', ['token' => 'global-token', 'node_id' => $node->id])
            ->assertUnprocessable();
    }

    public function test_global_token_still_works_for_unissued_node_during_transition(): void
    {
        $node = $this->makeServer('a');
        $this->postJson('/api/v2/server/report', ['token' => 'global-token', 'node_id' => $node->id])
            ->assertOk();
    }

    public function test_global_token_rejected_after_legacy_deadline(): void
    {
        $node = $this->makeServer('a');
        admin_setting(['server_token_legacy_until' => time() - 10]);
        $this->postJson('/api/v2/server/report', ['token' => 'global-token', 'node_id' => $node->id])
            ->assertUnprocessable();
    }

    public function test_v1_middleware_binds_credential_to_node(): void
    {
        $a = $this->makeServer('a');
        $b = $this->makeServer('b');
        $plainA = NodeCredentialService::issue($a);
        NodeCredentialService::issue($b);
        $this->getJson('/api/v1/server/UniProxy/config?' . http_build_query(['token' => $plainA, 'node_id' => $b->id]))
            ->assertUnprocessable();
        $this->getJson('/api/v1/server/UniProxy/config?' . http_build_query(['token' => 'global-token', 'node_id' => $b->id]))
            ->assertUnprocessable();
    }

    public function test_v1_v2node_type_binds_credential_to_delivered_node(): void
    {
        $a = $this->makeServer('a');
        $b = $this->makeServer('b');
        $plainA = NodeCredentialService::issue($a);
        $plainB = NodeCredentialService::issue($b);

        $middleware = app(\App\Http\Middleware\Server::class);
        $attempt = function (array $params) use ($middleware) {
            $request = \Illuminate\Http\Request::create('/api/v1/server/UniProxy/config', 'GET', $params);
            $delivered = null;
            $middleware->handle($request, function ($req) use (&$delivered) {
                $delivered = $req->attributes->get('node_info');
                return response()->json(['ok' => true]);
            });
            return $delivered;
        };

        // A V1 agent reporting node_type=v2node with its own per-node
        // credential: the credential must be checked against the node
        // the normalized pipeline actually delivers (v2node -> null),
        // not against a divergent raw-input resolution (which finds no
        // node for type=v2node and used to fail-closed with 422 once
        // the node was issued a per-node credential).
        $delivered = $attempt(['token' => $plainA, 'node_id' => $a->id, 'node_type' => 'v2node']);
        $this->assertNotNull($delivered);
        $this->assertSame($a->id, $delivered->id);

        // Another node's credential for the same delivered node is
        // still rejected under node_type=v2node.
        try {
            $attempt(['token' => $plainB, 'node_id' => $a->id, 'node_type' => 'v2node']);
            $this->fail('Expected ValidationException for cross-node credential');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('token', $e->errors());
        }

        // The legacy global token is likewise rejected for an issued
        // node under node_type=v2node (issuance narrowing survives
        // the v2node alias).
        try {
            $attempt(['token' => 'global-token', 'node_id' => $a->id, 'node_type' => 'v2node']);
            $this->fail('Expected ValidationException for global token on issued node');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('token', $e->errors());
        }
    }

    public function test_rotation_previous_credential_works_during_grace_only(): void
    {
        $node = $this->makeServer('a');
        $old = NodeCredentialService::issue($node);
        $new = NodeCredentialService::issue($node->refresh());
        $this->assertTrue(NodeCredentialService::verifyNode($node->refresh(), $new));
        $this->assertTrue(NodeCredentialService::verifyNode($node->refresh(), $old));
        // DB-06 golden: the rotation grace is 24h by spec; pin the literal
        // (was derived from the service's own PREV_GRACE_SECONDS constant).
        $expired = time() + 86400 + 1;
        $this->assertFalse(NodeCredentialService::verifyNode($node->refresh(), $old, $expired));
    }

    public function test_websocket_rejects_cross_node_credential(): void
    {
        $a = $this->makeServer('a');
        $b = $this->makeServer('b');
        $plainA = NodeCredentialService::issue($a);
        NodeCredentialService::issue($b);
        $worker = new NodeWorker('127.0.0.1', 0);
        $conn = Mockery::mock(TcpConnection::class);
        $conn->shouldReceive('close')->once()->with(json_encode([
            'event' => 'error',
            'data' => ['message' => 'invalid token'],
        ]));
        $worker->onWebSocketConnect($conn, '/?' . http_build_query(['token' => $plainA, 'node_id' => $b->id]));

        // The rejection must be side-effect free: the connection was
        // never registered for either node, so it holds no node
        // session state in the registry.
        $this->assertNull(NodeRegistry::get((int) $b->id));
        $this->assertNull(NodeRegistry::get((int) $a->id));
        $this->assertSame(0, NodeRegistry::count());
    }

    public function test_handshake_without_node_still_accepts_global_token(): void
    {
        $this->postJson('/api/v2/server/handshake', ['token' => 'global-token'])->assertOk();
    }
}

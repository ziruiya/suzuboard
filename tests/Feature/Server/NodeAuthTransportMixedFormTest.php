<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\NodeRegistry;
use App\WebSocket\NodeWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Websocket;

/**
 * NODE-AUTH-TRANSPORT-01 (fix A): the new node (xboard-node F-N-24-01)
 * sends the machine token in the X-Machine-Token header while
 * machine_id stays in the body. Strict AuthTransport rejected that
 * mixed form at every node-facing call site - the body field had no
 * header counterpart - so the new node crash-looped on discovery with
 * 403 against both panel generations (deploy-window evidence). The
 * node-facing call sites now use partial transport; these tests pin
 * the pure-header, pure-body and mixed forms at each changed site,
 * plus the negative matrix (verification downstream is unchanged:
 * presented headers are still cross-checked, and the credential is
 * still verified with TokenMatcher + is_active).
 */
class NodeAuthTransportMixedFormTest extends TestCase
{
    use RefreshDatabase;

    /**
     * End-to-end form of the defect: the exact request shape the new
     * node issues for initial discovery must return its node list.
     */
    public function test_new_node_discovery_mixed_form_succeeds(): void
    {
        $machine = $this->machine();
        $node = $this->nodeOn($machine);

        $this->postJson('/api/v2/server/machine/nodes',
            ['machine_id' => $machine->id, 'token' => $machine->token],
            ['X-Machine-Token' => $machine->token])
            ->assertOk()
            ->assertJsonStructure(['nodes', 'base_config' => ['push_interval', 'pull_interval']])
            ->assertJsonFragment(['id' => $node->id]);

        // Machine status report in the same mixed form.
        $this->postJson('/api/v2/server/machine/status', [
            'machine_id' => $machine->id,
            'token' => $machine->token,
            'cpu' => 12.5,
            'mem' => ['total' => 1024, 'used' => 512],
        ], ['X-Machine-Token' => $machine->token])
            ->assertOk()
            ->assertJsonPath('data', true);
    }

    public function test_machine_endpoints_accept_all_three_forms(): void
    {
        $machine = $this->machine();
        $headers = ['X-Machine-Id' => (string) $machine->id, 'X-Machine-Token' => $machine->token];
        $body = ['machine_id' => $machine->id, 'token' => $machine->token];

        foreach (['/api/v2/server/machine/nodes', '/api/v2/server/machine/relay/config'] as $path) {
            // Pure headers.
            $this->postJson($path, [], $headers)->assertOk();
            // Pure body (legacy form).
            $this->postJson($path, $body)->assertOk();
            // Mixed: token header + body credentials (new node form).
            $this->postJson($path, $body, ['X-Machine-Token' => $machine->token])->assertOk();
            // Mixed: id header + body credentials.
            $this->postJson($path, $body, ['X-Machine-Id' => (string) $machine->id])->assertOk();
        }

        $this->postJson('/api/v2/server/machine/relay/config',
            $body, ['X-Machine-Token' => $machine->token])
            ->assertOk()
            ->assertJsonPath('protocol', 'relay.config.v1')
            ->assertJsonPath('machine_id', $machine->id);
    }

    public function test_machine_endpoints_reject_negative_matrix(): void
    {
        $machine = $this->machine();
        $other = $this->machine();
        $path = '/api/v2/server/machine/nodes';

        // Header token disagrees with the body token.
        $this->postJson($path,
            ['machine_id' => $machine->id, 'token' => $machine->token],
            ['X-Machine-Token' => 'wrong-token'])->assertForbidden();
        // Body token disagrees with the header token.
        $this->postJson($path,
            ['machine_id' => $machine->id, 'token' => 'wrong-token'],
            ['X-Machine-Token' => $machine->token])->assertForbidden();
        // Header machine id belongs to another machine than the body's.
        $this->postJson($path,
            ['machine_id' => $machine->id, 'token' => $machine->token],
            ['X-Machine-Id' => (string) $other->id, 'X-Machine-Token' => $machine->token])
            ->assertForbidden();
        // Wrong token on both transports.
        $this->postJson($path,
            ['machine_id' => $machine->id, 'token' => 'wrong-token'],
            ['X-Machine-Token' => 'wrong-token'])->assertForbidden();
        // Missing machine_id: rejected (validation layer).
        $this->postJson($path,
            ['token' => $machine->token],
            ['X-Machine-Token' => $machine->token])->assertStatus(422);

        // Disabled machine in the mixed form.
        $machine->update(['is_active' => false]);
        $this->postJson($path,
            ['machine_id' => $machine->id, 'token' => $machine->token],
            ['X-Machine-Token' => $machine->token])->assertForbidden();
    }

    public function test_server_v2_endpoints_accept_mixed_form(): void
    {
        $machine = $this->machine();
        $node = $this->nodeOn($machine);
        $legacy = ['machine_id' => $machine->id, 'token' => $machine->token];

        // Handshake: token header + query credentials.
        $this->getJson('/api/v2/server/handshake?' . http_build_query($legacy),
            ['X-Machine-Token' => $machine->token])->assertOk();
        // Handshake: lone id header + complete query credentials (the
        // F-P-34 strict pin inverted by fix A; token still verified).
        $this->getJson('/api/v2/server/handshake?' . http_build_query($legacy),
            ['X-Machine-Id' => (string) $machine->id])->assertOk();

        // Node config via the machine branch in the mixed form.
        $this->getJson('/api/v2/server/config?' . http_build_query($legacy + ['node_id' => $node->id]),
            ['X-Machine-Token' => $machine->token])->assertOk();

        // Server-token channel in the mixed form (token header carries
        // the global server token, node_id stays in the query).
        $serverToken = 'server-' . Str::random(32);
        admin_setting(['server_token' => $serverToken]);
        $this->getJson('/api/v2/server/config?' . http_build_query(['node_id' => $node->id, 'token' => $serverToken]),
            ['X-Machine-Token' => $serverToken])->assertOk();
    }

    public function test_server_v2_endpoints_reject_negative_matrix(): void
    {
        $machine = $this->machine();
        $legacy = ['machine_id' => $machine->id, 'token' => $machine->token];

        // Header token disagrees with the query token.
        $this->getJson('/api/v2/server/handshake?' . http_build_query($legacy),
            ['X-Machine-Token' => 'wrong-token'])->assertUnauthorized();

        // Disabled machine in the mixed form.
        $machine->update(['is_active' => false]);
        $this->getJson('/api/v2/server/handshake?' . http_build_query($legacy),
            ['X-Machine-Token' => $machine->token])->assertForbidden();
    }

    public function test_v1_uniproxy_accepts_mixed_server_token_form(): void
    {
        $serverToken = 'server-' . Str::random(32);
        admin_setting(['server_token' => $serverToken]);
        $machine = $this->machine();
        $node = $this->nodeOn($machine);
        $path = '/api/v1/server/UniProxy/config';

        // Legacy pure-query form (no headers) still works.
        $this->getJson($path . '?' . http_build_query(['node_id' => $node->id, 'token' => $serverToken]))
            ->assertOk();
        // Mixed: token header + query node_id/token.
        $this->getJson($path . '?' . http_build_query(['node_id' => $node->id, 'token' => $serverToken]),
            ['X-Machine-Token' => $serverToken])->assertOk();
        // Header token disagrees with the query token.
        $this->getJson($path . '?' . http_build_query(['node_id' => $node->id, 'token' => $serverToken]),
            ['X-Machine-Token' => 'wrong-token'])->assertUnauthorized();
    }

    public function test_websocket_mixed_form_authenticates_and_conflict_closes(): void
    {
        $machine = $this->machine();
        // Same Redis epoch preparation as AuthTransportTest (the fixture
        // machine bypasses the rotation path that keeps DB/Redis epochs
        // in step).
        \Illuminate\Support\Facades\Redis::del('machine:auth_epoch:' . $machine->id);
        $worker = new NodeWorker('127.0.0.1', 0);
        $query = 'machine_id=' . $machine->id . '&token=' . urlencode($machine->token);

        // Mixed form: token only in the header, credentials in query.
        $conn = $this->wsConnection($worker, '/ws?' . $query,
            "X-Machine-Token: {$machine->token}\r\n", true);
        $this->assertSame($machine->id, $conn->machineId);
        NodeRegistry::removeMachine($machine->id, $conn);

        // Header token conflicting with the query token closes.
        $conn = $this->wsConnection($worker, '/ws?' . $query,
            "X-Machine-Token: wrong-token\r\n", false);
        $this->assertFalse(isset($conn->machineId));
    }

    private function wsConnection(NodeWorker $worker, string $uri, string $wireHeaders, bool $succeeds)
    {
        $conn = Mockery::mock(TcpConnection::class);
        $conn->context = new \stdClass();
        $conn->onWebSocketConnect = [$worker, 'onWebSocketConnect'];
        $conn->shouldReceive('consumeRecvBuffer')->atLeast()->once();
        $conn->shouldReceive('send')->atLeast()->once()->with(Mockery::pattern('/^HTTP\/1\.1 101 /'), true);
        if ($succeeds) {
            $conn->shouldReceive('getRemoteIp')->atLeast()->once()->andReturn('127.0.0.1');
            $conn->shouldReceive('send')->atLeast()->once()->with(Mockery::type('string'));
        } else {
            $conn->shouldReceive('close')->atLeast()->once()->with(json_encode([
                'event' => 'error',
                'data' => ['message' => 'invalid credentials'],
            ]));
        }

        $upgrade = "GET {$uri} HTTP/1.1\r\nHost: localhost\r\nConnection: Upgrade\r\n"
            . "Upgrade: websocket\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n";
        Websocket::dealHandshake($upgrade . $wireHeaders . "\r\n", $conn);

        return $conn;
    }

    private function machine(): ServerMachine
    {
        return ServerMachine::create([
            'name' => 'node-auth-mixed-' . Str::random(8),
            'token' => 'node-auth-mixed-' . Str::random(32),
            'is_active' => true,
        ]);
    }

    private function nodeOn(ServerMachine $machine): Server
    {
        return Server::create([
            'name' => 'node-auth-mixed-node',
            'type' => 'vless',
            'host' => 'example.test',
            'port' => 443,
            'server_port' => 443,
            'rate' => 1,
            'group_ids' => [],
            'show' => true,
            'enabled' => true,
            'machine_id' => $machine->id,
        ]);
    }
}

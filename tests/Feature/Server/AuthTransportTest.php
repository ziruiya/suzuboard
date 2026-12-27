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

class AuthTransportTest extends TestCase
{
    use RefreshDatabase;

    public function test_destlog_and_server_v2_accept_headers_and_legacy_credentials(): void
    {
        $machine = $this->machine();
        $legacy = ['machine_id' => $machine->id, 'token' => $machine->token];
        $headers = ['X-Machine-Id' => (string) $machine->id, 'X-Machine-Token' => $machine->token];

        foreach (['/api/v2/diagnostics/destlog/commands', '/api/v2/server/handshake'] as $path) {
            $this->getJson($path, $headers)->assertOk();
            $this->getJson($path . '?' . http_build_query($legacy))->assertOk();
            $this->getJson($path . '?' . http_build_query($legacy), $headers)->assertOk();

            foreach ([
                ['X-Machine-Id' => (string) ($machine->id + 1)],
                ['X-Machine-Token' => ''],
                ['X-Machine-Token' => 'wrong-token'],
            ] as $overrides) {
                $this->getJson($path . '?' . http_build_query($legacy), $overrides + $headers)
                    ->assertUnauthorized();
            }
        }

        $this->postJson('/api/v2/server/handshake?' . http_build_query(['token' => 'shadowed']),
            $legacy, $headers)->assertUnauthorized();

        // NODE-AUTH-TRANSPORT-01 (fix A): ServerV2 is a node-facing call
        // site and now uses partial transport like the Log1/Log3 ingest
        // middleware, so a lone X-Machine-Id header no longer rejects
        // complete, agreeing legacy credentials. The token is still
        // verified downstream (TokenMatcher + is_active); only the
        // strict full-coverage transport shape changed. (Was 401.)
        $this->getJson('/api/v2/server/handshake?' . http_build_query($legacy),
            ['X-Machine-Id' => (string) $machine->id])->assertOk();

        $machine->update(['is_active' => false]);
        $this->getJson('/api/v2/diagnostics/destlog/commands', $headers)->assertForbidden();
        $machine->update(['is_active' => true, 'token' => '']);
        $this->getJson('/api/v2/diagnostics/destlog/commands', $headers)->assertUnauthorized();
    }

    public function test_machine_endpoints_accept_headers_and_reject_conflicting_input(): void
    {
        $machine = $this->machine();
        $headers = ['X-Machine-Id' => (string) $machine->id, 'X-Machine-Token' => $machine->token];

        foreach (['nodes', 'relay/config'] as $path) {
            $path = '/api/v2/server/machine/' . $path;
            $this->postJson($path, [], $headers)->assertOk();
            $this->postJson($path, ['machine_id' => $machine->id, 'token' => $machine->token])->assertOk();
            $this->postJson($path, ['token' => 'conflict'], $headers)->assertForbidden();
        }

        // A 200 alone proves only reachability (F-TP-17-27): the bodies
        // must be this machine's node list and relay config document.
        $this->postJson('/api/v2/server/machine/nodes', [], $headers)
            ->assertOk()
            ->assertJsonStructure(['nodes', 'base_config' => ['push_interval', 'pull_interval']]);
        $this->postJson('/api/v2/server/machine/relay/config', [], $headers)
            ->assertOk()
            ->assertJsonPath('protocol', 'relay.config.v1')
            ->assertJsonPath('machine_id', $machine->id)
            ->assertJsonStructure(['version', 'hash', 'config']);
    }

    public function test_v1_and_v2_node_endpoints_accept_header_credentials(): void
    {
        $serverToken = 'server-' . Str::random(32);
        admin_setting(['server_token' => $serverToken]);
        $machine = $this->machine();
        $node = Server::create([
            'name' => 'auth-transport-node',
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

        $headers = ['X-Node-Id' => (string) $node->id, 'X-Machine-Token' => $serverToken];
        $machineHeaders = ['X-Machine-Id' => (string) $machine->id, 'X-Machine-Token' => $machine->token] + $headers;
        foreach (['/api/v1/server/UniProxy/config', '/api/v2/server/config'] as $path) {
            $this->getJson($path, $headers)->assertOk();
            $this->getJson($path, $machineHeaders)->assertOk();
            $this->getJson($path . '?node_id=' . ($node->id + 1), $headers)->assertUnauthorized();
            $this->getJson($path . '?token=' . $serverToken, $machineHeaders)->assertUnauthorized();
        }
    }

    public function test_workerman_delivers_header_credentials_to_node_worker(): void
    {
        $machine = $this->machine();
        // Environment preparation: MachineAuthEpoch::allows() reads
        // machine:auth_epoch:{id} from the real Redis, and this
        // machine's shared Redis can hold a bumped epoch for the
        // recycled test id from an earlier run (the fixture machine
        // is created directly in the DB, bypassing the rotation path
        // that keeps DB and Redis epochs in step). Clear the key so
        // the gate consults the DB epoch, as it does on a cold cache.
        \Illuminate\Support\Facades\Redis::del('machine:auth_epoch:' . $machine->id);
        $worker = new NodeWorker('127.0.0.1', 0);
        $wireHeaders = "x-mAcHiNe-Id: {$machine->id}\r\nX-Machine-Token: {$machine->token}\r\n";

        foreach (['/ws', '/ws?machine_id=' . $machine->id . '&token=' . $machine->token, '/ws?token=conflict'] as $uri) {
            $conn = Mockery::mock(TcpConnection::class);
            $conn->context = new \stdClass();
            $conn->onWebSocketConnect = [$worker, 'onWebSocketConnect'];
            $conn->shouldReceive('consumeRecvBuffer')->atLeast()->once();
            $conn->shouldReceive('send')->atLeast()->once()->with(Mockery::pattern('/^HTTP\/1\.1 101 /'), true);
            if (str_contains($uri, 'conflict')) {
                $conn->shouldReceive('close')->atLeast()->once()->with(json_encode([
                    'event' => 'error',
                    'data' => ['message' => 'invalid credentials'],
                ]));
            } else {
                $conn->shouldReceive('getRemoteIp')->atLeast()->once()->andReturn('127.0.0.1');
                $conn->shouldReceive('send')->atLeast()->once()->with(json_encode([
                    'event' => 'auth.success',
                    'data' => ['machine_id' => $machine->id, 'node_ids' => []],
                ]));
            }

            $upgrade = "GET {$uri} HTTP/1.1\r\nHost: localhost\r\nConnection: Upgrade\r\n"
                . "Upgrade: websocket\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n";
            Websocket::dealHandshake($upgrade . $wireHeaders . "\r\n", $conn);

            if (!str_contains($uri, 'conflict')) {
                $this->assertSame($machine->id, $conn->machineId);
                NodeRegistry::removeMachine($machine->id, $conn);
            } else {
                $this->assertFalse(isset($conn->machineId));
            }
        }
    }

    private function machine(): ServerMachine
    {
        return ServerMachine::create([
            'name' => 'auth-transport-machine',
            'token' => 'auth-transport-' . Str::random(32),
            'is_active' => true,
        ]);
    }
}

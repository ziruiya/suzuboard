<?php

namespace Tests\Feature\Server;

use App\Models\ServerMachine;
use App\WebSocket\NodeWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;
use Workerman\Connection\TcpConnection;

class PanelDTokenTest extends TestCase
{
    use RefreshDatabase;

    public function test_machine_credentials_fail_closed_across_http_and_websocket(): void
    {
        $machine = ServerMachine::create([
            'name' => 'panel-d-machine',
            'token' => 'Machine-Token',
            'is_active' => true,
        ]);
        $worker = new NodeWorker('127.0.0.1', 0);

        foreach ([
            ['Machine-Token', [], true],
            ['Machine-Token', ['token' => ['Machine-Token']], true],
            ['Machine-Token', ['token' => 123], true],
            ['Machine-Token', ['token' => 'machine-token'], true],
            ['', ['token' => ''], true],
            ['Machine-Token', ['token' => 'Machine-Token'], false],
        ] as [$stored, $credentials, $active]) {
            $machine->update(['token' => $stored, 'is_active' => $active]);
            $payload = ['machine_id' => $machine->id] + $credentials;

            foreach (['nodes', 'relay/config'] as $path) {
                $this->postJson('/api/v2/server/machine/' . $path, $payload)
                    ->assertForbidden()
                    ->assertJsonPath('message', 'Machine not found or disabled');
            }

            $this->postJson('/api/v2/server/handshake', $payload)
                ->assertStatus($active ? 401 : 403)
                ->assertJsonPath('message', $active ? 'Machine not found or invalid token' : 'Machine is disabled');

            $conn = Mockery::mock(TcpConnection::class);
            $conn->shouldReceive('close')->once()->with(json_encode([
                'event' => 'error',
                'data' => ['message' => 'invalid machine credentials'],
            ]));
            $worker->onWebSocketConnect($conn, '/?' . http_build_query($payload));
        }
    }

    public function test_server_tokens_fail_closed_in_both_middleware_versions(): void
    {
        foreach ([
            ['', ['token' => '']],
            ['', ['token' => 'Server-Token']],
            [123, ['token' => '123']],
            ['Server-Token', []],
            ['Server-Token', ['token' => ['Server-Token']]],
            ['Server-Token', ['token' => 'server-token']],
        ] as [$stored, $credentials]) {
            admin_setting(['server_token' => $stored]);

            $this->getJson('/api/v1/server/UniProxy/config?' . http_build_query(['node_id' => 1] + $credentials))
                ->assertUnprocessable();
            $this->postJson('/api/v2/server/handshake', $credentials)
                ->assertUnprocessable();
        }
    }
}

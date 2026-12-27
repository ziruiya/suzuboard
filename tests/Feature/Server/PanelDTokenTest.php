<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Support\Setting;
use App\WebSocket\NodeWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;
use Workerman\Connection\TcpConnection;

class PanelDTokenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Same Redis-less test-environment workaround as
        // NodeCredentialTest: Setting hardcodes the redis cache store.
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(Setting::class);
    }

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

    public function test_valid_machine_and_server_token_credentials_are_accepted(): void
    {
        // Positive controls for the fail-closed cases below: correctly
        // presented credentials must still be accepted, so an
        // implementation that degenerated into rejecting everything
        // would fail here.
        $machine = ServerMachine::create([
            'name' => 'panel-d-ok-machine',
            'token' => 'Machine-Token',
            'is_active' => true,
        ]);
        $payload = ['machine_id' => $machine->id, 'token' => 'Machine-Token'];

        $this->postJson('/api/v2/server/machine/nodes', $payload)->assertOk();
        $this->postJson('/api/v2/server/handshake', $payload)
            ->assertOk()
            ->assertJsonPath('websocket.enabled', false);

        admin_setting(['server_token' => 'Server-Token', 'server_ws_enable' => 0]);
        $this->postJson('/api/v2/server/handshake', ['token' => 'Server-Token'])
            ->assertOk()
            ->assertJsonPath('websocket.enabled', false);

        $node = Server::create([
            'name' => 'panel-d-node', 'type' => Server::TYPE_VMESS, 'host' => '127.0.0.1',
            'port' => 443, 'server_port' => 443, 'rate' => '1', 'group_id' => [1], 'enabled' => true,
        ]);
        $this->postJson('/api/v2/server/report', ['token' => 'Server-Token', 'node_id' => $node->id])
            ->assertOk()
            ->assertJson(['data' => true]);
    }

    public function test_server_tokens_fail_closed_in_both_middleware_versions(): void
    {
        foreach ([
            ['', ['token' => '']],
            ['', ['token' => 'Server-Token']],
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

        // Type-juggling case, re-pinned to where the guard actually
        // lives in the merged stack: the settings layer stringifies
        // scalar values at its boundary (v2_settings.value is a text
        // column and createOrUpdate only json_encodes arrays), so a
        // server_token written as int 123 reaches every matcher as
        // the string '123' and a stored-side int is unobservable.
        // The reachable juggling surface is the submission side:
        // TokenMatcher::matches and both middlewares' validation
        // require the submitted token to be a string, so an int
        // submission against a string token must fail closed (422).
        // (The V1 leg takes its token from the query string, which
        // cannot carry a non-string; the array-token case above
        // covers its non-string shape.)
        admin_setting(['server_token' => 'Server-Token']);
        $this->postJson('/api/v2/server/handshake', ['token' => 123])
            ->assertUnprocessable();
    }
}

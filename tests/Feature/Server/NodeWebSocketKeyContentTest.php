<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\DeviceStateService;
use App\Services\NodeCredentialService;
use App\Services\NodeRegistry;
use App\Services\NodeSyncService;
use App\WebSocket\NodeEventHandlers;
use App\WebSocket\NodeWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Redis;
use Mockery;
use Tests\Support\NodeRedisFake;
use Tests\TestCase;
use Workerman\Connection\TcpConnection;

/**
 * F-C-01-1 regression (WS side): the WebSocket channel must apply the
 * same rule as UniProxyController::config. A connection authenticated
 * with the legacy global server token stays connected (dual-accept
 * transition form) but every sync.config snapshot pushed over it --
 * the initial full sync on connect and later NodeSyncService mirror
 * pushes forwarded by the worker -- must have cert_config.key_content
 * removed. A per-node credential connection keeps the full snapshot.
 */
class NodeWebSocketKeyContentTest extends TestCase
{
    use RefreshDatabase;

    private const CERT = 'FIXTURE-CERT-CONTENT';
    private const KEY = 'FIXTURE-PRIVATE-KEY-CONTENT';

    /** @var int[] */
    private array $registeredNodeIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        Redis::swap(new NodeRedisFake());
        config()->set('cache.stores.redis', ['driver' => 'array']);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
        config()->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));
        admin_setting([
            'server_token' => 'global-token',
            'server_ws_enable' => 0,
        ]);
        Bus::fake();

        $devices = Mockery::mock(DeviceStateService::class);
        $devices->shouldReceive('clearAllNodeDevices')->andReturn([]);
        $this->app->instance(DeviceStateService::class, $devices);
    }

    protected function tearDown(): void
    {
        foreach ($this->registeredNodeIds as $nodeId) {
            NodeRegistry::remove($nodeId);
        }
        parent::tearDown();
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

    /** Mock connection that records every frame written to it. */
    private function recordingConnection(array &$frames): TcpConnection
    {
        $conn = Mockery::mock(TcpConnection::class);
        $conn->shouldReceive('getRemoteIp')->andReturn('127.0.0.1');
        $conn->shouldReceive('close')->andReturnNull();
        $conn->shouldReceive('getSendBufferQueueSize')->andReturn(0);
        $conn->shouldReceive('send')->andReturnUsing(function (string $payload) use (&$frames) {
            $frames[] = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
            return true;
        });
        return $conn;
    }

    /**
     * Run the real WS handshake for a standalone node connection and then
     * fire the deferred onWebSocketConnected callback, which is what
     * pushes auth.success + the initial full sync.
     *
     * @return array{0: NodeWorker, 1: TcpConnection}
     */
    private function connectNode(Server $node, string $token, array &$frames): array
    {
        $worker = new NodeWorker('127.0.0.1', 0);
        $conn = $this->recordingConnection($frames);
        $worker->onWebSocketConnect($conn, '/?' . http_build_query([
            'node_id' => $node->id,
            'token' => $token,
        ]));
        $this->registeredNodeIds[] = (int) $node->id;
        $this->assertSame($conn, NodeRegistry::get((int) $node->id));

        ($conn->onWebSocketConnected)($conn);

        return [$worker, $conn];
    }

    private function configFrame(array $frames): array
    {
        foreach ($frames as $frame) {
            if (($frame['event'] ?? null) === 'sync.config') {
                return $frame;
            }
        }
        $this->fail('no sync.config frame was pushed; got events: ' . implode(',', array_column($frames, 'event')));
    }

    public function test_legacy_ws_connection_snapshot_omits_key_content(): void
    {
        $node = $this->makeServer();
        $frames = [];
        [, $conn] = $this->connectNode($node, 'global-token', $frames);

        // The class is stamped once at authentication time.
        $this->assertSame('legacy', $conn->credentialClass);

        $frame = $this->configFrame($frames);
        $this->assertSame(self::CERT, $frame['data']['config']['cert_config']['cert_content'] ?? null);
        $this->assertArrayNotHasKey('key_content', $frame['data']['config']['cert_config'] ?? []);
        $this->assertStringNotContainsString(self::KEY, json_encode($frames));
    }

    public function test_node_credential_ws_connection_snapshot_includes_key_content(): void
    {
        $node = $this->makeServer();
        $plain = NodeCredentialService::issue($node);
        $frames = [];
        [, $conn] = $this->connectNode($node, $plain, $frames);

        $this->assertSame('node', $conn->credentialClass);

        $frame = $this->configFrame($frames);
        $this->assertSame(self::KEY, $frame['data']['config']['cert_config']['key_content'] ?? null);
    }

    public function test_mirror_push_forwarded_to_legacy_connection_omits_key_content(): void
    {
        $node = $this->makeServer();
        $frames = [];
        [, $conn] = $this->connectNode($node, 'global-token', $frames);
        $frames = [];

        // Simulate a later config change: NodeSyncService builds the full
        // snapshot in the app process and publishes it on the Redis
        // node:push channel; the worker forwards it to this connection.
        $node->forceFill(['server_port' => 8443])->saveQuietly();
        $snapshot = NodeSyncService::snapshot((int) $node->id, 'sync.config');
        $this->assertSame(self::KEY, $snapshot['config']['cert_config']['key_content'] ?? null);

        (new NodeWorker('127.0.0.1', 0))->onRedisPush(json_encode([
            'node_id' => $node->id,
            'event' => 'sync.config',
            'data' => $snapshot,
        ], JSON_THROW_ON_ERROR));

        $frame = $this->configFrame($frames);
        $this->assertSame(8443, $frame['data']['config']['server_port'] ?? null);
        $this->assertArrayNotHasKey('key_content', $frame['data']['config']['cert_config'] ?? []);
        $this->assertStringNotContainsString(self::KEY, json_encode($frames));
    }

    public function test_machine_credential_ws_connection_snapshot_includes_key_content(): void
    {
        $machine = ServerMachine::create([
            'name' => 'MACHINE-WS',
            'token' => 'machine-token',
            'is_active' => true,
        ]);
        $node = $this->makeServer(['machine_id' => $machine->id]);
        $frames = [];
        $conn = $this->recordingConnection($frames);
        $worker = new NodeWorker('127.0.0.1', 0);
        $worker->onWebSocketConnect($conn, '/?' . http_build_query([
            'machine_id' => $machine->id,
            'token' => 'machine-token',
        ]));
        $this->registeredNodeIds[] = (int) $node->id;

        // Machine connections are stamped 'machine' at authentication
        // time and registered for every node the machine owns.
        $this->assertSame('machine', $conn->credentialClass);
        $this->assertSame($conn, NodeRegistry::get((int) $node->id));

        ($conn->onWebSocketConnected)($conn);

        // The WS snapshot path applies the same rule as the HTTP side
        // (NodeConfigKeyContentTest machine case): the owning machine
        // receives the full config, key_content included.
        $frame = $this->configFrame($frames);
        $this->assertSame(self::KEY, $frame['data']['config']['cert_config']['key_content'] ?? null);

        NodeRegistry::removeMachine((int) $machine->id, $conn);
    }

    public function test_unclassified_connection_snapshot_omits_key_content(): void
    {
        $node = $this->makeServer();
        $frames = [];
        $conn = $this->recordingConnection($frames);
        // No credentialClass was ever stamped on this connection:
        // the push path must fail closed.
        NodeRegistry::add((int) $node->id, $conn);
        $this->registeredNodeIds[] = (int) $node->id;

        NodeEventHandlers::pushSnapshot((int) $node->id, 'sync.config');

        $frame = $this->configFrame($frames);
        $this->assertArrayNotHasKey('key_content', $frame['data']['config']['cert_config'] ?? []);
        $this->assertStringNotContainsString(self::KEY, json_encode($frames));
    }
}

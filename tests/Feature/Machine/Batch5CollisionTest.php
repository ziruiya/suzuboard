<?php

namespace Tests\Feature\Machine;

use App\Models\Server;
use App\Services\DeviceStateService;
use App\Services\NodeRegistry;
use App\WebSocket\NodeWorker;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Workerman\Connection\TcpConnection;

/**
 * Batch 5 item B5-3 (P4-WS-02) regression: two-node collision fixture.
 * Node A's legacy code equals node B's primary key;
 * connecting with that number must register everything under A's
 * resolved primary key and leave B completely untouched.
 */
class Batch5CollisionTest extends MachineTestCase
{
    public function test_two_node_collision_registers_under_resolved_node_only(): void
    {
        $nodeA = $this->vipServer;

        $nodeB = Server::create([
            'name' => '碰撞节点 B',
            'type' => Server::TYPE_VLESS,
            'host' => 'b.example.test',
            'port' => '443',
            'server_port' => 443,
            'group_ids' => [(string) $this->vipGroup->id],
            'show' => true,
            'enabled' => true,
            'machine_id' => $this->vipMachine->id,
            'rate' => 5,
            'sort' => 402,
            'protocol_settings' => $nodeA->protocol_settings,
        ]);

        $collision = $nodeB->id;
        $this->assertNotSame($nodeA->id, $collision);
        $nodeA->forceFill(['code' => $collision, 'show' => true])->save();

        // F-TP-08-25: the standalone server credential is generated
        // per run; no credential-shaped string lives in the repo.
        $serverToken = 'fixture-' . bin2hex(random_bytes(16));
        admin_setting(['server_token' => $serverToken]);
        Cache::put("node_ws_alive:{$collision}", 'untouched', 60);
        $this->assertNull(NodeRegistry::get($collision));

        $devices = Mockery::mock(DeviceStateService::class);
        // F-TP-08-26: at-least-once, not exactly-once — the contract is
        // that a fresh connection clears the node's devices; a future
        // legitimate second clear (e.g. a reconnect path) must not
        // fail this test as a mock-expectation error.
        $devices->shouldReceive('clearAllNodeDevices')->atLeast()->once()->with($nodeA->id)->andReturn([]);
        $this->app->instance(DeviceStateService::class, $devices);

        $worker = new NodeWorker('127.0.0.1', 0);
        $conn = Mockery::mock(TcpConnection::class);
        $conn->shouldReceive('getRemoteIp')->andReturn('127.0.0.1');
        $worker->onWebSocketConnect($conn, '/?' . http_build_query([
            'node_id' => $collision,
            'token' => $serverToken,
        ]));

        // Everything lands under A's resolved primary key...
        $this->assertSame($nodeA->id, $conn->nodeId);
        $this->assertSame($conn, NodeRegistry::get($nodeA->id));
        $this->assertTrue((bool) Cache::get("node_ws_alive:{$nodeA->id}"));

        // ...and B (whose primary key is the requested number) is untouched.
        $this->assertNull(NodeRegistry::get($collision));
        $this->assertSame('untouched', Cache::get("node_ws_alive:{$collision}"));

        NodeRegistry::remove($nodeA->id);
    }

    // F-TP-08-27: the collision path must authenticate BEFORE it
    // registers anything — a wrong or missing token carrying the
    // collision number must be refused and must leave both nodes'
    // runtime state exactly as it was.
    public function test_collision_connect_with_wrong_or_missing_token_registers_nothing(): void
    {
        $nodeA = $this->vipServer;
        $nodeB = Server::create([
            'name' => '碰撞节点 B（鉴权）',
            'type' => Server::TYPE_VLESS,
            'host' => 'b-auth.example.test',
            'port' => '443',
            'server_port' => 443,
            'group_ids' => [(string) $this->vipGroup->id],
            'show' => true,
            'enabled' => true,
            'machine_id' => $this->vipMachine->id,
            'rate' => 5,
            'sort' => 403,
            'protocol_settings' => $nodeA->protocol_settings,
        ]);
        $collision = $nodeB->id;
        $nodeA->forceFill(['code' => $collision, 'show' => true])->save();

        admin_setting(['server_token' => 'fixture-' . bin2hex(random_bytes(16))]);
        Cache::put("node_ws_alive:{$collision}", 'untouched', 60);

        $devices = Mockery::mock(DeviceStateService::class);
        $devices->shouldNotReceive('clearAllNodeDevices');
        $this->app->instance(DeviceStateService::class, $devices);

        $worker = new NodeWorker('127.0.0.1', 0);
        foreach ([['node_id' => $collision, 'token' => 'wrong-' . bin2hex(random_bytes(8))],
                     ['node_id' => $collision]] as $params) {
            $conn = Mockery::mock(TcpConnection::class);
            $conn->shouldReceive('getRemoteIp')->andReturn('127.0.0.1');
            $conn->shouldReceive('close')->atLeast()->once();
            $worker->onWebSocketConnect($conn, '/?' . http_build_query($params));

            $this->assertNull(NodeRegistry::get($nodeA->id));
            $this->assertNull(NodeRegistry::get($collision));
            $this->assertSame('untouched', Cache::get("node_ws_alive:{$collision}"));
            $this->assertFalse((bool) Cache::get("node_ws_alive:{$nodeA->id}"));
        }
    }
}

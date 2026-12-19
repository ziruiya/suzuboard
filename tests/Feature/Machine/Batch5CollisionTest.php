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

        admin_setting(['server_token' => 'test-only-standalone-token']);
        Cache::put("node_ws_alive:{$collision}", 'untouched', 60);
        $this->assertNull(NodeRegistry::get($collision));

        $devices = Mockery::mock(DeviceStateService::class);
        $devices->shouldReceive('clearAllNodeDevices')->once()->with($nodeA->id)->andReturn([]);
        $this->app->instance(DeviceStateService::class, $devices);

        $worker = new NodeWorker('127.0.0.1', 0);
        $conn = Mockery::mock(TcpConnection::class);
        $conn->shouldReceive('getRemoteIp')->andReturn('127.0.0.1');
        $worker->onWebSocketConnect($conn, '/?' . http_build_query([
            'node_id' => $collision,
            'token' => 'test-only-standalone-token',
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
}

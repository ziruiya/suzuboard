<?php

namespace Tests\Feature\Machine;

use App\Services\DeviceStateService;
use App\WebSocket\NodeWorker;
use Illuminate\Support\Facades\Redis;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\NodeRedisFake;
use Workerman\Connection\TcpConnection;

class NodeAliveSnapshotTest extends MachineTestCase
{
    public static function transports(): iterable
    {
        yield 'REST report' => ['report'];
        yield 'REST alive' => ['alive'];
        yield 'WebSocket' => ['ws'];
    }

    #[DataProvider('transports')]
    public function test_complete_reports_replace_and_unmarked_reports_only_refresh(string $transport): void
    {
        $redis = new NodeRedisFake();
        Redis::swap($redis);
        $nodeId = $this->vipServer->id;
        $one = $this->makeUser();
        $two = $this->makeUser();

        $this->report($transport, [
            $one->id => ['192.0.2.10', '192.0.2.11'],
            $two->id => ['192.0.2.12'],
        ], true);
        // DB-06: the "stale entry from another node" is seeded through a
        // real report from node 999 (complete snapshot), not by hand-writing
        // the internal Redis hash field format ('999:192.0.2.20') into the
        // fake's storage the way the implementation happens to lay it out.
        $staleConn = Mockery::mock(TcpConnection::class);
        $staleConn->nodeId = 999;
        (new NodeWorker('127.0.0.1', 0))->onMessage($staleConn, json_encode([
            'event' => 'report.devices',
            'data' => ['devices' => [$two->id => ['192.0.2.20']], 'alive_complete' => true],
        ]));

        $this->report($transport, [$one->id => ['192.0.2.11:443']], null);
        $this->report($transport, [$one->id => []], null);
        $this->assertArrayHasKey("{$nodeId}:192.0.2.10", $redis->hgetall('user_devices:' . $one->id));
        $this->assertArrayHasKey("{$nodeId}:192.0.2.12", $redis->hgetall('user_devices:' . $two->id));
        // F-TP-09-17: unmarked reports only refresh — the device sets
        // must be EXACTLY the reported ones, no silent additions.
        $oneKeys = array_keys($redis->hgetall('user_devices:' . $one->id));
        sort($oneKeys);
        $this->assertSame(["{$nodeId}:192.0.2.10", "{$nodeId}:192.0.2.11"], $oneKeys);
        $twoKeys = array_keys($redis->hgetall('user_devices:' . $two->id));
        sort($twoKeys);
        $expectedTwo = ["{$nodeId}:192.0.2.12", '999:192.0.2.20'];
        sort($expectedTwo);
        $this->assertSame($expectedTwo, $twoKeys);

        $this->report($transport, [$one->id => ['192.0.2.11:443']], true);
        $this->assertSame(["{$nodeId}:192.0.2.11"], array_keys($redis->hgetall('user_devices:' . $one->id)));
        $this->assertSame(['999:192.0.2.20'], array_keys($redis->hgetall('user_devices:' . $two->id)));
        $this->assertSame(1, $one->fresh()->online_count);

        $this->report($transport, [], true);
        $this->assertSame([], $redis->hgetall('user_devices:' . $one->id));
        $this->assertSame(['999:192.0.2.20'], array_keys($redis->hgetall('user_devices:' . $two->id)));
        $this->assertSame(0, $one->fresh()->online_count);
    }

    public function test_report_and_alive_reject_wrong_or_missing_token(): void
    {
        // F-TP-09-18: the device-report endpoints must reject bad
        // credentials (probed ground truth: 401 'Machine not found
        // or invalid token') and write nothing.
        $redis = new NodeRedisFake();
        Redis::swap($redis);
        $one = $this->makeUser();

        foreach (['report', 'alive'] as $transport) {
            foreach (['wrong-token', null] as $badToken) {
                $query = http_build_query(array_filter([
                    'machine_id' => $this->vipMachine->id,
                    'node_id' => $this->vipServer->id,
                    'token' => $badToken,
                ], fn($v) => $v !== null));
                $data = $transport === 'alive' ? [$one->id => ['192.0.2.10']] : ['alive' => [$one->id => ['192.0.2.10']]];
                $response = $this->postJson("/api/v2/server/{$transport}?{$query}", $data);
                $response->assertStatus(401);
                $this->assertSame('Machine not found or invalid token', $response->json('message'));
            }
        }
        $this->assertSame([], $redis->hgetall('user_devices:' . $one->id));
        $this->assertSame(0, (int) $one->fresh()->online_count);
    }

    public function test_unauthenticated_websocket_connection_cannot_report_devices(): void
    {
        // F-TP-09-19: a connection that never completed the WS
        // handshake must not be able to push device reports.
        $redis = new NodeRedisFake();
        Redis::swap($redis);
        $one = $this->makeUser();
        $conn = Mockery::mock(TcpConnection::class);
        (new NodeWorker('127.0.0.1', 0))->onMessage($conn, json_encode([
            'event' => 'report.devices', 'data' => ['node_id' => $this->vipServer->id, 'devices' => [$one->id => ['192.0.2.10']], 'alive_complete' => true],
        ], JSON_THROW_ON_ERROR));
        $this->assertSame([], $redis->hgetall('user_devices:' . $one->id));
        $this->assertSame(0, (int) $one->fresh()->online_count);
    }

    private ?TcpConnection $wsConn = null;

    private function wsConnection(): TcpConnection
    {
        if ($this->wsConn !== null) {
            return $this->wsConn;
        }
        // F-TP-09-19: go through the real machine handshake instead
        // of stamping nodeId onto the connection by hand. The
        // handshake's clearAllNodeDevices needs Redis keys() (absent
        // from NodeRedisFake), so it is stubbed for the connect only
        // and the real service is restored for message handling.
        $deviceService = Mockery::mock(DeviceStateService::class);
        $deviceService->shouldReceive('clearAllNodeDevices')->zeroOrMoreTimes()->andReturn([]);
        $this->app->instance(DeviceStateService::class, $deviceService);

        $conn = Mockery::mock(TcpConnection::class);
        $conn->shouldReceive('getRemoteIp')->andReturn('127.0.0.1');
        $conn->shouldReceive('close')->zeroOrMoreTimes();
        (new NodeWorker('127.0.0.1', 0))->onWebSocketConnect($conn, '/?' . http_build_query([
            'machine_id' => $this->vipMachine->id,
            'token' => $this->vipMachine->token,
        ]));
        $this->app->forgetInstance(DeviceStateService::class);
        $this->assertSame($this->vipMachine->id, $conn->machineId ?? null, 'WS handshake must authenticate the machine');
        $this->assertContains($this->vipServer->id, $conn->machineNodeIds ?? [], 'WS handshake must bind the node to the connection');
        return $this->wsConn = $conn;
    }

    private function report(string $transport, array $users, ?bool $complete): void
    {
        $marker = $complete === null ? [] : ['alive_complete' => $complete];
        if ($transport === 'ws') {
            (new NodeWorker('127.0.0.1', 0))->onMessage($this->wsConnection(), json_encode([
                'event' => 'report.devices', 'data' => ['node_id' => $this->vipServer->id, 'devices' => $users] + $marker,
            ], JSON_THROW_ON_ERROR));
            return;
        }

        $query = http_build_query([
            'machine_id' => $this->vipMachine->id,
            'node_id' => $this->vipServer->id,
            'token' => $this->vipMachine->token,
        ]);
        $data = $transport === 'alive' && $complete === null ? $users : ['alive' => $users] + $marker;
        $this->postJson("/api/v2/server/{$transport}?{$query}", $data)->assertOk();
    }
}

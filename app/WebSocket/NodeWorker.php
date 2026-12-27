<?php

namespace App\WebSocket;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\DevicePushDelivery;
use App\Services\DeviceStateService;
use App\Services\MachineAuthEpoch;
use App\Services\NodeCredentialService;
use App\Services\NodeRegistry;
use App\Services\ServerService;
use App\Support\AuthTransport;
use App\Support\TokenMatcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;
use Workerman\Timer;
use Workerman\Worker;

class NodeWorker
{
    private const AUTH_TIMEOUT = 10;
    private const PING_INTERVAL = 55;

    public const HEARTBEAT_CACHE_KEY = 'ws_server:heartbeat';
    private const HEARTBEAT_INTERVAL = 10;
    private const HEARTBEAT_TTL = 30;

    private Worker $worker;

    private array $handlers = [
        'pong' => [NodeEventHandlers::class, 'handlePong'],
        'node.status' => [NodeEventHandlers::class, 'handleNodeStatus'],
        'report.devices' => [NodeEventHandlers::class, 'handleDeviceReport'],
        'request.devices' => [NodeEventHandlers::class, 'handleDeviceRequest'],
    ];

    public function __construct(string $host, int $port)
    {
        $this->worker = new Worker("websocket://{$host}:{$port}");
        $this->worker->count = 1;
        $this->worker->name = 'ws-node-server'; // F-P-34-40: neutral name, was 'xboard-ws-server' (product fingerprint in process lists)
    }

    public function run(): void
    {
        $this->setupLogging();
        $this->setupCallbacks();
        Worker::runAll();
    }

    private function setupLogging(): void
    {
        $logPath = storage_path('logs');
        if (!is_dir($logPath)) {
            mkdir($logPath, 0755, true); // F-P-34-39: was 0777 (world-writable log/pid directory)
        }
        Worker::$logFile = $logPath . '/ws-node-server.log'; // F-P-34-40: renamed from xboard-ws-server.log
        Worker::$pidFile = $logPath . '/ws-node-server.pid'; // F-P-34-40: renamed from xboard-ws-server.pid
    }

    private function setupCallbacks(): void
    {
        $this->worker->onWorkerStart = [$this, 'onWorkerStart'];
        $this->worker->onConnect = [$this, 'onConnect'];
        $this->worker->onWebSocketConnect = [$this, 'onWebSocketConnect'];
        $this->worker->onMessage = [$this, 'onMessage'];
        $this->worker->onClose = [$this, 'onClose'];
    }

    public function onWorkerStart(Worker $worker): void
    {
        Log::info("[WS] Worker started, pid={$worker->id}");
        $this->subscribeRedis();
        $this->setupTimers();
    }

    private function setupTimers(): void
    {
        Cache::put(self::HEARTBEAT_CACHE_KEY, time(), self::HEARTBEAT_TTL);
        Timer::add(self::HEARTBEAT_INTERVAL, function () {
            Cache::put(self::HEARTBEAT_CACHE_KEY, time(), self::HEARTBEAT_TTL);
        });

        Timer::add(self::PING_INTERVAL, function () {
            $seen = [];

            foreach (NodeRegistry::getConnectedNodeIds() as $nodeId) {
                $conn = NodeRegistry::get($nodeId);
                if ($conn) {
                    $oid = spl_object_id($conn);
                    if (!isset($seen[$oid])) {
                        $seen[$oid] = true;
                        if (MachineAuthEpoch::allows($conn)) {
                            $conn->send(json_encode(['event' => 'ping']));
                        }
                    }
                }
            }

            foreach (NodeRegistry::getConnectedMachineIds() as $machineId) {
                $conn = NodeRegistry::getMachine($machineId);
                if ($conn) {
                    $oid = spl_object_id($conn);
                    if (!isset($seen[$oid])) {
                        $seen[$oid] = true;
                        if (MachineAuthEpoch::allows($conn)) {
                            $conn->send(json_encode(['event' => 'ping']));
                        }
                    }
                }
            }
        });

        Timer::add(10, function () {
            $service = app(DeviceStateService::class);
            foreach (NodeRegistry::getConnectedNodeIds() as $nodeId) {
                try {
                    if (DevicePushDelivery::isPending($nodeId)) {
                        NodeEventHandlers::pushDeviceStateToNode($nodeId, $service);
                    }
                } catch (\Throwable $e) {
                    Log::warning("[WS] Device sync failed for node#{$nodeId}", ['error' => $e->getMessage()]);
                }
            }
        });
    }

    public function onConnect(TcpConnection $conn): void
    {
        $conn->authTimer = Timer::add(self::AUTH_TIMEOUT, function () use ($conn) {
            if (empty($conn->nodeId) && empty($conn->machineNodeIds)) {
                $conn->close(json_encode([
                    'event' => 'error',
                    'data' => ['message' => 'auth timeout'],
                ]));
            }
        }, [], false);
    }

    public function onWebSocketConnect(TcpConnection $conn, $httpMessage): void
    {
        $headers = [];
        $queryString = '';
        if (is_string($httpMessage)) {
            $queryString = parse_url($httpMessage, PHP_URL_QUERY) ?? '';
        } elseif ($httpMessage instanceof Request) {
            $queryString = $httpMessage->queryString();
            foreach (AuthTransport::HEADERS as $field => $name) {
                $value = $httpMessage->header($name);
                if ($value !== null) {
                    $headers[$field] = $value;
                }
            }
        }

        parse_str($queryString, $params);

        if (isset($conn->authTimer)) {
            Timer::del($conn->authTimer);
        }

        // NODE-AUTH-TRANSPORT-01 (fix A): partial transport, same as
        // the HTTP node-facing call sites - the node may send the token
        // as a header while machine_id/node_id stay in the query string.
        // Presented headers are still cross-checked; verification stays
        // downstream (TokenMatcher / NodeCredentialService).
        $params = AuthTransport::resolve($headers, array_intersect_key($params, AuthTransport::HEADERS), true);
        if ($params === null || (isset($headers['machine_id']) && !ctype_digit($headers['machine_id']))) {
            $conn->close(json_encode([
                'event' => 'error',
                'data' => ['message' => 'invalid credentials'],
            ]));
            return;
        }

        // 判断认证模式
        if (isset($headers['machine_id']) || !empty($params['machine_id'])) {
            $this->authenticateMachine($conn, $params);
        } else {
            $this->authenticateNode($conn, $params);
        }
    }

    /**
     * 旧模式：单节点认证
     */
    private function authenticateNode(TcpConnection $conn, array $params): void
    {
        $token = $params['token'] ?? '';
        $requestedNodeId = (int) ($params['node_id'] ?? 0);

        // D-P1-01: the credential is bound to the resolved node. The
        // legacy global token only works for nodes without a per-node
        // credential (dual-accept transition, NodeCredentialService).
        $node = ServerService::getServer($requestedNodeId, null);
        $credentialClass = $node ? NodeCredentialService::classify($node, $token) : null;
        // F-P-34-36: fail-closed allowlist. Only the two positively
        // verified classes may register; 'invalid', null, or any
        // unexpected/future classify() result is rejected here instead
        // of being trusted to mean "not invalid".
        if ($node && !self::nodeCredentialAccepted($credentialClass)) {
            $conn->close(json_encode([
                'event' => 'error',
                'data' => ['message' => 'invalid token'],
            ]));
            return;
        }

        if (!$node && !NodeCredentialService::verifyGlobal($token)) {
            $conn->close(json_encode([
                'event' => 'error',
                'data' => ['message' => 'invalid token'],
            ]));
            return;
        }

        if (!$node) {
            $conn->close(json_encode([
                'event' => 'error',
                'data' => ['message' => 'node not found'],
            ]));
            return;
        }

        // The requested number can be a legacy code. Runtime state uses the resolved primary key.
        $nodeId = (int) $node->id;
        $conn->nodeId = $nodeId;
        // F-C-01-1 (WS side): stamp the credential class on the connection
        // exactly once, here at authentication time. It is never rewritten
        // by later messages on this connection. Snapshot pushes over this
        // connection withhold cert_config.key_content unless this class is
        // node-bound (see NodeRegistry / NodeEventHandlers) -- the same
        // rule UniProxyController::config applies on the HTTP side. The
        // legacy global token stays connected (it is a legitimate
        // dual-accept transition form and still needs sync.users /
        // sync.devices pushes), it just never receives the TLS private key.
        $conn->credentialClass = $credentialClass;
        NodeRegistry::add($nodeId, $conn);
        Cache::put("node_ws_alive:{$nodeId}", true, 86400);

        app(DeviceStateService::class)->clearAllNodeDevices($nodeId);

        Log::debug("[WS] Node#{$nodeId} connected", [
            'remote' => $conn->getRemoteIp(),
            'total' => NodeRegistry::count(),
        ]);

        $conn->onWebSocketConnected = function (TcpConnection $conn) use ($nodeId, $node) {
            $conn->send(json_encode([
                'event' => 'auth.success',
                'data' => ['node_id' => $nodeId],
            ]));
            NodeEventHandlers::pushFullSync($node);
        };
    }

    /**
     * F-P-34-36: the credential classes under which a resolved node's
     * connection may be registered by authenticateNode(). Everything
     * else (including null and unrecognised values) is rejected.
     */
    public static function nodeCredentialAccepted(?string $credentialClass): bool
    {
        return $credentialClass === 'node' || $credentialClass === 'legacy';
    }

    /**
     * 新模式：机器认证，自动注册该机器下所有已启用节点
     */
    private function authenticateMachine(TcpConnection $conn, array $params): void
    {
        $machineId = (int) ($params['machine_id'] ?? 0);
        $token = $params['token'] ?? null;

        $machine = ServerMachine::query()->useWritePdo()->where('id', $machineId)
            ->first();

        if (!TokenMatcher::matches($machine?->token, $token) || !$machine->is_active) {
            $conn->close(json_encode([
                'event' => 'error',
                'data' => ['message' => 'invalid machine credentials'],
            ]));
            return;
        }

        $conn->machineId = $machineId;
        // F-C-01-1 (WS side): a machine credential is bound to the nodes
        // it owns, so its connections keep receiving full snapshots.
        $conn->credentialClass = 'machine';
        $conn->machineAuthEpoch = $machine->auth_epoch;
        $conn->machineNodeIds = [];
        if (!MachineAuthEpoch::allows($conn)) {
            // F-P-34-37: onWebSocketConnect already cancelled the auth
            // timeout timer, so merely returning would leave a revoked
            // machine's connection hanging unauthenticated forever.
            // Close it, mirroring the invalid-credentials path above.
            $conn->close(json_encode([
                'event' => 'error',
                'data' => ['message' => 'machine authorization revoked'],
            ]));
            return;
        }

        $nodes = ServerService::getMachineNodes($machine);

        $machine->forceFill(['last_seen_at' => now()->timestamp])->saveQuietly();
        NodeRegistry::addMachine($machineId, $conn);

        // 把同一个连接注册到该机器下所有节点
        $nodeIds = [];
        $deviceService = app(DeviceStateService::class);
        foreach ($nodes as $node) {
            NodeRegistry::add($node->id, $conn);
            Cache::put("node_ws_alive:{$node->id}", true, NodeEventHandlers::ALIVE_TTL);
            $deviceService->clearAllNodeDevices($node->id);
            $nodeIds[] = $node->id;
        }

        // 连接上记录所属机器和节点列表
        $conn->machineNodeIds = $nodeIds;

        Log::debug("[WS] Machine#{$machineId} connected, nodes: " . implode(',', $nodeIds), [
            'remote' => $conn->getRemoteIp(),
            'total' => NodeRegistry::count(),
            'machines' => NodeRegistry::machineCount(),
        ]);

        $conn->onWebSocketConnected = function (TcpConnection $conn) use ($machineId, $nodeIds, $nodes) {
            if (!MachineAuthEpoch::allows($conn)) {
                return;
            }

            $conn->send(json_encode([
                'event' => 'auth.success',
                'data' => [
                    'machine_id' => $machineId,
                    'node_ids' => $nodeIds,
                ],
            ]));

            foreach ($nodes as $node) {
                NodeEventHandlers::pushFullSync($node);
            }
        };
    }

    public function onMessage(TcpConnection $conn, $data): void
    {
        $msg = json_decode($data, true);
        if (!is_array($msg)) {
            return;
        }

        $event = $msg['event'] ?? '';

        // 机器连接：从消息中读取 node_id 来分派到具体节点
        if (isset($conn->machineId)) {
            if (!MachineAuthEpoch::allows($conn)) {
                return;
            }

            if ($event === 'pong') {
                foreach ($conn->machineNodeIds as $nid) {
                    Cache::put("node_ws_alive:{$nid}", true, NodeEventHandlers::ALIVE_TTL);
                }
                return;
            }

            $nodeId = (int) ($msg['data']['node_id'] ?? 0);
            if ($nodeId <= 0 || !in_array($nodeId, $conn->machineNodeIds, true)) {
                return;
            }
            if (isset($this->handlers[$event])) {
                $handler = $this->handlers[$event];
                // F-P-34-38: a scalar 'data' payload must not TypeError
                // the message loop; normalise and contain handler errors.
                $payload = is_array($msg['data'] ?? null) ? $msg['data'] : [];
                try {
                    $handler($conn, $nodeId, $payload);
                } catch (\Throwable $e) {
                    Log::warning('[WS] Message handler failed', ['event' => $event, 'error' => $e->getMessage()]);
                }
            }
            return;
        }

        // 旧模式：单节点
        $nodeId = $conn->nodeId ?? null;
        if (isset($this->handlers[$event]) && $nodeId) {
            $handler = $this->handlers[$event];
            // F-P-34-38: same guard as the machine-connection branch.
            $payload = is_array($msg['data'] ?? null) ? $msg['data'] : [];
            try {
                $handler($conn, $nodeId, $payload);
            } catch (\Throwable $e) {
                Log::warning('[WS] Message handler failed', ['event' => $event, 'error' => $e->getMessage()]);
            }
        }
    }

    public function onClose(TcpConnection $conn): void
    {
        $service = app(DeviceStateService::class);

        // 机器模式：清理所有关联节点
        if (isset($conn->machineId)) {
            $machineId = $conn->machineId;
            NodeRegistry::removeMachine($machineId, $conn);
            foreach ($conn->machineNodeIds as $nodeId) {
                NodeRegistry::remove($nodeId, $conn);
            }

            foreach ($conn->machineNodeIds as $nodeId) {
                Cache::forget("node_ws_alive:{$nodeId}");

                $affectedUserIds = $service->clearAllNodeDevices($nodeId);
                foreach ($affectedUserIds as $userId) {
                    $service->notifyUpdate($userId);
                }
            }

            Log::debug("[WS] Machine#{$machineId} disconnected", [
                'nodes' => $conn->machineNodeIds,
                'total' => NodeRegistry::count(),
                'machines' => NodeRegistry::machineCount(),
            ]);
            return;
        }

        // 旧模式：单节点
        if (!empty($conn->nodeId)) {
            $nodeId = $conn->nodeId;
            NodeRegistry::remove($nodeId, $conn);
            Cache::forget("node_ws_alive:{$nodeId}");

            $affectedUserIds = $service->clearAllNodeDevices($nodeId);
            foreach ($affectedUserIds as $userId) {
                $service->notifyUpdate($userId);
            }

            Log::debug("[WS] Node#{$nodeId} disconnected", [
                'total' => NodeRegistry::count(),
                'affected_users' => count($affectedUserIds),
            ]);
        }
    }

    private function subscribeRedis(): void
    {
        $host = config('database.redis.default.host', '127.0.0.1');
        $port = config('database.redis.default.port', 6379);

        if (str_starts_with($host, '/')) {
            $redisUri = "unix://{$host}";
        } else {
            $redisUri = "redis://{$host}:{$port}";
        }

        $redis = new \Workerman\Redis\Client($redisUri);

        $password = config('database.redis.default.password');
        if ($password) {
            $redis->auth($password);
        }

        $prefix = config('database.redis.options.prefix', '');
        $channel = $prefix . 'node:push';

        $redis->subscribe([$channel], function ($chan, $message) {
            $this->onRedisPush($message);
        });

        Log::info("[WS] Subscribed to Redis channel: {$channel}");
    }

    public function onRedisPush(string $message): void
    {
        $payload = json_decode($message, true);
        if (!is_array($payload)) {
            return;
        }

        $event = $payload['event'] ?? '';
        $data = $payload['data'] ?? [];
        $machineId = (int) ($payload['machine_id'] ?? 0);
        if ($machineId && $event) {
            $conn = NodeRegistry::getMachine($machineId);
            if (!$conn) {
                return;
            }

            if ($event === MachineAuthEpoch::REVOKED_EVENT) {
                if (is_int($data['auth_epoch'] ?? null)) {
                    MachineAuthEpoch::revoke($conn, $data['auth_epoch']);
                }
                return;
            }

            $added = [];
            if ($event === 'sync.nodes') {
                if (!MachineAuthEpoch::allows($conn)) {
                    return;
                }
                $nodeIds = array_map('intval', array_column($data['nodes'] ?? [], 'id'));
                $added = array_diff($nodeIds, $conn->machineNodeIds ?? []);
                foreach (array_diff($conn->machineNodeIds ?? [], $nodeIds) as $removedId) {
                    unset(
                        $conn->stateRevisions["{$removedId}:config"], $conn->stateRevisions["{$removedId}:users"],
                        $conn->bufferedStateRevisions["{$removedId}:config"], $conn->bufferedStateRevisions["{$removedId}:users"],
                    );
                    Cache::forget("node_ws_alive:{$removedId}");
                }
                NodeRegistry::refreshMachineNodes($machineId, $nodeIds);
            }

            $sent = NodeRegistry::sendMachine($machineId, $event, $data);
            foreach ($added as $nodeId) {
                Cache::put("node_ws_alive:{$nodeId}", true, 86400);
                NodeEventHandlers::pushSnapshot($nodeId, 'sync.config');
                NodeEventHandlers::pushSnapshot($nodeId, 'sync.users');
            }
            Log::debug("[WS] {$event} to machine#{$machineId}", ['written' => $sent]);
            return;
        }

        $nodeId = (int) ($payload['node_id'] ?? 0);
        if ($nodeId && $event && NodeRegistry::get($nodeId)) {
            // Registry checks the epoch immediately before writing to the socket.
            $sent = NodeRegistry::send($nodeId, $event, $data);
            if (!$sent && $event === 'sync.user.delta'
                && ($data['state_revision'] ?? 0) > (NodeRegistry::get($nodeId)->stateRevisions["{$nodeId}:users"] ?? -1)) {
                NodeEventHandlers::pushSnapshot($nodeId, 'sync.users');
            }
            Log::debug("[WS] {$event} to node#{$nodeId}", ['written' => $sent]);
        }
    }
}

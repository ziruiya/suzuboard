<?php

namespace App\WebSocket;

use App\Models\Server;
use App\Services\DevicePushDelivery;
use App\Services\NodeCredentialService;
use App\Services\DeviceStateService;
use App\Services\NodeRegistry;
use App\Services\NodeSyncService;
use App\Services\ServerService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Workerman\Connection\TcpConnection;

class NodeEventHandlers
{
    /**
     * F-P-34-35: liveness TTL for node_ws_alive. The server pings every
     * 55s (NodeWorker::PING_INTERVAL); 86400s (24h) let a node whose
     * process died without onClose look alive for a full day. 180s
     * tolerates ~3 missed pings before the node reads as offline.
     * (Construction-chosen value, pending chief-review confirmation.)
     */
    public const ALIVE_TTL = 180;

    /**
     * Handle pong heartbeat
     */
    public static function handlePong(TcpConnection $conn, int $nodeId, array $data = []): void
    {
        Cache::put("node_ws_alive:{$nodeId}", true, self::ALIVE_TTL);
    }

    /**
     * Handle node status update
     */
    public static function handleNodeStatus(TcpConnection $conn, int $nodeId, array $data): void
    {
        $node = Server::find($nodeId);
        if (!$node) return;

        $nodeType = strtoupper($node->type);
        Cache::put(\App\Utils\CacheKey::get('SERVER_' . $nodeType . '_LAST_CHECK_AT', $nodeId), time(), 3600);
        ServerService::updateMetrics($node, $data);

        Log::debug("[WS] Node#{$nodeId} status updated");
    }

    /**
     * Handle device report from node
     * 
     * 数据格式: {"event": "report.devices", "data": {userId: [ip1, ip2, ...], ...}}
     */
    public static function handleDeviceReport(TcpConnection $conn, int $nodeId, array $data): void
    {
        $complete = ($data['alive_complete'] ?? false) === true;
        $devices = $data['devices'] ?? array_diff_key($data, ['node_id' => true, 'alive_complete' => true]);
        if (is_array($devices)) {
            ServerService::processAlive($nodeId, $devices, $complete);
        } else {
            // F-P-34-34: a malformed report (devices not an array) was
            // never processed, so it must not be recorded as a confirmed
            // report driving the next snapshot cycle.
            Log::warning('[WS] Device report ignored: devices payload is not an array', ['node_id' => $nodeId]);
            return;
        }

        // A report confirms the previous write and queues the next snapshot.
        DevicePushDelivery::queue($nodeId, reported: true);
    }

    /**
     * Handle device state request from node
     */
    public static function handleDeviceRequest(TcpConnection $conn, int $nodeId, array $data = []): void
    {
        DevicePushDelivery::queue($nodeId);
        self::pushDeviceStateToNode($nodeId, app(DeviceStateService::class));
    }

    /**
     * Push the latest pending device snapshot.
     */
    public static function pushDeviceStateToNode(int $nodeId, DeviceStateService $service): void
    {
        $sent = DevicePushDelivery::attempt($nodeId, function () use ($nodeId, $service) {
            $node = Server::find($nodeId);
            if (!$node) {
                return false;
            }

            $userIds = ServerService::getAvailableUsers($node)->pluck('id')->toArray();
            return NodeRegistry::send($nodeId, 'sync.devices', [
                'users' => $service->getUsersDevices($userIds),
            ]);
        });

        Log::debug("[WS] Device sync to node#{$nodeId}", ['written' => $sent]);
    }

    /** A new connection has no confirmed baseline, so check both domains. */
    public static function pushFullSync(Server $node): void
    {
        $nodeId = (int) $node->id;
        try {
            DevicePushDelivery::retryUnconfirmed($nodeId);
        } catch (\Throwable $e) {
            Log::warning('[WS] Device delivery retry failed', ['node_id' => $nodeId, 'error' => $e->getMessage()]);
        }

        foreach (['sync.config', 'sync.users'] as $event) {
            self::pushSnapshot($nodeId, $event);
        }
    }

    public static function pushSnapshot(int $nodeId, string $event): void
    {
        try {
            if ($data = NodeSyncService::snapshot($nodeId, $event)) {
                // F-C-01-1 (WS side): the snapshot is built in full, but a
                // connection that authenticated with the legacy global
                // token (or whose class was never recorded) must not
                // receive cert_config.key_content. Strip here for the
                // connection currently registered for this node;
                // NodeRegistry::send applies the same rule again at the
                // socket boundary as a fail-closed backstop.
                if ($event === 'sync.config' && isset($data['config']) && is_array($data['config'])) {
                    $conn = NodeRegistry::get($nodeId);
                    if (!NodeCredentialService::mayReceiveKeyContent($conn->credentialClass ?? null)) {
                        $data['config'] = NodeCredentialService::withoutKeyContent($data['config']);
                    }
                }
                NodeRegistry::send($nodeId, $event, $data);
            }
        } catch (\Throwable $e) {
            Log::warning('[WS] Node snapshot failed', ['node_id' => $nodeId, 'event' => $event, 'error' => $e->getMessage()]);
        }
    }
}

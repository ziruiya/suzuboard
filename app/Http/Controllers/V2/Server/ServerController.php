<?php

namespace App\Http\Controllers\V2\Server;

use App\Http\Controllers\Controller;
use App\Services\ServerService;
use App\WebSocket\NodeWorker;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class ServerController extends Controller
{
    /**
     * server handshake api
     */
    public function handshake(Request $request): JsonResponse
    {
        $websocket = ['enabled' => false];

        if ((bool) admin_setting('server_ws_enable', 1) && Cache::has(NodeWorker::HEARTBEAT_CACHE_KEY)) {
            $customUrl = trim((string) admin_setting('server_ws_url', ''));

            if ($customUrl !== '') {
                $wsUrl = rtrim($customUrl, '/');
            } else {
                // F-P-10-08: never reflect an unvalidated Host header into
                // the ws_url. Prefer the configured app_url host; fall
                // back to the request host only when it is a syntactically
                // valid hostname/IP (with optional port).
                $wsScheme = $request->isSecure() ? 'wss' : 'ws';
                $appHost = parse_url((string) admin_setting('app_url', ''), PHP_URL_HOST);
                if (!is_string($appHost) || $appHost === '') {
                    $appHost = parse_url((string) config('app.url', ''), PHP_URL_HOST);
                }
                $host = is_string($appHost) && $appHost !== '' ? $appHost : $request->getHttpHost();
                if (is_string($host) && preg_match('/\A(?:\[[0-9a-fA-F:]+\]|[a-zA-Z0-9.-]+)(?::\d{1,5})?\z/', $host)) {
                    $wsUrl = "{$wsScheme}://{$host}/ws";
                } else {
                    return response()->json(['websocket' => $websocket]);
                }
            }

            $websocket = [
                'enabled' => true,
                'ws_url' => $wsUrl,
            ];
        }

        return response()->json([
            'websocket' => $websocket
        ]);
    }

    /**
     * node report api - merge traffic + alive + status + metrics
     */
    public function report(Request $request): JsonResponse
    {
        // F-P-10-09: the HTTP entry point bounds the shape and size of
        // every payload segment before ServerService sees it.
        $request->validate([
            'traffic' => 'nullable|array|max:10000',
            'traffic.*' => 'array|max:2',
            'traffic_batch' => 'nullable|array|max:10',
            'traffic_batch.batch_id' => 'nullable|string|max:128',
            'alive' => 'nullable|array|max:10000',
            'alive_complete' => 'nullable|boolean',
            'online' => 'nullable|array|max:10000',
            'status' => 'nullable|array|max:100',
            'metrics' => 'nullable|array|max:100',
        ]);

        $node = $request->attributes->get('node_info');

        ServerService::touchNode($node);

        $traffic = $request->input('traffic');
        if (is_array($traffic) && !empty($traffic)) {
            // SB-TA-001/002/004: agents on the batch-id protocol attach
            // one envelope per report; legacy agents omit it and the
            // panel falls back to the AUD-022 content-hash dedup.
            $batchMeta = null;
            $envelope = $request->input('traffic_batch');
            if (is_array($envelope) && isset($envelope['batch_id']) && is_string($envelope['batch_id']) && $envelope['batch_id'] !== '') {
                $batchMeta = [
                    'batch_id' => $envelope['batch_id'],
                    'collected_from' => isset($envelope['collected_from']) ? (int) $envelope['collected_from'] : null,
                    'collected_to' => isset($envelope['collected_to']) ? (int) $envelope['collected_to'] : null,
                ];
            }
            try {
                ServerService::processTraffic($node, $traffic, $batchMeta);
            } catch (\App\Exceptions\TrafficBatchConflictException $e) {
                // SB-TA-B01: same batch id, different content — refuse
                // at the HTTP layer so the agent does NOT discard the
                // batch on the strength of a 200.
                return response()->json(['error' => 'traffic_batch_conflict'], 409);
            } catch (\Throwable $e) {
                // SB-TA-B01: the durable receipt could not be
                // committed. Answer an HTTP error (never 200) so the
                // agent keeps the batch and re-sends it.
                \Illuminate\Support\Facades\Log::error('traffic report receipt failed', [
                    'server_id' => (int) ($node->id ?? 0),
                    'exception' => $e->getMessage(),
                ]);
                return response()->json(['error' => 'traffic_receipt_failed'], 500);
            }
        }

        $alive = $request->input('alive');
        if (is_array($alive)) {
            ServerService::processAlive($node->id, $alive, $request->input('alive_complete') === true);
        }

        $online = $request->input('online');
        if (is_array($online) && !empty($online)) {
            ServerService::processOnline($node, $online);
        }

        $status = $request->input('status');
        if (is_array($status) && !empty($status)) {
            ServerService::processStatus($node, $status);
        }

        $metrics = $request->input('metrics');
        if (is_array($metrics) && !empty($metrics)) {
            ServerService::updateMetrics($node, $metrics);
        }

        return response()->json(['data' => true]);
    }
}

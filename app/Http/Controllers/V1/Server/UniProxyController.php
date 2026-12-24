<?php

namespace App\Http\Controllers\V1\Server;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Services\DeviceStateService;
use App\Services\NodeCredentialService;
use App\Services\ServerService;
use App\Services\NodeSyncService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class UniProxyController extends Controller
{
    public function __construct(
        private readonly DeviceStateService $deviceStateService
    ) {
    }

    private function getNodeInfo(Request $request)
    {
        return $request->attributes->get('node_info');
    }

    public function user(Request $request)
    {
        // F-P-04-20/26/29: bounded raise to 512M instead of removing
        // the memory limit entirely (-1).
        $currentLimit = ini_get('memory_limit');
        if ($currentLimit !== '-1' && $currentLimit !== false) {
            $bytes = (int) $currentLimit * (str_contains(strtolower((string) $currentLimit), 'g') ? 1073741824 : (str_contains(strtolower((string) $currentLimit), 'k') ? 1024 : 1048576));
            if ($bytes < 536870912) {
                ini_set('memory_limit', '512M');
            }
        }
        $node = $this->getNodeInfo($request);

        ServerService::touchNode($node);

        $response = $this->snapshot($request, 'sync.users');

        $eTag = sha1(json_encode($response));
        if (str_contains($request->header('If-None-Match', ''), $eTag)) {
            return response(null, 304);
        }

        return response($response)->header('ETag', "\"{$eTag}\"");
    }

    public function push(Request $request)
    {
        $res = json_decode(request()->getContent(), true);
        if (!is_array($res)) {
            return $this->fail([422, 'Invalid data format']);
        }

        $node = $this->getNodeInfo($request);

        ServerService::processTraffic($node, $res);

        return $this->success(true);
    }

    public function config(Request $request)
    {
        $snapshot = $this->snapshot($request, 'sync.config');
        // F-P-04-30: array_merge so the snapshot's fresh
        // state_revision always wins over a stale key inside config.
        $response = array_merge($snapshot['config'], ['state_revision' => $snapshot['state_revision']]);
        // F-C-01-1: cert_config.key_content (TLS private key) is only
        // delivered to credentials bound to this node (per-node
        // credential or owning machine). The legacy global server token
        // -- and any caller whose credential class was not recorded --
        // receives the same config with key_content removed; every
        // other field is unchanged. Stripping happens before the ETag
        // is computed so the two shapes never share a validator.
        if (!NodeCredentialService::mayReceiveKeyContent($request->attributes->get('credential_class'))) {
            $response = NodeCredentialService::withoutKeyContent($response);
        }

        $eTag = sha1(json_encode($response));
        if (str_contains($request->header('If-None-Match', ''), $eTag)) {
            return response(null, 304);
        }
        return response($response)->header('ETag', "\"{$eTag}\"");
    }

    private function snapshot(Request $request, string $event): array
    {
        $machine = $request->attributes->get('machine_info');
        $snapshot = NodeSyncService::snapshot(
            $this->getNodeInfo($request)->id,
            $event,
            fn (Server $node) => $machine
                ? $node->machine_id === $machine->id && ServerService::isMachineDeliverable($node)
                : ServerService::isAgentDeliverable($node),
        );
        abort_if($snapshot === null, 404);

        return $snapshot;
    }

    public function alivelist(Request $request): JsonResponse
    {
        $node = $this->getNodeInfo($request);
        $deviceLimitUsers = ServerService::getAvailableUsers($node)
            ->where('device_limit', '>', 0);

        $alive = $this->deviceStateService->getAliveList(collect($deviceLimitUsers));

        return response()->json(['alive' => (object) $alive]);
    }

    public function alive(Request $request): JsonResponse
    {
        $node = $this->getNodeInfo($request);
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return response()->json(['error' => 'Invalid online data'], 400);
        }

        $complete = ($data['alive_complete'] ?? false) === true;
        $alive = $data['alive'] ?? array_diff_key($data, ['alive_complete' => true]);
        if (!is_array($alive)) {
            return response()->json(['error' => 'Invalid online data'], 400);
        }

        ServerService::processAlive($node->id, $alive, $complete);

        return response()->json(['data' => true]);
    }

    public function status(Request $request): JsonResponse
    {
        $node = $this->getNodeInfo($request);

        $data = $request->validate([
            'cpu' => 'required|numeric|min:0|max:100',
            'mem.total' => 'required|integer|min:0',
            'mem.used' => 'required|integer|min:0',
            'swap.total' => 'required|integer|min:0',
            'swap.used' => 'required|integer|min:0',
            'disk.total' => 'required|integer|min:0',
            'disk.used' => 'required|integer|min:0',
        ]);

        ServerService::processStatus($node, $data);

        return response()->json(['data' => true, 'code' => 0, 'message' => 'success']);
    }
}

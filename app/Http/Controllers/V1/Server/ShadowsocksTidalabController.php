<?php

namespace App\Http\Controllers\V1\Server;

use App\Http\Controllers\Controller;
use App\Services\ServerService;
use App\Services\UserService;
use App\Utils\CacheKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/*
 * Tidal Lab Shadowsocks
 * Github: https://github.com/tokumeikoi/tidalab-ss
 */
class ShadowsocksTidalabController extends Controller
{
    // 后端获取用户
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
        $server = $request->attributes->get('node_info');
        // F-P-04-22: type guard, aligned with TrojanTidalabController.
        if ($server->type !== 'shadowsocks') {
            return $this->fail([400, '节点不存在']);
        }
        Cache::put(CacheKey::get('SERVER_SHADOWSOCKS_LAST_CHECK_AT', $server->id), time(), 3600);
        $users = ServerService::getAvailableUsers($server);
        $result = [];
        foreach ($users as $user) {
            array_push($result, [
                'id' => $user->id,
                'port' => $server->server_port,
                'cipher' => $server->cipher,
                'secret' => $user->uuid
            ]);
        }
        $eTag = sha1(json_encode($result));
        if (strpos($request->header('If-None-Match'), $eTag) !== false ) {
            return response(null,304);
        }
        return response([
            'data' => $result
        ])->header('ETag', "\"{$eTag}\"");
    }

    // 后端提交数据
    public function submit(Request $request)
    {
        $server = $request->attributes->get('node_info');
        if ($server->type !== 'shadowsocks') {
            return $this->fail([400, '节点不存在']);
        }
        $data = json_decode(request()->getContent(), true);
        // F-P-04-21: is_array guard + per-item key guards (aligned
        // with UniProxyController::push).
        if (!is_array($data)) {
            return $this->fail([422, 'Invalid data format']);
        }
        Cache::put(CacheKey::get('SERVER_SHADOWSOCKS_ONLINE_USER', $server->id), count($data), 3600);
        Cache::put(CacheKey::get('SERVER_SHADOWSOCKS_LAST_PUSH_AT', $server->id), time(), 3600);
        $userService = new UserService();
        $formatData = [];

        foreach ($data as $item) {
            if (!is_array($item) || !isset($item['user_id'], $item['u'], $item['d'])) {
                continue;
            }
            $formatData[$item['user_id']] = [$item['u'], $item['d']];
        }
        $userService->trafficFetch($server, 'shadowsocks', $formatData);

        return response([
            'ret' => 1,
            'msg' => 'ok'
        ]);
    }
}
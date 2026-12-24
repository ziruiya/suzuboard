<?php

namespace App\Http\Controllers\V1\Server;

use App\Http\Controllers\Controller;
use App\Services\ServerService;
use App\Services\UserService;
use App\Utils\CacheKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/*
 * Tidal Lab Trojan
 * Github: https://github.com/tokumeikoi/tidalab-trojan
 */
class TrojanTidalabController extends Controller
{
    const TROJAN_CONFIG = '{"run_type":"server","local_addr":"0.0.0.0","local_port":443,"remote_addr":"127.0.0.1","remote_port":80,"password":[],"ssl":{"cert":"server.crt","key":"server.key","sni":""},"api":{"enabled":true,"api_addr":"127.0.0.1","api_port":10000}}';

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
        if ($server->type !== 'trojan') {
            return $this->fail([400, '节点不存在']);
        }
        Cache::put(CacheKey::get('SERVER_TROJAN_LAST_CHECK_AT', $server->id), time(), 3600);
        $users = ServerService::getAvailableUsers($server);
        $result = [];
        foreach ($users as $user) {
            $user->trojan_user = [
                "password" => $user->uuid,
            ];
            unset($user->uuid);
            array_push($result, $user);
        }
        $eTag = sha1(json_encode($result));
        if (strpos($request->header('If-None-Match'), $eTag) !== false) {
            return response(null, 304);
        }
        return response([
            'msg' => 'ok',
            'data' => $result,
        ])->header('ETag', "\"{$eTag}\"");
    }

    // 后端提交数据
    public function submit(Request $request)
    {
        $server = $request->attributes->get('node_info');
        if ($server->type !== 'trojan') {
            return $this->fail([400, '节点不存在']);
        }
        $data = json_decode(request()->getContent(), true);
        // F-P-04-27: is_array guard + per-item key guards.
        if (!is_array($data)) {
            return $this->fail([422, 'Invalid data format']);
        }
        Cache::put(CacheKey::get('SERVER_TROJAN_ONLINE_USER', $server->id), count($data), 3600);
        Cache::put(CacheKey::get('SERVER_TROJAN_LAST_PUSH_AT', $server->id), time(), 3600);
        $userService = new UserService();
        $formatData = [];
        foreach ($data as $item) {
            if (!is_array($item) || !isset($item['user_id'], $item['u'], $item['d'])) {
                continue;
            }
            $formatData[$item['user_id']] = [$item['u'], $item['d']];
        }
        $userService->trafficFetch($server, 'trojan', $formatData);

        return response([
            'ret' => 1,
            'msg' => 'ok'
        ]);
    }

    // 后端获取配置
    public function config(Request $request)
    {
        $server = $request->attributes->get('node_info');
        if ($server->type !== 'trojan') {
            return $this->fail([400, '节点不存在']);
        }
        $request->validate([
            'node_id' => 'required',
            'local_port' => 'required'
        ], [
            'node_id.required' => '节点ID不能为空',
            'local_port.required' => '本地端口不能为空'
        ]);
        try {
            $json = $this->getTrojanConfig($server, $request->input('local_port'));
        } catch (\Exception $e) {
            \Log::error($e);
            return $this->fail([500, '配置获取失败']);
        }

        return (json_encode($json, JSON_UNESCAPED_UNICODE));
    }

    private function getTrojanConfig($server, int $localPort)
    {
        $protocolSettings = $server->protocol_settings;
        $json = json_decode(self::TROJAN_CONFIG);
        $json->local_port = $server->server_port;
        // F-P-04-24: fallback target comes from protocol settings
        // when configured, not a hard-coded third-party domain.
        $json->remote_addr = data_get($protocolSettings, 'fallback_addr', $json->remote_addr);
        $json->remote_port = (int) data_get($protocolSettings, 'fallback_port', $json->remote_port);
        $json->ssl->sni = data_get($protocolSettings, 'server_name', $server->host);
        // F-P-04-25: cert/key paths come from the node's protocol
        // settings, defaulting to the template's relative file names
        // — no deployment-specific absolute path in source.
        $json->ssl->cert = data_get($protocolSettings, 'cert_path', $json->ssl->cert);
        $json->ssl->key = data_get($protocolSettings, 'key_path', $json->ssl->key);
        $json->api->api_port = $localPort;
        return $json;
    }
}
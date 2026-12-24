<?php

namespace App\Http\Controllers\V1\Client;

use App\Http\Controllers\Controller;
use App\Services\ServerService;
use App\Services\UserService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;

class AppController extends Controller
{
    public function getConfig(Request $request)
    {
        $servers = [];
        $user = $request->user();
        $userService = new UserService();
        if ($userService->isAvailable($user)) {
            $servers = ServerService::getAvailableServers($user);
        }
        $defaultConfig = base_path() . '/resources/rules/app.clash.yaml';
        $customConfig = base_path() . '/resources/rules/custom.app.clash.yaml';
        if (File::exists($customConfig)) {
            $config = Yaml::parseFile($customConfig);
        } else {
            $config = Yaml::parseFile($defaultConfig);
        }
        // F-P-03-53: the template is admin-writable; a structurally
        // incomplete YAML (missing 'proxies' / 'proxy-groups', a group
        // without 'proxies', or a non-array document) used to 500 the
        // client config endpoint for every user via undefined-key
        // warnings and array_merge(null) TypeErrors. Normalise the
        // structure defensively instead: missing pieces default to
        // empty lists and malformed groups are dropped.
        if (!is_array($config)) {
            $config = [];
        }
        $config['proxies'] = is_array($config['proxies'] ?? null) ? $config['proxies'] : [];
        $config['proxy-groups'] = is_array($config['proxy-groups'] ?? null) ? $config['proxy-groups'] : [];
        foreach ($config['proxy-groups'] as $gk => $group) {
            if (!is_array($group)) {
                unset($config['proxy-groups'][$gk]);
                continue;
            }
            $config['proxy-groups'][$gk]['proxies'] = is_array($group['proxies'] ?? null) ? $group['proxies'] : [];
        }
        $proxy = [];
        $proxies = [];

        foreach ($servers as $item) {
            $protocol_settings = $item['protocol_settings'];
            if ($item['type'] === 'shadowsocks'
                && in_array(data_get($protocol_settings, 'cipher'), [
                    'aes-128-gcm',
                    'aes-192-gcm',
                    'aes-256-gcm',
                    'chacha20-ietf-poly1305'
                ])
            ) {
                array_push($proxy, \App\Protocols\Clash::buildShadowsocks($user['uuid'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === 'vmess') {
                array_push($proxy, \App\Protocols\Clash::buildVmess($user['uuid'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === 'trojan') {
                array_push($proxy, \App\Protocols\Clash::buildTrojan($user['uuid'], $item));
                array_push($proxies, $item['name']);
            }
        }

        $config['proxies'] = array_merge($config['proxies'], $proxy);
        foreach ($config['proxy-groups'] as $k => $v) {
            $config['proxy-groups'][$k]['proxies'] = array_merge($config['proxy-groups'][$k]['proxies'], $proxies);
        }
        return(Yaml::dump($config));
    }

    public function getVersion(Request $request)
    {
        $userAgent = (string) $request->header('user-agent', '');
        // F-P-03-55: match the client family prefix, not one pinned
        // version string, so a client version bump does not silently
        // drop the branch (and a missing UA header is handled by the
        // (string) cast above, F-P-03-54).
        if (preg_match('#\b(?:tidalab|tunnelab)/#i', $userAgent) === 1) {
            if (strpos($userAgent, 'Win64') !== false) {
                $data = [
                        'version' => admin_setting('windows_version'),
                        'download_url' => admin_setting('windows_download_url')
                ];
            } else {
                $data = [
                        'version' => admin_setting('macos_version'),
                        'download_url' => admin_setting('macos_download_url')
                ];
            }
        }else{
            $data = [
                'windows_version' => admin_setting('windows_version'),
                'windows_download_url' => admin_setting('windows_download_url'),
                'macos_version' => admin_setting('macos_version'),
                'macos_download_url' => admin_setting('macos_download_url'),
                'android_version' => admin_setting('android_version'),
                'android_download_url' => admin_setting('android_download_url')
            ];
        }
        return $this->success($data);
    }
}

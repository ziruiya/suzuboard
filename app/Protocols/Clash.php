<?php

namespace App\Protocols;

use App\Models\Server;
use App\Services\OpsRegistryService;
use Symfony\Component\Yaml\Yaml;
use App\Support\AbstractProtocol;
use App\Support\AiDomainSplit;

class Clash extends AbstractProtocol
{
    use LoadsSubscriptionTemplates;

    public $flags = ['clash'];
    const DEFAULT_TEMPLATE_FILE = 'resources/rules/default.clash.yaml';

    public $allowedProtocols = [
        Server::TYPE_SHADOWSOCKS,
        Server::TYPE_VMESS,
        Server::TYPE_TROJAN,
        Server::TYPE_VLESS,
        Server::TYPE_SOCKS,
        Server::TYPE_HTTP,
    ];

    /** AI split group name when this subscription has clean-exit nodes. */
    private ?string $aiSplitGroup = null;
    public function handle()
    {
        $servers = $this->servers;
        $user = $this->user;
        $appName = admin_setting('app_name', 'Suzu');

        // 优先从数据库配置中获取模板
        $config = $this->loadYamlTemplate('clash');
        $proxy = [];
        $proxies = [];

        foreach ($servers as $item) {

            if (
                $item['type'] === Server::TYPE_SHADOWSOCKS
                && in_array(data_get($item['protocol_settings'], 'cipher'), [
                    'aes-128-gcm',
                    'aes-192-gcm',
                    'aes-256-gcm',
                    'chacha20-ietf-poly1305'
                ])
            ) {
                array_push($proxy, self::buildShadowsocks($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_VMESS) {
                array_push($proxy, self::buildVmess($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_TROJAN) {
                array_push($proxy, self::buildTrojan($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_VLESS) {
                array_push($proxy, self::buildVless($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_SOCKS) {
                array_push($proxy, self::buildSocks5($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_HTTP) {
                array_push($proxy, self::buildHttp($item['password'], $item));
                array_push($proxies, $item['name']);
            }
        }

        $config['proxies'] = array_merge(is_array($config['proxies'] ?? null) ? $config['proxies'] : [], $proxy);
        if (!is_array($config['proxy-groups'] ?? null)) {
            $config['proxy-groups'] = [];
        }
        foreach ($config['proxy-groups'] as $k => $v) {
            if (!is_array($v)) {
                $config['proxy-groups'][$k] = ['proxies' => []];
            }
            if (!is_array($config['proxy-groups'][$k]['proxies'] ?? null))
                $config['proxy-groups'][$k]['proxies'] = [];
            $isFilter = false;
            foreach ($config['proxy-groups'][$k]['proxies'] as $src) {
                // F-F-01-03: classify each template entry once per group instead
                // of once per (src x dst) pair; isRegex() runs a trial preg_match,
                // so the old triple loop repeated it O(groups x entries x proxies)
                // times and widened the ReDoS surface of template-supplied patterns.
                if (!$this->isRegexMemoized($src))
                    continue;
                $isFilter = true;
                $config['proxy-groups'][$k]['proxies'] = array_values(array_diff($config['proxy-groups'][$k]['proxies'], [$src]));
                foreach ($proxies as $dst) {
                    if ($this->isMatch($src, $dst)) {
                        array_push($config['proxy-groups'][$k]['proxies'], $dst);
                    }
                }
            }
            if ($isFilter)
                continue;
            $config['proxy-groups'][$k]['proxies'] = array_merge($config['proxy-groups'][$k]['proxies'], $proxies);
        }

        $config['proxy-groups'] = array_filter($config['proxy-groups'], function ($group) {
            return is_array($group) && !empty($group['proxies']);
        });
        $config['proxy-groups'] = array_values($config['proxy-groups']);

        // AI domain split (2026-12-24): when the subscription contains
        // clean-exit nodes (Taiwan/Singapore/US/UK), add a dedicated
        // url-test group from those nodes only; buildRules() then steers
        // the AI domains to it. With no clean-exit node the output is
        // unchanged. See App\Support\AiDomainSplit.
        $cleanProxies = AiDomainSplit::cleanNames($proxies);
        if ($cleanProxies !== [] && !collect($config['proxy-groups'])->contains('name', AiDomainSplit::GROUP_NAME)) {
            $config['proxy-groups'][] = [
                'name' => AiDomainSplit::GROUP_NAME,
                'type' => 'url-test',
                'proxies' => $cleanProxies,
                'url' => 'http://www.gstatic.com/generate_204',
                'interval' => 300,
                'tolerance' => 50,
            ];
            $this->aiSplitGroup = AiDomainSplit::GROUP_NAME;
        }

        $config = $this->buildRules($config);


        $yaml = Yaml::dump($config, 2, 4, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
        $yaml = str_replace('$app_name', admin_setting('app_name', 'Suzu'), $yaml);
        /**
         * Clash-family clients can offer this URL as the subscription's web
         * panel page. The ops registry supplies the canonical app_url.
         * Per-client click behaviour was not re-verified live in this batch.
         */
        try {
            $panelUrl = app(OpsRegistryService::class)->get('app_url');
        } catch (\Throwable) {
            $panelUrl = admin_setting('app_url');
        }

        return response($yaml)
            ->header('content-type', 'text/yaml')
            ->header('subscription-userinfo', "upload={$user['u']}; download={$user['d']}; total={$user['transfer_enable']}; expire={$user['expired_at']}")
            ->header('profile-update-interval', (string) app(\App\Services\SubscribeUpdateIntervalService::class)->hours())
            ->header('content-disposition', 'attachment;filename*=UTF-8\'\'' . rawurlencode($appName))
            ->header('profile-web-page-url', $panelUrl);
    }

    /**
     * Build the rules for Clash.
     */
    public function buildRules($config)
    {
        if (!is_array($config['rules'] ?? null)) {
            $config['rules'] = [];
        }

        // AI domain split rules go ahead of every generic template rule
        // (only the subscription-domain DIRECT rule below stays in front).
        if ($this->aiSplitGroup !== null) {
            array_unshift($config['rules'], ...AiDomainSplit::clashRules($this->aiSplitGroup));
        }

        // Force the current subscription domain to be a direct rule
        $subsDomain = self::subscriptionDomain(request()->header('Host'));
        if ($subsDomain) {
            array_unshift($config['rules'], "DOMAIN,{$subsDomain},DIRECT");
        }

        return $config;
    }

    /**
     * Validate a Host header value before it is interpolated into a
     * comma-separated Clash rule. Returns the bare lower-case domain
     * (optional port stripped) or null when the value is not a plain
     * DNS name / IPv4 literal, so a crafted Host can never inject
     * extra rule fields.
     */
    private static function subscriptionDomain(?string $host): ?string
    {
        if ($host === null) {
            return null;
        }
        $host = trim($host);
        if (str_contains($host, ':')) {
            $host = explode(':', $host, 2)[0];
        }
        $host = strtolower($host);
        if ($host === '' || strlen($host) > 253) {
            return null;
        }
        if (!preg_match('/^([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/', $host)) {
            return null;
        }
        return $host;
    }

    public static function buildShadowsocks($uuid, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $array = [];
        $array['name'] = $server['name'];
        $array['type'] = 'ss';
        $array['server'] = $server['host'];
        $array['port'] = $server['port'];
        $array['cipher'] = data_get($protocol_settings, 'cipher');
        $array['password'] = $uuid;
        $array['udp'] = data_get($server, 'suzu_udp_enabled', true);
        if (data_get($protocol_settings, 'plugin') && data_get($protocol_settings, 'plugin_opts')) {
            $plugin = data_get($protocol_settings, 'plugin');
            $pluginOpts = data_get($protocol_settings, 'plugin_opts', '');
            $array['plugin'] = $plugin;

            // 解析插件选项
            $parsedOpts = collect(explode(';', $pluginOpts))
                ->filter()
                ->mapWithKeys(function ($pair) {
                    if (!str_contains($pair, '=')) {
                        return [];
                    }
                    [$key, $value] = explode('=', $pair, 2);
                    return [trim($key) => trim($value)];
                })
                ->all();

            // 根据插件类型进行字段映射
            switch ($plugin) {
                case 'obfs':
                    $array['plugin-opts'] = [
                        'mode' => $parsedOpts['obfs'] ?? data_get($protocol_settings, 'obfs', 'http'),
                        'host' => $parsedOpts['obfs-host'] ?? data_get($protocol_settings, 'obfs_settings.host', ''),
                    ];

                    if (isset($parsedOpts['path'])) {
                        $array['plugin-opts']['path'] = $parsedOpts['path'];
                    }
                    break;
                case 'v2ray-plugin':
                    $array['plugin-opts'] = [
                        'mode' => $parsedOpts['mode'] ?? 'websocket',
                        'tls' => isset($parsedOpts['tls']) && $parsedOpts['tls'] == 'true',
                        'host' => $parsedOpts['host'] ?? '',
                        'path' => $parsedOpts['path'] ?? '/',
                    ];
                    break;
                default:
                    // 对于其他插件，直接使用解析出的键值对
                    $array['plugin-opts'] = $parsedOpts;
            }
        }
        return $array;
    }

    public static function buildVmess($uuid, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $array = [];
        $array['name'] = $server['name'];
        $array['type'] = 'vmess';
        $array['server'] = $server['host'];
        $array['port'] = $server['port'];
        $array['uuid'] = $uuid;
        $array['alterId'] = 0;
        $array['cipher'] = 'auto';
        $array['udp'] = data_get($server, 'suzu_udp_enabled', true);

        if (data_get($protocol_settings, 'tls')) {
            $array['tls'] = true;
            $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure');
            if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                $array['servername'] = $serverName;
            }
        }

        switch (data_get($protocol_settings, 'network')) {
            case 'tcp':
                $headerType = data_get($protocol_settings, 'network_settings.header.type', 'none');
                $array['network'] = ($headerType === 'http') ? 'http' : 'tcp';
                if ($headerType === 'http') {
                    if ($httpOpts = array_filter([
                        'headers' => data_get($protocol_settings, 'network_settings.header.request.headers'),
                        'path' => data_get($protocol_settings, 'network_settings.header.request.path', ['/'])
                    ])) {
                        $array['http-opts'] = $httpOpts;
                    }
                }
                break;
            case 'ws':
                $array['network'] = 'ws';
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['ws-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.headers.Host'))
                    $array['ws-opts']['headers'] = ['Host' => $host];
                break;
            case 'grpc':
                $array['network'] = 'grpc';
                if ($serviceName = data_get($protocol_settings, 'network_settings.serviceName'))
                    $array['grpc-opts']['grpc-service-name'] = $serviceName;
                break;
            default:
                break;
        }
        return $array;
    }

    public static function buildVless($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $array = [];
        $array['name'] = $server['name'];
        $array['type'] = 'vless';
        $array['server'] = $server['host'];
        $array['port'] = $server['port'];
        $array['uuid'] = $password;
        $array['alterId'] = 0;
        $array['cipher'] = 'auto';
        $array['udp'] = data_get($server, 'suzu_udp_enabled', true);
        $array['flow'] = data_get($protocol_settings, 'flow');
        $array['encryption'] = match (data_get($protocol_settings, 'encryption.enabled')) {
            true => data_get($protocol_settings, 'encryption.encryption', 'none'),
            default => 'none'
        };
        $array['tls'] = false;

        switch (data_get($protocol_settings, 'tls')) {
            case 1:
                $array['tls'] = true;
                $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false);
                if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                    $array['servername'] = $serverName;
                }
                break;
            case 2:
                $array['tls'] = true;
                $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'reality_settings.allow_insecure', false);
                $array['servername'] = data_get($protocol_settings, 'reality_settings.server_name');
                $array['reality-opts'] = [
                    'public-key' => data_get($protocol_settings, 'reality_settings.public_key'),
                    'short-id' => data_get($protocol_settings, 'reality_settings.short_id')
                ];
                break;
            default:
                break;
        }

        switch (data_get($protocol_settings, 'network')) {
            case 'tcp':
                $array['network'] = 'tcp';
                $headerType = data_get($protocol_settings, 'network_settings.header.type', 'none');
                if ($headerType === 'http') {
                    $array['network'] = 'http';
                    if ($httpOpts = array_filter([
                        'headers' => data_get($protocol_settings, 'network_settings.header.request.headers'),
                        'path' => data_get($protocol_settings, 'network_settings.header.request.path', ['/'])
                    ])) {
                        $array['http-opts'] = $httpOpts;
                    }
                }
                break;
            case 'ws':
                $array['network'] = 'ws';
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['ws-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.headers.Host'))
                    $array['ws-opts']['headers'] = ['Host' => $host];
                break;
            case 'grpc':
                $array['network'] = 'grpc';
                if ($serviceName = data_get($protocol_settings, 'network_settings.serviceName'))
                    $array['grpc-opts']['grpc-service-name'] = $serviceName;
                break;
            case 'h2':
                $array['network'] = 'h2';
                $array['h2-opts'] = [];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['h2-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $array['h2-opts']['host'] = is_array($host) ? $host : [$host];
                break;
            default:
                break;
        }
        return $array;
    }

    public static function buildTrojan($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $array = [];
        $array['name'] = $server['name'];
        $array['type'] = 'trojan';
        $array['server'] = $server['host'];
        $array['port'] = $server['port'];
        $array['password'] = $password;
        $array['udp'] = data_get($server, 'suzu_udp_enabled', true);
        if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
            $array['sni'] = $serverName;
        }
        $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false);

        switch (data_get($protocol_settings, 'network')) {
            case 'tcp':
                $array['network'] = 'tcp';
                break;
            case 'ws':
                $array['network'] = 'ws';
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['ws-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.headers.Host'))
                    $array['ws-opts']['headers'] = ['Host' => $host];
                break;
            case 'grpc':
                $array['network'] = 'grpc';
                if ($serviceName = data_get($protocol_settings, 'network_settings.serviceName'))
                    $array['grpc-opts']['grpc-service-name'] = $serviceName;
                break;
            default:
                $array['network'] = 'tcp';
                break;
        }
        return $array;
    }

    public static function buildSocks5($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $array = [];
        $array['name'] = $server['name'];
        $array['type'] = 'socks5';
        $array['server'] = $server['host'];
        $array['port'] = $server['port'];
        $array['udp'] = data_get($server, 'suzu_udp_enabled', true);

        $array['username'] = $password;
        $array['password'] = $password;

        // TLS 配置
        if (data_get($protocol_settings, 'tls')) {
            $array['tls'] = true;
            $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false);
        }

        return $array;
    }

    public static function buildHttp($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $array = [];
        $array['name'] = $server['name'];
        $array['type'] = 'http';
        $array['server'] = $server['host'];
        $array['port'] = $server['port'];

        $array['username'] = $password;
        $array['password'] = $password;

        // TLS 配置
        if (data_get($protocol_settings, 'tls')) {
            $array['tls'] = true;
            $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false);
        }

        return $array;
    }

    private function isMatch($exp, $str)
    {
        if (!$this->isRegexMemoized($exp)) {
            return false;
        }
        try {
            return preg_match($exp, $str) === 1;
        } catch (\Exception $e) {
            return false;
        }
    }

    private array $regexVerdicts = [];

    private function isRegexMemoized($exp)
    {
        $key = is_string($exp) ? $exp : gettype($exp);
        return $this->regexVerdicts[$key] ??= $this->isRegex($exp);
    }

    private function isRegex($exp)
    {
        if (empty($exp) || !is_string($exp)) {
            return false;
        }
        // F-F-01-03: cap pattern size; oversized template patterns are treated
        // as plain names so a pathological pattern cannot stall preg_match.
        if (strlen($exp) > 256) {
            return false;
        }
        // Only a properly delimited pattern can be a regex for preg_match.
        // Plain proxy-group names (e.g. group titles) are not regexes; feeding
        // them to preg_match only emits delimiter warnings.
        $delimiter = $exp[0];
        if (ctype_alnum($delimiter) || $delimiter === '\\') {
            return false;
        }
        $closingDelimiter = ['(' => ')', '[' => ']', '{' => '}', '<' => '>'][$delimiter] ?? $delimiter;
        $length = strlen($exp);
        $closing = null;
        for ($i = 1; $i < $length; $i++) {
            if ($exp[$i] === '\\') {
                $i++;
                continue;
            }
            if ($exp[$i] === $closingDelimiter) {
                $closing = $i;
                break;
            }
        }
        if ($closing === null) {
            return false;
        }
        $modifiers = substr($exp, $closing + 1);
        if ($modifiers !== '' && !ctype_alpha($modifiers)) {
            return false;
        }
        try {
            return preg_match($exp, '') !== false;
        } catch (\Exception $e) {
            return false;
        }
    }
}

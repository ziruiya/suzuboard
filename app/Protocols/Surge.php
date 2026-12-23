<?php

namespace App\Protocols;

use App\Utils\Helper;
use App\Support\AbstractProtocol;
use App\Support\AiDomainSplit;
use App\Models\Server;

class Surge extends AbstractProtocol
{
    use LoadsSubscriptionTemplates;

    public $flags = ['surge'];
    const CUSTOM_TEMPLATE_FILE = 'resources/rules/custom.surge.conf';
    const DEFAULT_TEMPLATE_FILE = 'resources/rules/default.surge.conf';

    public $allowedProtocols = [
        Server::TYPE_SHADOWSOCKS,
        Server::TYPE_VMESS,
        Server::TYPE_TROJAN,
        Server::TYPE_HYSTERIA,
        Server::TYPE_ANYTLS,
        Server::TYPE_SOCKS,
        Server::TYPE_HTTP,
    ];
    protected $protocolRequirements = [
        '*.hysteria.protocol_settings.version' => ['whitelist' => [2], 'strict' => true],
        // Surge versions itself by build number, not semver: 2398 is
        // the client build that introduced Hysteria 2 support, so
        // hysteria nodes are only offered to clients at or above it.
        // Re-check against the Surge release notes when this gate is
        // next touched (Shadowrocket's '2592' gate follows the same
        // build-number convention).
        'surge.hysteria.base_version' => '2398',
    ];

    protected const TRANSPORTS = [
        'vmess' => [0 => ['tcp', 'ws'], 1 => ['tcp', 'ws']],
        'trojan' => [1 => ['tcp']],
    ];


    /**
     * Strip the characters that would break out of a comma-separated
     * Surge/Surfboard proxy line: ',' would start a new field and CR/LF
     * would start a new line, letting a crafted server name/host/password/
     * sni/path value inject extra fields or whole lines into the
     * subscription config. Array values collapse to their first element
     * (same convention as Loon's sanitizeFields()). Normal values without
     * those characters pass through byte-identical.
     */
    private static function sanitizeField($value): string
    {
        if (is_array($value)) {
            $value = $value[0] ?? '';
        }
        return str_replace([',', "\r", "\n"], '', (string) $value);
    }

    private static function sanitizeFields(array $fields): array
    {
        return array_map(fn($field) => self::sanitizeField($field), $fields);
    }

    public function handle()
    {
        $servers = $this->servers;
        $user = $this->user;

        $appName = admin_setting('app_name', 'Suzu');

        $proxies = '';
        $proxyGroup = [];

        foreach ($servers as $item) {
            $line = '';
            if (
                $item['type'] === Server::TYPE_SHADOWSOCKS
                && in_array(data_get($item, 'protocol_settings.cipher'), [
                    'aes-128-gcm',
                    'aes-192-gcm',
                    'aes-256-gcm',
                    'chacha20-ietf-poly1305',
                    '2022-blake3-aes-128-gcm',
                    '2022-blake3-aes-256-gcm'
                ], true)
            ) {
                $line = self::buildShadowsocks($item['password'], $item);
            }
            if ($item['type'] === Server::TYPE_VMESS) {
                $line = self::buildVmess($item['password'], $item);
            }
            if ($item['type'] === Server::TYPE_TROJAN) {
                $line = self::buildTrojan($item['password'], $item);
            }
            if ($item['type'] === Server::TYPE_HYSTERIA) {
                $line = self::buildHysteria($item['password'], $item);
            }
            if ($item['type'] === Server::TYPE_ANYTLS) {
                $line = self::buildAnyTLS($item['password'], $item);
            }
            if ($item['type'] === Server::TYPE_SOCKS) {
                $line = self::buildSocks($item['password'], $item);
            }
            if ($item['type'] === Server::TYPE_HTTP) {
                $line = self::buildHttp($item['password'], $item);
            }
            if ($line !== '') {
                $proxies .= $line;
                $proxyGroup[] = self::sanitizeField($item['name']);
            }
        }

        $config = $this->loadTextTemplate('surge');

        // Subscription link: never build the token-bearing subscribe
        // URL from the request Host header - passing an attacker-chosen
        // Host as the base puts the user's token path on the attacker's
        // domain. The link always comes from the configured/registry
        // subscribe base. The Host is only reused, strictly validated,
        // for the DOMAIN direct rule; anything malformed falls back to
        // the trusted link's host.
        $subsURL = Helper::getSubscribeUrl($user['token']);
        $subsDomain = request()->header('Host');
        if (!is_string($subsDomain) || !preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?(?::\d{1,5})?$/D', $subsDomain)) {
            $subsDomain = parse_url($subsURL, PHP_URL_HOST) ?: '';
        } elseif (preg_match('/:(\d+)$/', $subsDomain, $portMatch) && ((int) $portMatch[1] < 1 || (int) $portMatch[1] > 65535)) {
            // F-F-03-20: the FIX-P11 regex admits up to 5 port digits
            // (99999); a syntactically valid but out-of-range port must
            // also fall back to the trusted subscribe host.
            $subsDomain = parse_url($subsURL, PHP_URL_HOST) ?: '';
        }

        $config = str_replace('$subs_link', $subsURL, $config);
        $config = str_replace('$subs_domain', $subsDomain, $config);
        $config = str_replace('$proxies', $proxies, $config);
        $config = str_replace('$proxy_group', implode(', ', $proxyGroup), $config);

        $upload = round($user['u'] / (1024 * 1024 * 1024), 2);
        $download = round($user['d'] / (1024 * 1024 * 1024), 2);
        $useTraffic = $upload + $download;
        $totalTraffic = round($user['transfer_enable'] / (1024 * 1024 * 1024), 2);
        $unusedTraffic = max(0, $totalTraffic - $useTraffic);
        $expireDate = $user['expired_at'] === NULL ? '长期有效' : date('Y-m-d H:i:s', $user['expired_at']);
        $subscribeInfo = "title=" . self::sanitizeField($appName) . "订阅信息, content=上传流量：{$upload}GB\\n下载流量：{$download}GB\\n剩余流量：{$unusedTraffic}GB\\n套餐流量：{$totalTraffic}GB\\n到期时间：{$expireDate}";
        $config = str_replace('$subscribe_info', $subscribeInfo, $config);

        // AI domain split (2026-12-24): add the clean-exit url-test
        // group and the AI lead rules to the text config. No clean
        // node (or a template without the section anchors) leaves
        // the config byte-identical. See AiDomainSplit.
        $config = AiDomainSplit::injectTextConfig($config, $proxyGroup);

        return response($config, 200)
            ->header('content-type', 'application/octet-stream')
            ->header('content-disposition', "attachment;filename*=UTF-8''" . rawurlencode($appName) . ".conf");
    }


    public static function buildShadowsocks($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        // Surge's SS policy only carries the built-in obfs plugin
        // (see the Surge manual's Shadowsocks policy page); a node
        // whose server-side plugin is anything else cannot be
        // expressed in this format, so it is omitted instead of being
        // emitted without its transport plugin.
        $plugin = data_get($protocol_settings, 'plugin');
        if ($plugin && !in_array($plugin, ['obfs', 'obfs-local'], true)) {
            return '';
        }
        $config = [
            "{$server['name']} = ss",
            Helper::wrapIPv6($server['host']),
            "{$server['port']}",
            "encrypt-method={$protocol_settings['cipher']}",
            "password={$password}",
            'tfo=true',
            'udp-relay=' . (data_get($server, 'suzu_udp_enabled', true) ? 'true' : 'false')
        ];
        if (data_get($protocol_settings, 'plugin') && data_get($protocol_settings, 'plugin_opts')) {
            $plugin = data_get($protocol_settings, 'plugin');
            $pluginOpts = data_get($protocol_settings, 'plugin_opts', '');
            // Parse plugin options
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
            switch ($plugin) {
                case 'obfs':
                case 'obfs-local':
                    if (isset($parsedOpts['obfs'])) {
                        $config[] = "obfs={$parsedOpts['obfs']}";
                    }
                    if (isset($parsedOpts['obfs-host'])) {
                        $config[] = "obfs-host={$parsedOpts['obfs-host']}";
                    }
                    if (isset($parsedOpts['path'])) {
                        $config[] = "obfs-uri={$parsedOpts['path']}";
                    }
                    break;
            }
        }
        $config = array_filter(self::sanitizeFields($config), fn ($value) => $value !== '' && $value !== null);
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    public static function buildVmess($uuid, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        if (!self::supportsTransport('vmess', $protocol_settings)) {
            return '';
        }
        $config = [
            "{$server['name']} = vmess",
            Helper::wrapIPv6($server['host']),
            "{$server['port']}",
            "username={$uuid}",
            "vmess-aead=true",
            'tfo=true',
            'udp-relay=' . (data_get($server, 'suzu_udp_enabled', true) ? 'true' : 'false')
        ];

        if (data_get($protocol_settings, 'tls')) {
            array_push($config, 'tls=true');
            if (data_get($protocol_settings, 'tls_settings')) {
                $tlsSettings = data_get($protocol_settings, 'tls_settings');
                if (data_get($tlsSettings, 'allow_insecure'))
                    array_push($config, 'skip-cert-verify=' . ($tlsSettings['allow_insecure'] ? 'true' : 'false'));
                if (data_get($tlsSettings, 'server_name'))
                    array_push($config, "sni={$tlsSettings['server_name']}");
            }
        }
        if (data_get($protocol_settings, 'network') === 'ws') {
            array_push($config, 'ws=true');
            if (data_get($protocol_settings, 'network_settings')) {
                $wsSettings = data_get($protocol_settings, 'network_settings');
                if (data_get($wsSettings, 'path'))
                    array_push($config, "ws-path={$wsSettings['path']}");
                if (data_get($wsSettings, 'headers.Host'))
                    array_push($config, "ws-headers=Host:{$wsSettings['headers']['Host']}");
            }
        }

        $uri = implode(',', self::sanitizeFields($config));
        $uri .= "\r\n";
        return $uri;
    }

    public static function buildTrojan($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        if (!self::supportsTransport('trojan', $protocol_settings)) {
            return '';
        }
        $config = [
            "{$server['name']} = trojan",
            Helper::wrapIPv6($server['host']),
            "{$server['port']}",
            "password={$password}",
            data_get($protocol_settings, 'tls_settings.server_name') ? "sni=" . data_get($protocol_settings, 'tls_settings.server_name') : "",
            'tfo=true',
            'udp-relay=' . (data_get($server, 'suzu_udp_enabled', true) ? 'true' : 'false')
        ];
        if (data_get($protocol_settings, 'tls_settings.allow_insecure', false)) {
            $config[] = 'skip-cert-verify=true';
        }
        $config = array_filter(self::sanitizeFields($config), fn ($value) => $value !== '' && $value !== null);
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    //参考文档: https://manual.nssurge.com/policy/proxy.html
    public static function buildAnyTLS($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $config = [
            "{$server['name']} = anytls",
            Helper::wrapIPv6($server['host']),
            "{$server['port']}",
            "password={$password}",
            // tfo is a Surge common policy parameter and matches the
            // Surfboard renderer's output for the same node. No
            // udp-relay parameter exists for Surge AnyTLS policies:
            // the manual states UDP relay is always supported with no
            // extra parameter, so none is emitted here.
            'tfo=true',
        ];
        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $config[] = "sni={$serverName}";
        }
        if (data_get($protocol_settings, 'tls.allow_insecure')) {
            $config[] = 'skip-cert-verify=true';
        }
        $config = array_filter(self::sanitizeFields($config), fn ($value) => $value !== '' && $value !== null);
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    //参考文档: https://manual.nssurge.com/policy/proxy.html
    public static function buildHysteria($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        if (data_get($protocol_settings, 'version') != 2 || data_get($protocol_settings, 'obfs.open')) {
            return '';
        }
        $config = [
            "{$server['name']} = hysteria2",
            Helper::wrapIPv6($server['host']),
            "{$server['port']}",
            "password={$password}",
            data_get($protocol_settings, 'tls.server_name') ? "sni=" . data_get($protocol_settings, 'tls.server_name') : "",
            'udp-relay=' . (data_get($server, 'suzu_udp_enabled', true) ? 'true' : 'false')
        ];
        if (data_get($protocol_settings, 'bandwidth.up')) {
            $config[] = "upload-bandwidth=" . data_get($protocol_settings, 'bandwidth.up');
        }
        if (data_get($protocol_settings, 'bandwidth.down')) {
            $config[] = "download-bandwidth=" . data_get($protocol_settings, 'bandwidth.down');
        }
        if (data_get($protocol_settings, 'tls.allow_insecure')) {
            $config[] = 'skip-cert-verify=true';
        }
        $config = array_filter(self::sanitizeFields($config), fn ($value) => $value !== '' && $value !== null);
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    //参考文档: https://manual.nssurge.com/policy/proxy.html
    public static function buildSocks($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $type = data_get($protocol_settings, 'tls') ? 'socks5-tls' : 'socks5';
        $config = [
            "{$server['name']} = {$type}",
            Helper::wrapIPv6($server['host']),
            "{$server['port']}",
            "{$password}",
            "{$password}",
        ];

        if (data_get($protocol_settings, 'tls')) {
            if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                $config[] = "sni={$serverName}";
            }
            if (data_get($protocol_settings, 'tls_settings.allow_insecure')) {
                $config[] = 'skip-cert-verify=true';
            }
        }
        $config[] = 'udp-relay=' . (data_get($server, 'suzu_udp_enabled', true) ? 'true' : 'false');

        // F-F-03-37: socks5 fields are positional - a bare array_filter()
        // would drop a '0'/empty credential or host and shift every
        // following field. Only the empty-string placeholder may go.
        $config = array_filter(self::sanitizeFields($config), fn($field) => $field !== '' && $field !== null);
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    //参考文档: https://manual.nssurge.com/policy/proxy.html
    public static function buildHttp($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $type = data_get($protocol_settings, 'tls') ? 'https' : 'http';
        $config = [
            "{$server['name']} = {$type}",
            Helper::wrapIPv6($server['host']),
            "{$server['port']}",
            "{$password}",
            "{$password}",
        ];

        if (data_get($protocol_settings, 'tls')) {
            if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                $config[] = "sni={$serverName}";
            }
            if (data_get($protocol_settings, 'tls_settings.allow_insecure')) {
                $config[] = 'skip-cert-verify=true';
            }
        }

        // F-F-03-40: same positional-field hazard as buildSocks.
        $config = array_filter(self::sanitizeFields($config), fn($field) => $field !== '' && $field !== null);
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }
}

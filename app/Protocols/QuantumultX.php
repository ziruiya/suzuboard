<?php

namespace App\Protocols;

use App\Utils\Helper;
use App\Support\AbstractProtocol;
use App\Models\Server;
use Illuminate\Support\Facades\Log;

class QuantumultX extends AbstractProtocol
{
    public $flags = ['quantumult%20x', 'quantumult-x'];
    public $allowedProtocols = [
        Server::TYPE_SHADOWSOCKS,
        Server::TYPE_VMESS,
        Server::TYPE_VLESS,
        Server::TYPE_TROJAN,
        Server::TYPE_ANYTLS,
        Server::TYPE_SOCKS,
        Server::TYPE_HTTP,
    ];

    protected const TRANSPORTS = [
        'vmess' => [0 => ['tcp', 'tcp-http', 'ws'], 1 => ['tcp', 'ws']],
        'vless' => [0 => ['tcp', 'tcp-http', 'ws'], 1 => ['tcp', 'ws'], 2 => ['tcp']],
        'trojan' => [1 => ['tcp', 'ws'], 2 => ['tcp', 'ws']],
    ];

    /**
     * F-F-02-01: QX lines are comma-separated key=value pairs. A raw comma
     * or CRLF inside any interpolated value shifts the parse and can inject
     * forged parameters (e.g. a second udp-relay). Percent-encode commas,
     * strip CR/LF; '=' is safe because QX splits each pair on the first '='.
     */
    private static function qx($value): string
    {
        return str_replace([',', "\r", "\n"], ['%2C', '', ''], (string) ($value ?? ''));
    }

    public function handle()
    {
        $servers = $this->servers;
        $user = $this->user;
        $uri = '';
        foreach ($servers as $item) {
            $uri .= match ($item['type']) {
                Server::TYPE_SHADOWSOCKS => self::buildShadowsocks($item['password'], $item),
                Server::TYPE_VMESS => self::buildVmess($item['password'], $item),
                Server::TYPE_VLESS => self::buildVless($item['password'], $item),
                Server::TYPE_TROJAN => self::buildTrojan($item['password'], $item),
                Server::TYPE_ANYTLS => self::buildAnyTLS($item['password'], $item),
                Server::TYPE_SOCKS => self::buildSocks5($item['password'], $item),
                Server::TYPE_HTTP => self::buildHttp($item['password'], $item),
                default => ''
            };
        }
        return response(base64_encode($uri))
            ->header('content-type', 'text/plain')
            ->header('subscription-userinfo', "upload={$user['u']}; download={$user['d']}; total={$user['transfer_enable']}; expire={$user['expired_at']}");
    }

    public static function buildShadowsocks($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $password = data_get($server, 'password', $password);
        $addr = Helper::wrapIPv6($server['host']);
        $config = [
            "shadowsocks={$addr}:{$server['port']}",
            "method=" . self::qx(data_get($protocol_settings, 'cipher')),
            "password=" . self::qx($password),
        ];

        if (data_get($protocol_settings, 'plugin') && data_get($protocol_settings, 'plugin_opts')) {
            $plugin = data_get($protocol_settings, 'plugin');
            $pluginOpts = data_get($protocol_settings, 'plugin_opts', '');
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
            if ($plugin === 'obfs') {
                if (isset($parsedOpts['obfs'])) {
                    $config[] = "obfs=" . self::qx($parsedOpts['obfs']);
                }
                if (isset($parsedOpts['obfs-host'])) {
                    $config[] = "obfs-host=" . self::qx($parsedOpts['obfs-host']);
                }
                if (isset($parsedOpts['path'])) {
                    $config[] = "obfs-uri=" . self::qx($parsedOpts['path']);
                }
            } elseif ($plugin === 'v2ray-plugin') {
                // F-F-02-02: previously every non-obfs plugin was silently
                // dropped. Map v2ray-plugin websocket mode onto QX obfs.
                $mode = $parsedOpts['mode'] ?? 'websocket';
                if ($mode === 'websocket') {
                    // 'tls' arrives as a bare flag (no '='), which the
                    // key=value parser above drops; check raw segments.
                    $useTls = isset($parsedOpts['tls'])
                        || in_array('tls', array_map('trim', explode(';', (string) $pluginOpts)), true);
                    $config[] = 'obfs=' . ($useTls ? 'wss' : 'ws');
                    if (isset($parsedOpts['host'])) {
                        $config[] = "obfs-host=" . self::qx($parsedOpts['host']);
                    }
                    if (isset($parsedOpts['path'])) {
                        $config[] = "obfs-uri=" . self::qx($parsedOpts['path']);
                    }
                } else {
                    Log::warning('[QuantumultX] unsupported v2ray-plugin mode; node emitted without plugin', ['mode' => $mode]);
                }
            } elseif ($plugin !== null && $plugin !== '') {
                Log::warning('[QuantumultX] unsupported shadowsocks plugin; node emitted without plugin', ['plugin' => $plugin]);
            }
        }

        self::applyCommonSettings($config, $server);

        return implode(',', array_filter($config)) . "\r\n";
    }

    public static function buildVmess($uuid, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        if (!self::supportsTransport('vmess', $protocol_settings)) {
            Log::warning('[QuantumultX] vmess node skipped: unsupported transport', ['server_id' => $server['id'] ?? null, 'tls' => data_get($protocol_settings, 'tls'), 'network' => data_get($protocol_settings, 'network')]);
            return '';
        }
        $addr = Helper::wrapIPv6($server['host']);
        $config = [
            "vmess={$addr}:{$server['port']}",
            "method=" . self::qx(data_get($protocol_settings, 'cipher', 'chacha20-poly1305')),
            "password=" . self::qx($uuid),
        ];

        self::applyTransportSettings($config, $protocol_settings);
        self::applyCommonSettings($config, $server);

        return implode(',', array_filter($config)) . "\r\n";
    }

    public static function buildVless($uuid, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        if (!self::supportsTransport('vless', $protocol_settings)) {
            Log::warning('[QuantumultX] vless node skipped: unsupported transport', ['server_id' => $server['id'] ?? null, 'tls' => data_get($protocol_settings, 'tls'), 'network' => data_get($protocol_settings, 'network')]);
            return '';
        }
        $addr = Helper::wrapIPv6($server['host']);
        $config = [
            "vless={$addr}:{$server['port']}",
            'method=none',
            "password=" . self::qx($uuid),
        ];

        self::applyTransportSettings($config, $protocol_settings);

        if ($flow = data_get($protocol_settings, 'flow')) {
            $config[] = "vless-flow=" . self::qx($flow);
        }

        self::applyCommonSettings($config, $server);

        return implode(',', array_filter($config)) . "\r\n";
    }

    private static function applyTransportSettings(&$config, $settings, bool $nativeTls = false, ?array $tlsData = null)
    {
        $tlsMode = (int) (data_get($settings, 'tls') ?? ($nativeTls ? 1 : 0));
        $network = data_get($settings, 'network', 'tcp');
        $host = null;
        $isWs = $network === 'ws';

        switch ($network) {
            case 'ws':
                $config[] = $tlsMode ? 'obfs=wss' : 'obfs=ws';
                if ($path = data_get($settings, 'network_settings.path')) {
                    $config[] = "obfs-uri=" . self::qx($path);
                }
                $host = data_get($settings, 'network_settings.headers.Host');
                break;
            case 'tcp':
                $headerType = data_get($settings, 'network_settings.header.type', 'tcp');
                if ($headerType === 'http') {
                    $config[] = 'obfs=http';
                    $paths = data_get($settings, 'network_settings.header.request.path', ['/']);
                    $config[] = 'obfs-uri=' . self::qx(is_array($paths) ? ($paths[0] ?? '/') : $paths);
                    $hostVal = data_get($settings, 'network_settings.header.request.headers.Host');
                    $host = is_array($hostVal) ? ($hostVal[0] ?? null) : $hostVal;
                } elseif ($tlsMode) {
                    $config[] = $nativeTls ? 'over-tls=true' : 'obfs=over-tls';
                }
                break;
        }

        switch ($tlsMode) {
            case 2: // Reality
                $host = $host ?? data_get($settings, 'reality_settings.server_name');
                if ($pubKey = data_get($settings, 'reality_settings.public_key')) {
                    $config[] = "reality-base64-pubkey=" . self::qx($pubKey);
                }
                if ($shortId = data_get($settings, 'reality_settings.short_id')) {
                    $config[] = "reality-hex-shortid=" . self::qx($shortId);
                }
                break;
            case 1: // TLS
                $resolved = $tlsData ?? (array) data_get($settings, 'tls_settings', []);
                $allowInsecure = (bool) ($resolved['allow_insecure'] ?? false);
                $config[] = 'tls-verification=' . ($allowInsecure ? 'false' : 'true');
                $host = $host ?? ($resolved['server_name'] ?? null);
                break;
        }

        if ($host) {
            $config[] = ($nativeTls && !$isWs) ? "tls-host=" . self::qx($host) : "obfs-host=" . self::qx($host);
        }
    }

    private static function applyCommonSettings(&$config, $server)
    {
        $config[] = 'fast-open=true';
        if ($server['type'] !== Server::TYPE_HTTP) {
            $config[] = 'udp-relay=' . (data_get($server, 'suzu_udp_enabled', true) ? 'true' : 'false');
        }
        $config[] = "tag=" . self::qx($server['name']);
    }

    public static function buildTrojan($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        if (!self::supportsTransport('trojan', $protocol_settings)) {
            Log::warning('[QuantumultX] trojan node skipped: unsupported transport', ['server_id' => $server['id'] ?? null, 'tls' => data_get($protocol_settings, 'tls'), 'network' => data_get($protocol_settings, 'network')]);
            return '';
        }
        $addr = Helper::wrapIPv6($server['host']);
        $config = [
            "trojan={$addr}:{$server['port']}",
            "password=" . self::qx($password),
        ];

        $tlsData = [
            'allow_insecure' => data_get($protocol_settings, 'tls_settings.allow_insecure', false),
            'server_name' => data_get($protocol_settings, 'tls_settings.server_name'),
        ];
        self::applyTransportSettings($config, $protocol_settings, true, $tlsData);
        self::applyCommonSettings($config, $server);

        return implode(',', array_filter($config)) . "\r\n";
    }

    public static function buildAnyTLS($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $addr = Helper::wrapIPv6($server['host']);
        $config = [
            "anytls={$addr}:{$server['port']}",
            "password=" . self::qx($password),
            'udp-relay=' . (data_get($server, 'suzu_udp_enabled', true) ? 'true' : 'false'),
            "tag=" . self::qx($server['name']),
            "over-tls=true",
        ];

        // Always emit tls-verification explicitly: relying on the QX
        // client default (currently false) would silently invert the
        // admin's allow_insecure=true intent if that default changes.
        $allowInsecure = (bool) data_get($protocol_settings, 'tls.allow_insecure', false);
        $config[] = 'tls-verification=' . ($allowInsecure ? 'false' : 'true');

        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $config[] = "tls-host=" . self::qx($serverName);
        }

        return implode(',', array_filter($config)) . "\r\n";
    }

    /**
     * socks5/http 节点的 tls 字段缺省为 0（见 Server::PROTOCOL_CONFIGURATIONS
     * 中 TYPE_SOCKS / TYPE_HTTP 的定义），未显式配置 TLS 时不得套用
     * nativeTls 的缺省 1，否则明文节点会被误标 over-tls=true。
     * 只有节点真实配置了 tls 时才保留其值输出 over-tls。
     */
    private static function nativeProxySettings($protocol_settings): array
    {
        $settings = (array) $protocol_settings;
        $settings['tls'] = (int) data_get($settings, 'tls', 0);
        return $settings;
    }

    public static function buildSocks5($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $addr = Helper::wrapIPv6($server['host']);
        $config = [
            "socks5={$addr}:{$server['port']}",
            "username=" . self::qx($password),
            "password=" . self::qx($password),
        ];

        self::applyTransportSettings($config, self::nativeProxySettings($protocol_settings), true);
        self::applyCommonSettings($config, $server);

        return implode(',', array_filter($config)) . "\r\n";
    }

    public static function buildHttp($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $addr = Helper::wrapIPv6($server['host']);
        $config = [
            "http={$addr}:{$server['port']}",
            "username=" . self::qx($password),
            "password=" . self::qx($password),
        ];

        self::applyTransportSettings($config, self::nativeProxySettings($protocol_settings), true);
        self::applyCommonSettings($config, $server);

        return implode(',', array_filter($config)) . "\r\n";
    }
}

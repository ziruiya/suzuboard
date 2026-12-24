<?php

namespace App\Services;

use App\Models\Server;
use Illuminate\Support\Arr;

final class NodeConfigProjection
{
    public static function project(Server $node): array
    {
        $nodeType = $node->type;
        $protocolSettings = $node->protocol_settings;
        $serverPort = $node->server_port;
        $host = $node->host;

        $baseConfig = [
            'protocol' => $nodeType,
            'listen_ip' => '0.0.0.0',
            'server_port' => (int) $serverPort,
            'network' => data_get($protocolSettings, 'network'),
            'networkSettings' => data_get($protocolSettings, 'network_settings') ?: null,
        ];

        $response = match ($nodeType) {
            'shadowsocks' => [
                ...$baseConfig,
                'cipher' => data_get($protocolSettings, 'cipher'),
                'plugin' => data_get($protocolSettings, 'plugin'),
                'plugin_opts' => data_get($protocolSettings, 'plugin_opts'),
                // D-P1-02: resolved centrally (stored random key,
                // parent-aware for child nodes, all three 2022
                // ciphers — chacha20-poly1305 used to get null here
                // while subscriptions issued a full password).
                'server_key' => ServerKeyResolver::effectiveKey($node),
                // BF A-route: every key the agent must accept for
                // this node, primary (server_key) first. During the
                // staged transition this carries both the legacy
                // derivation and the stored random key, so clients
                // that have not refreshed their subscription keep
                // working; agents that only read server_key keep
                // the pre-transition behaviour.
                'server_keys' => ServerKeyResolver::acceptedKeys($node),
            ],
            'vmess' => [
                ...$baseConfig,
                'tls' => (int) data_get($protocolSettings, 'tls', 0),
                'tls_settings' => self::tls(self::arr(data_get($protocolSettings, 'tls_settings'))),
                'multiplex' => data_get($protocolSettings, 'multiplex'),
            ],
            'trojan' => [
                ...$baseConfig,
                'host' => $host,
                'server_name' => data_get($protocolSettings, 'tls_settings.server_name'),
                'multiplex' => data_get($protocolSettings, 'multiplex'),
                'tls' => (int) data_get($protocolSettings, 'tls', 0),
                'tls_settings' => match ((int) data_get($protocolSettings, 'tls', 0)) {
                        2 => self::reality(self::arr(data_get($protocolSettings, 'reality_settings'))),
                        default => self::tls(self::arr(data_get($protocolSettings, 'tls_settings'))),
                    },
            ],
            'vless' => [
                ...$baseConfig,
                'tls' => (int) data_get($protocolSettings, 'tls', 0),
                'flow' => data_get($protocolSettings, 'flow'),
                'decryption' => match (data_get($protocolSettings, 'encryption.enabled')) {
                    true => data_get($protocolSettings, 'encryption.decryption'),
                    default => null,
                },
                'tls_settings' => match ((int) data_get($protocolSettings, 'tls', 0)) {
                        2 => self::reality(self::arr(data_get($protocolSettings, 'reality_settings'))),
                        default => self::tls(self::arr(data_get($protocolSettings, 'tls_settings'))),
                    },
                'multiplex' => data_get($protocolSettings, 'multiplex'),
            ],
            'hysteria' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
                'version' => (int) data_get($protocolSettings, 'version', 0),
                'host' => $host,
                'server_name' => data_get($protocolSettings, 'tls.server_name'),
                'tls_settings' => self::tls(self::arr(data_get($protocolSettings, 'tls'))),
                'up_mbps' => (int) data_get($protocolSettings, 'bandwidth.up', 0),
                'down_mbps' => (int) data_get($protocolSettings, 'bandwidth.down', 0),
                ...match ((int) data_get($protocolSettings, 'version', 0)) {
                        1 => ['obfs' => data_get($protocolSettings, 'obfs.password')],
                        2 => [
                            'obfs' => data_get($protocolSettings, 'obfs.open') ? data_get($protocolSettings, 'obfs.type') : null,
                            'obfs-password' => data_get($protocolSettings, 'obfs.password'),
                        ],
                        default => [],
                    },
            ],
            'tuic' => [
                ...$baseConfig,
                'version' => (int) data_get($protocolSettings, 'version', 0),
                'server_port' => (int) $serverPort,
                'server_name' => data_get($protocolSettings, 'tls.server_name'),
                'congestion_control' => data_get($protocolSettings, 'congestion_control'),
                'tls_settings' => self::tls(self::arr(data_get($protocolSettings, 'tls'))),
                'auth_timeout' => '3s',
                'zero_rtt_handshake' => false,
                'heartbeat' => '3s',
            ],
            'anytls' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
                'server_name' => data_get($protocolSettings, 'tls.server_name'),
                'tls_settings' => self::tls(self::arr(data_get($protocolSettings, 'tls'))),
                'padding_scheme' => data_get($protocolSettings, 'padding_scheme'),
            ],
            'socks' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
                'tls' => (int) data_get($protocolSettings, 'tls', 0),
                'tls_settings' => self::tls(self::arr(data_get($protocolSettings, 'tls_settings'))),
            ],
            'naive' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
                'tls' => (int) data_get($protocolSettings, 'tls', 0),
                'tls_settings' => self::tls(self::arr(data_get($protocolSettings, 'tls_settings'))),
            ],
            'http' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
                'tls' => (int) data_get($protocolSettings, 'tls', 0),
                'tls_settings' => self::tls(self::arr(data_get($protocolSettings, 'tls_settings'))),
            ],
            'mieru' => [
                ...$baseConfig,
                'server_port' => (int) $serverPort,
                'transport' => data_get($protocolSettings, 'transport', 'TCP'),
                'traffic_pattern' => data_get($protocolSettings, 'traffic_pattern'),
            ],
            // F-P-25-10: an unknown type used to return [] silently,
            // discarding even baseConfig and leaving the node dead with
            // no trace. Keep the base config and leave an audit trail.
            default => self::unknownType($nodeType, $baseConfig),
        };

        if (!empty($node['route_ids'])) {
            $response['routes'] = ServerService::getRoutes($node['route_ids']);
        }

        if (!empty($node['custom_outbounds'])) {
            $response['custom_outbounds'] = $node['custom_outbounds'];
        }

        if (!empty($node['custom_routes'])) {
            $response['custom_routes'] = $node['custom_routes'];
        }

        if (!empty($node['cert_config'])) {
            $certConfig = $node['cert_config'];
            // Normalize: accept both "mode" and "cert_mode" from the database
            if (isset($certConfig['mode']) && !isset($certConfig['cert_mode'])) {
                $certConfig['cert_mode'] = $certConfig['mode'];
                unset($certConfig['mode']);
            }
            if (data_get($certConfig, 'cert_mode') !== 'none') {
                $response['cert_config'] = $certConfig;
            }
        }

        return $response;
    }

    /**
     * F-P-25-08: protocol_settings sub-structures (tls / tls_settings /
     * reality_settings) may be missing, null, or non-array when a node's
     * stored settings are incomplete. Only arrays may reach the ?array
     * helpers below; anything else degrades to null instead of a TypeError
     * that would abort the whole config projection batch.
     */
    private static function arr(mixed $value): ?array
    {
        return is_array($value) ? $value : null;
    }

    private static function unknownType(string $nodeType, array $baseConfig): array
    {
        \Illuminate\Support\Facades\Log::warning('[NodeConfigProjection] unknown node type, serving base config only', ['type' => $nodeType]);
        return $baseConfig;
    }

    private static function tls(?array $settings): ?array
    {
        if ($settings === null) {
            return null;
        }

        $tls = Arr::only($settings, ['server_name', 'allow_insecure', 'ech']);
        if (isset($tls['ech'])) {
            $tls['ech'] = Arr::only($tls['ech'], ['enabled', 'config', 'query_server_name', 'key', 'key_path', 'config_path']);
        }

        return $tls;
    }

    private static function reality(?array $settings): ?array
    {
        return $settings === null ? null : Arr::only($settings, [
            'server_name', 'server_port', 'public_key', 'private_key', 'short_id', 'allow_insecure',
        ]);
    }
}

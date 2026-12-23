<?php

namespace App\Protocols;

use App\Support\AbstractProtocol;
use App\Models\Server;

class Shadowsocks extends AbstractProtocol
{
    public $flags = ['shadowsocks'];

    public $allowedProtocols = [
        Server::TYPE_SHADOWSOCKS,
    ];

    public function handle()
    {
        $servers = $this->servers;
        $user = $this->user;

        $configs = [];
        $subs = [];
        $subs['servers'] = [];

        $bytesUsed = $user['u'] + $user['d'];
        $bytesRemaining = max(0, $user['transfer_enable'] - $bytesUsed);

        foreach ($servers as $item) {
            if (
                $item['type'] === 'shadowsocks'
                // F-F-02-14: include SS2022 and xchacha ciphers that the
                // other builders already support.
                && in_array(data_get($item, 'protocol_settings.cipher'), ['aes-128-gcm', 'aes-256-gcm', 'aes-192-gcm', 'chacha20-ietf-poly1305', 'xchacha20-ietf-poly1305', '2022-blake3-aes-128-gcm', '2022-blake3-aes-256-gcm', '2022-blake3-chacha20-poly1305'])
            ) {
                array_push($configs, self::SIP008($item, $user));
            }
        }

        $subs['version'] = 1;
        $subs['bytes_used'] = $bytesUsed;
        $subs['bytes_remaining'] = $bytesRemaining;
        $subs['servers'] = array_merge($subs['servers'], $configs);

        return response()->json($subs)
            ->header('content-type', 'application/json')
            ->header('subscription-userinfo', "upload={$user['u']}; download={$user['d']}; total={$user['transfer_enable']}; expire={$user['expired_at']}");
    }

    public static function SIP008($server, $user)
    {
        $config = [
            "id" => $server['id'],
            "remarks" => $server['name'],
            "server" => $server['host'],
            "server_port" => $server['port'],
            "password" => $server['password'],
            "method" => data_get($server, 'protocol_settings.cipher')
        ];
        // F-F-02-15: carry plugin configuration instead of silently
        // downgrading plugin nodes to bare connections.
        if (data_get($server, 'protocol_settings.plugin') && data_get($server, 'protocol_settings.plugin_opts')) {
            $config['plugin'] = data_get($server, 'protocol_settings.plugin');
            $config['plugin_opts'] = data_get($server, 'protocol_settings.plugin_opts');
        }
        return $config;
    }
}

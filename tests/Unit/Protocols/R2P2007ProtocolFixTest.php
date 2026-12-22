<?php

namespace Tests\Unit\Protocols;

use App\Models\Server;
use App\Protocols\QuantumultX;
use App\Protocols\Shadowrocket;
use App\Protocols\Shadowsocks;
use App\Protocols\SingBox;
use App\Protocols\Stash;
use Tests\TestCase;

/**
 * R2-P2-007 regression coverage for F-F-02-01/02/03/06/07/08/10/11/12/14/15/
 * 19/20/21/22/23/24/25/31/32/33/34/35/36/37/42.
 * (Built by Claude; Codex quota exhausted until 2026-12-27.)
 */
class R2P2007ProtocolFixTest extends TestCase
{
    private function server(string $type, array $settings, array $extra = []): array
    {
        return array_merge([
            'id' => 7,
            'name' => 'Node A',
            'host' => 'node.example.test',
            'port' => 8443,
            'type' => $type,
            'protocol_settings' => $settings,
        ], $extra);
    }

    private function singBox(): SingBox
    {
        $ref = new \ReflectionClass(SingBox::class);
        $obj = $ref->newInstanceWithoutConstructor();
        return $obj;
    }

    private function setProp(object $obj, string $name, $value): void
    {
        $ref = new \ReflectionClass($obj);
        while ($ref && !$ref->hasProperty($name)) {
            $ref = $ref->getParentClass();
        }
        $prop = $ref->getProperty($name);
        $prop->setAccessible(true);
        $prop->setValue($obj, $value);
    }

    private function callProtected(object $obj, string $method, array $args)
    {
        $m = new \ReflectionMethod($obj, $method);
        $m->setAccessible(true);
        return $m->invokeArgs($obj, $args);
    }

    // ---- QuantumultX ----

    public function test_qx_password_and_tag_cannot_inject_params(): void
    {
        $line = QuantumultX::buildShadowsocks("pw,udp-relay=true\r\nx", $this->server(Server::TYPE_SHADOWSOCKS, ['cipher' => 'aes-256-gcm'], ['name' => 'Evil,tag=1']));
        $this->assertSame(1, substr_count($line, ',udp-relay='));
        $this->assertStringNotContainsString("\r\nx", $line);
        $this->assertStringContainsString('password=pw%2Cudp-relay=truex', $line);
        $this->assertStringContainsString('tag=Evil%2Ctag=1', $line);
    }

    public function test_qx_v2ray_plugin_is_mapped_not_dropped(): void
    {
        $line = QuantumultX::buildShadowsocks('pw', $this->server(Server::TYPE_SHADOWSOCKS, [
            'cipher' => 'aes-256-gcm', 'plugin' => 'v2ray-plugin',
            'plugin_opts' => 'mode=websocket;host=cdn.example.test;path=/ws;tls',
        ]));
        $this->assertStringContainsString('obfs=wss', $line);
        $this->assertStringContainsString('obfs-host=cdn.example.test', $line);
        $this->assertStringContainsString('obfs-uri=/ws', $line);
    }

    public function test_qx_reality_trojan_is_emitted(): void
    {
        $line = QuantumultX::buildTrojan('pw', $this->server(Server::TYPE_TROJAN, [
            'tls' => 2, 'network' => 'tcp',
            'reality_settings' => ['server_name' => 'sni.example.test', 'public_key' => 'PUBKEY', 'short_id' => 'abcd'],
        ]));
        $this->assertStringStartsWith('trojan=', $line);
        $this->assertStringContainsString('reality-base64-pubkey=PUBKEY', $line);
    }

    public function test_qx_unsupported_transport_returns_empty(): void
    {
        $line = QuantumultX::buildVmess('uuid', $this->server(Server::TYPE_VMESS, ['tls' => 0, 'network' => 'grpc']));
        $this->assertSame('', $line);
    }

    // ---- Shadowrocket ----

    public function test_sr_vmess_userinfo_is_urlsafe_base64(): void
    {
        $uri = Shadowrocket::buildVmess('uuid-1234', $this->server(Server::TYPE_VMESS, ['network' => 'tcp']));
        $this->assertMatchesRegularExpression('#^vmess://[A-Za-z0-9\-_]+#', $uri);
        $this->assertStringNotContainsString('=', strtok($uri, '?'));
    }

    public function test_sr_ss_plugin_opts_keep_separators(): void
    {
        $uri = Shadowrocket::buildShadowsocks('pw', $this->server(Server::TYPE_SHADOWSOCKS, [
            'cipher' => 'aes-256-gcm', 'plugin' => 'obfs',
            'plugin_opts' => 'obfs=tls;obfs-host=cdn.example.test',
        ]));
        $this->assertStringContainsString('plugin=obfs-local;obfs=tls;obfs-host=cdn.example.test', $uri);
    }

    public function test_sr_trojan_ws_plugin_values_cannot_inject(): void
    {
        $uri = Shadowrocket::buildTrojan('pw', $this->server(Server::TYPE_TROJAN, [
            'tls' => 1, 'network' => 'ws',
            'network_settings' => ['headers' => ['Host' => 'evil;injected=1'], 'path' => '/p;x=1'],
        ]));
        $this->assertStringNotContainsString('evil%3Binjected', $uri);
        $this->assertStringContainsString('obfs-host%3Devilinjected%3D1', $uri);
    }

    public function test_sr_tuic_string_version4_uses_token(): void
    {
        $uri = Shadowrocket::buildTuic('secret', $this->server(Server::TYPE_TUIC, ['version' => '4']));
        $this->assertStringContainsString('token=secret', $uri);
        $this->assertStringNotContainsString('uuid=secret', $uri);
    }

    public function test_sr_socks_uses_urlsafe_b64_and_no_method_param(): void
    {
        $uri = Shadowrocket::buildSocks('pw', $this->server(Server::TYPE_SOCKS, []));
        $this->assertStringNotContainsString('method=auto', $uri);
        $this->assertMatchesRegularExpression('#^socks://[A-Za-z0-9\-_]+#', $uri);
    }

    public function test_sr_vless_flow_none_does_not_force_tls(): void
    {
        $uri = Shadowrocket::buildVless('uuid', $this->server(Server::TYPE_VLESS, ['flow' => 'none', 'tls' => 0, 'network' => 'tcp']));
        $this->assertStringNotContainsString('tls=1', $uri);
        $this->assertStringContainsString('xtls=0', $uri);
    }

    public function test_sr_vless_vision_flow_sets_tls(): void
    {
        $uri = Shadowrocket::buildVless('uuid', $this->server(Server::TYPE_VLESS, ['flow' => 'xtls-rprx-vision', 'tls' => 0, 'network' => 'tcp']));
        $this->assertStringContainsString('tls=1', $uri);
        $this->assertStringContainsString('xtls=2', $uri);
    }

    // ---- Shadowsocks SIP008 ----

    public function test_ss_sip008_includes_plugin(): void
    {
        $cfg = Shadowsocks::SIP008($this->server(Server::TYPE_SHADOWSOCKS, [
            'cipher' => '2022-blake3-aes-256-gcm', 'plugin' => 'obfs-local', 'plugin_opts' => 'obfs=tls',
        ], ['password' => 'pw']), []);
        $this->assertSame('obfs-local', $cfg['plugin']);
        $this->assertSame('obfs=tls', $cfg['plugin_opts']);
        $this->assertSame('2022-blake3-aes-256-gcm', $cfg['method']);
    }

    // ---- SingBox ----

    public function test_singbox_vmess_without_tls_key_does_not_warn(): void
    {
        $obj = $this->singBox();
        $out = $this->callProtected($obj, 'buildVmess', ['uuid-1', $this->server(Server::TYPE_VMESS, ['network' => 'tcp'])]);
        $this->assertSame('vmess', $out['type']);
        $this->assertArrayNotHasKey('tls', $out);
    }

    public function test_singbox_hysteria_string_version2(): void
    {
        $obj = $this->singBox();
        $out = $this->callProtected($obj, 'buildHysteria', ['pw', $this->server(Server::TYPE_HYSTERIA, ['version' => '2'])]);
        $this->assertSame('hysteria2', $out['type']);
        $this->assertSame('pw', $out['password']);
    }

    public function test_singbox_tuic_string_version4_uses_token(): void
    {
        $obj = $this->singBox();
        $out = $this->callProtected($obj, 'buildTuic', ['pw', $this->server(Server::TYPE_TUIC, ['version' => '4'])]);
        $this->assertSame('pw', $out['token']);
        $this->assertArrayNotHasKey('uuid', $out);
    }

    public function test_singbox_vless_h2_network_not_dropped_and_node_password_respected(): void
    {
        $obj = $this->singBox();
        $this->setProp($obj, 'config', ['outbounds' => []]);
        $this->setProp($obj, 'user', ['uuid' => 'user-uuid']);
        $this->setProp($obj, 'servers', [$this->server(Server::TYPE_VLESS, ['network' => 'h2', 'network_settings' => ['host' => ['h.example.test'], 'path' => '/h2']], ['password' => 'node-pw'])]);
        $outbounds = $this->callProtected($obj, 'buildOutbounds', []);
        $vless = array_values(array_filter($outbounds, fn($o) => ($o['type'] ?? null) === 'vless'));
        $this->assertCount(1, $vless);
        $this->assertSame('node-pw', $vless[0]['uuid']);
        $this->assertSame('http', $vless[0]['transport']['type']);
    }

    public function test_singbox_matches_pattern_rejects_redos(): void
    {
        $obj = $this->singBox();
        $this->assertFalse($this->callProtected($obj, 'matchesPattern', ['(a+)+$', 'aaaaaaaaaaaa']));
        $this->assertTrue($this->callProtected($obj, 'matchesPattern', ['HK|香港', 'HK-01']));
    }

    public function test_singbox_non_singbox_client_not_assumed_latest_core(): void
    {
        $obj = $this->singBox();
        $this->setProp($obj, 'userAgent', 'HiddifyNext/2.0');
        $this->setProp($obj, 'clientName', 'hiddify');
        $this->setProp($obj, 'clientVersion', '2.0.0');
        $this->assertSame('1.11.0', $this->callProtected($obj, 'getSingBoxCoreVersion', []));
    }

    public function test_singbox_build_outbounds_tolerates_missing_outbounds_key(): void
    {
        $obj = $this->singBox();
        $this->setProp($obj, 'config', []);
        $this->setProp($obj, 'user', ['uuid' => 'user-uuid']);
        $this->setProp($obj, 'servers', []);
        $this->assertSame([], $this->callProtected($obj, 'buildOutbounds', []));
    }

    // ---- Stash ----

    public function test_stash_ss_obfs_missing_keys_no_warning(): void
    {
        $out = Stash::buildShadowsocks('pw', $this->server(Server::TYPE_SHADOWSOCKS, [
            'cipher' => 'aes-256-gcm', 'plugin' => 'obfs', 'plugin_opts' => 'obfs=tls',
        ]));
        $this->assertSame(['mode' => 'tls'], $out['plugin-opts']);
    }

    public function test_stash_hysteria_unknown_version_has_type(): void
    {
        $out = Stash::buildHysteria('pw', $this->server(Server::TYPE_HYSTERIA, ['version' => '9']));
        $this->assertSame('hysteria2', $out['type']);
        $out1 = Stash::buildHysteria('pw', $this->server(Server::TYPE_HYSTERIA, ['version' => '1']));
        $this->assertSame('hysteria', $out1['type']);
    }

    public function test_stash_tuic_string_version4_uses_token(): void
    {
        $out = Stash::buildTuic('pw', $this->server(Server::TYPE_TUIC, ['version' => '4']));
        $this->assertSame('pw', $out['token']);
        $this->assertArrayNotHasKey('uuid', $out);
    }

    public function test_stash_regex_helpers_reject_bad_and_evil_patterns(): void
    {
        $ref = new \ReflectionClass(Stash::class);
        $stash = $ref->newInstanceWithoutConstructor();
        $isRegex = new \ReflectionMethod(Stash::class, 'isRegex');
        $isRegex->setAccessible(true);
        $isMatch = new \ReflectionMethod(Stash::class, 'isMatch');
        $isMatch->setAccessible(true);
        $this->assertFalse($isRegex->invoke($stash, '/(a+)+$/'));
        $this->assertFalse($isRegex->invoke($stash, '/[invalid/'));
        $this->assertTrue((bool) $isMatch->invoke($stash, '/^HK/', 'HK-01'));
    }
}

<?php

namespace Tests\Unit\Protocols;

use App\Models\Server;
use App\Protocols\Surfboard;
use App\Protocols\Surge;
use PHPUnit\Framework\TestCase;

class R2P3010F03FixTest extends TestCase
{
    private function ssServer(?string $plugin, ?string $pluginOpts, array $overrides = []): array
    {
        $settings = ['cipher' => 'aes-256-gcm'];
        if ($plugin !== null) {
            $settings['plugin'] = $plugin;
        }
        if ($pluginOpts !== null) {
            $settings['plugin_opts'] = $pluginOpts;
        }
        return array_merge([
            'name' => 'Node', 'host' => 'node.example.test', 'port' => 8388,
            'type' => Server::TYPE_SHADOWSOCKS,
            'protocol_settings' => $settings,
        ], $overrides);
    }

    // F-F-03-08 / F-F-03-23: an SS plugin the client cannot express
    // (anything but the built-in obfs) must not be silently dropped
    // from the emitted line - the node is omitted instead. The obfs
    // branch (including the obfs-local alias) keeps working.
    public function test_surfboard_ss_with_v2ray_plugin_is_omitted(): void
    {
        $this->assertSame('', Surfboard::buildShadowsocks('pw', $this->ssServer('v2ray-plugin', 'mode=websocket;host=cdn.example.test;path=/ws')));
    }

    public function test_surge_ss_with_v2ray_plugin_is_omitted(): void
    {
        $this->assertSame('', Surge::buildShadowsocks('pw', $this->ssServer('v2ray-plugin', 'mode=websocket;host=cdn.example.test;path=/ws')));
    }

    public function test_surfboard_ss_with_obfs_plugin_still_emits_obfs_fields(): void
    {
        $out = Surfboard::buildShadowsocks('pw', $this->ssServer('obfs', 'obfs=http;obfs-host=cdn.example.test;path=/p'));
        $this->assertStringContainsString('obfs=http', $out);
        $this->assertStringContainsString('obfs-host=cdn.example.test', $out);
        $this->assertStringContainsString('obfs-uri=/p', $out);
    }

    public function test_surge_ss_with_obfs_local_alias_still_emits_obfs_fields(): void
    {
        $out = Surge::buildShadowsocks('pw', $this->ssServer('obfs-local', 'obfs=tls;obfs-host=cdn.example.test'));
        $this->assertStringContainsString('obfs=tls', $out);
        $this->assertStringContainsString('obfs-host=cdn.example.test', $out);
    }

    public function test_ss_without_plugin_is_unchanged(): void
    {
        $out = Surfboard::buildShadowsocks('pw', $this->ssServer(null, null));
        $this->assertStringContainsString('Node=ss,node.example.test,8388', $out);
    }

    // F-F-03-18 / F-F-03-48: IPv6 literal hosts are bracket-wrapped in
    // every builder of both files, like the rest of the codebase
    // (Helper::wrapIPv6).
    public function test_ipv6_host_is_wrapped_in_all_builders(): void
    {
        $v6 = ['host' => '2001:db8::1'];
        $ss = $this->ssServer(null, null, $v6);
        $this->assertStringContainsString('[2001:db8::1]', Surfboard::buildShadowsocks('pw', $ss));
        $this->assertStringContainsString('[2001:db8::1]', Surge::buildShadowsocks('pw', $ss));

        $trojan = [
            'name' => 'Node', 'host' => '2001:db8::1', 'port' => 443,
            'type' => Server::TYPE_TROJAN,
            'protocol_settings' => ['tls' => 1, 'tls_settings' => ['server_name' => 'sni.example.test']],
        ];
        $this->assertStringContainsString('[2001:db8::1]', Surfboard::buildTrojan('pw', $trojan));
        $this->assertStringContainsString('[2001:db8::1]', Surge::buildTrojan('pw', $trojan));

        $anyTls = [
            'name' => 'Node', 'host' => '2001:db8::1', 'port' => 443,
            'type' => Server::TYPE_ANYTLS,
            'protocol_settings' => ['tls' => ['server_name' => 'sni.example.test']],
        ];
        $this->assertStringContainsString('[2001:db8::1]', Surfboard::buildAnyTLS('pw', $anyTls));
        $this->assertStringContainsString('[2001:db8::1]', Surge::buildAnyTLS('pw', $anyTls));

        $hysteria = [
            'name' => 'Node', 'host' => '2001:db8::1', 'port' => 443,
            'type' => Server::TYPE_HYSTERIA,
            'protocol_settings' => ['version' => 2, 'tls' => ['server_name' => 'sni.example.test']],
        ];
        $this->assertStringContainsString('[2001:db8::1]', Surge::buildHysteria('pw', $hysteria));

        $socks = [
            'name' => 'Node', 'host' => '2001:db8::1', 'port' => 1080,
            'type' => Server::TYPE_SOCKS, 'protocol_settings' => [],
        ];
        $this->assertStringContainsString('[2001:db8::1]', Surge::buildSocks('pw', $socks));
        $this->assertStringContainsString('[2001:db8::1]', Surge::buildHttp('pw', $socks));
    }

    public function test_domain_host_is_not_wrapped(): void
    {
        $out = Surge::buildSocks('pw', [
            'name' => 'Node', 'host' => 'node.example.test', 'port' => 1080,
            'type' => Server::TYPE_SOCKS, 'protocol_settings' => [],
        ]);
        $this->assertStringContainsString('node.example.test', $out);
        $this->assertStringNotContainsString('[node.example.test]', $out);
    }

    // F-F-03-17 / F-F-03-49: the positional segment filter must only
    // drop the intentional empty placeholders, never a '0' segment
    // (a bare array_filter() callback-less call drops both).
    public function test_zero_port_segment_survives_filtering(): void
    {
        $trojan = [
            'name' => 'Node', 'host' => 'node.example.test', 'port' => 0,
            'type' => Server::TYPE_TROJAN,
            'protocol_settings' => ['tls' => 1, 'tls_settings' => []],
        ];
        $segments = explode(',', trim(Surfboard::buildTrojan('pw', $trojan)));
        $this->assertSame('0', $segments[2]);

        $anyTls = [
            'name' => 'Node', 'host' => 'node.example.test', 'port' => 0,
            'type' => Server::TYPE_ANYTLS, 'protocol_settings' => [],
        ];
        $segments = explode(',', trim(Surge::buildAnyTLS('pw', $anyTls)));
        $this->assertSame('0', $segments[2]);
    }

    public function test_empty_sni_placeholder_is_still_dropped(): void
    {
        $trojan = [
            'name' => 'Node', 'host' => 'node.example.test', 'port' => 443,
            'type' => Server::TYPE_TROJAN,
            'protocol_settings' => ['tls' => 1, 'tls_settings' => []],
        ];
        $out = Surfboard::buildTrojan('pw', $trojan);
        $this->assertStringNotContainsString(',,', $out);
        $this->assertStringNotContainsString('sni=', $out);
    }

    // F-F-03-42 (partial): Surge AnyTLS gains tfo=true (a Surge common
    // policy parameter, matching Surfboard). No udp-relay is emitted:
    // Surge's AnyTLS policy has no such parameter (UDP relay is
    // always supported), so that half of the finding does not apply.
    public function test_surge_anytls_emits_tfo_and_no_udp_relay(): void
    {
        $out = Surge::buildAnyTLS('pw', [
            'name' => 'Node', 'host' => 'node.example.test', 'port' => 443,
            'type' => Server::TYPE_ANYTLS, 'protocol_settings' => [],
        ]);
        $this->assertStringContainsString('tfo=true', $out);
        $this->assertStringNotContainsString('udp-relay', $out);
    }

    // F-F-03-34 is falsified: omitting obfs-enabled Hysteria nodes
    // from Surge output is a deliberate, test-pinned behaviour
    // (AuditTailFixesTest::test_surge_omits_salamander_regardless_of_
    // version_metadata and ::test_hysteria_obfuscation_includes_type_
    // and_password_when_supported). This guard keeps the pin visible
    // from this batch's side as well.
    public function test_surge_hysteria_with_obfs_open_is_omitted_by_design(): void
    {
        $server = [
            'name' => 'Node', 'host' => 'node.example.test', 'port' => 443,
            'type' => Server::TYPE_HYSTERIA,
            'protocol_settings' => [
                'version' => 2,
                'tls' => ['server_name' => 'sni.example.test'],
                'obfs' => ['open' => true, 'type' => 'salamander', 'password' => 'obfs-test'],
            ],
        ];
        $this->assertSame('', Surge::buildHysteria('pw', $server));
    }

    // F-F-03-12 / F-F-03-44: cipher whitelists compare strictly.
    // F-F-03-19 / F-F-03-52: the upstream-lineage Chinese comment is
    // gone. F-F-03-50: the commented-out tfo line in buildHysteria is
    // gone. F-F-03-51: the internal fix/batch identifiers are gone
    // from the Surge comment block. F-F-03-53: the 2398 build-number
    // gate carries an explanatory comment.
    public function test_source_level_residue_and_strictness(): void
    {
        $surfboard = file_get_contents(__DIR__ . '/../../../app/Protocols/Surfboard.php');
        $surge = file_get_contents(__DIR__ . '/../../../app/Protocols/Surge.php');

        $this->assertStringContainsString("'2022-blake3-chacha20-poly1305'\n                ], true)", $surfboard);
        $this->assertStringContainsString("'2022-blake3-aes-256-gcm'\n                ], true)", $surge);

        $this->assertStringNotContainsString('解析插件选项', $surfboard);
        $this->assertStringNotContainsString('解析插件选项', $surge);

        $this->assertStringNotContainsString("// 'tfo=true',", $surge);
        $this->assertStringNotContainsString('FIX-P11', $surge);
        $this->assertStringNotContainsString('F-F-03', $surge);
        $this->assertStringContainsString('build that introduced Hysteria 2 support', $surge);
    }
}

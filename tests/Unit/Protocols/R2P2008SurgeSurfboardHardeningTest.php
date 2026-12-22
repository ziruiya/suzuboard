<?php

namespace Tests\Unit\Protocols;

use App\Protocols\Surfboard;
use App\Protocols\Surge;
use PHPUnit\Framework\TestCase;

/**
 * R2-P2-008 regression coverage (F-F-03-02..07, 21, 22, 24, 25, 27, 29,
 * 31, 32, 35, 37, 38, 40): Surge/Surfboard proxy lines are
 * comma-separated and CRLF-terminated, so every server-controlled field
 * must be stripped of ',' / CR / LF before it is spliced into a line; missing
 * optional settings keys must not raise undefined-key warnings; and the
 * positional socks/http credential fields must survive a bare '0'.
 */
class R2P2008SurgeSurfboardHardeningTest extends TestCase
{
    private function server(array $protocolSettings, array $overrides = []): array
    {
        return array_merge([
            'name' => 'Node',
            'host' => 'node.example.test',
            'port' => 443,
            'protocol_settings' => $protocolSettings,
        ], $overrides);
    }

    /** A generated line must stay one physical line with the same field count as the clean equivalent. */
    private function assertLineShape(string $clean, string $dirty): void
    {
        $this->assertStringEndsWith("\r\n", $dirty);
        $this->assertSame(1, substr_count($dirty, "\n"), 'injected newline survived');
        $this->assertSame(substr_count($clean, ','), substr_count($dirty, ','), 'injected comma survived');
    }

    // ---- Surfboard ----

    public function test_surfboard_shadowsocks_strips_injection(): void
    {
        $settings = ['cipher' => 'aes-256-gcm'];
        $clean = Surfboard::buildShadowsocks('test-password', $this->server($settings));
        $dirty = Surfboard::buildShadowsocks("p,w\r\nINJECT=ss,evil,1", $this->server($settings, [
            'name' => "No,de\r\nINJECT",
            'host' => 'ho,st',
        ]));
        $this->assertLineShape($clean, $dirty);
        $this->assertStringNotContainsString("\r\nINJECT", $dirty);
    }

    public function test_surfboard_shadowsocks_obfs_without_obfs_key_is_tolerated(): void
    {
        $line = Surfboard::buildShadowsocks('pw', $this->server([
            'cipher' => 'aes-256-gcm',
            'plugin' => 'obfs',
            'plugin_opts' => 'obfs-host=cdn.example.test;path=/ws',
        ]));
        $this->assertStringContainsString('obfs-host=cdn.example.test', $line);
        $this->assertStringContainsString('obfs-uri=/ws', $line);
        $this->assertDoesNotMatchRegularExpression('/(?<![a-z-])obfs=/', $line);
    }

    public function test_surfboard_vmess_strips_injection(): void
    {
        $settings = [
            'tls' => 1,
            'network' => 'ws',
            'tls_settings' => ['server_name' => 'sni.example.test'],
            'network_settings' => ['path' => '/ws', 'headers' => ['Host' => 'cdn.example.test']],
        ];
        $clean = Surfboard::buildVmess('uuid-1', $this->server($settings));
        $dirtySettings = $settings;
        $dirtySettings['tls_settings']['server_name'] = "s,ni\r\nINJECT";
        $dirtySettings['network_settings']['path'] = '/w,s';
        $dirtySettings['network_settings']['headers']['Host'] = "cd,n\r\nINJECT";
        $dirty = Surfboard::buildVmess('uuid-1', $this->server($dirtySettings, ['name' => 'No,de']));
        $this->assertLineShape($clean, $dirty);
    }

    public function test_surfboard_trojan_strips_injection(): void
    {
        $settings = ['tls' => 1, 'network' => 'tcp', 'tls_settings' => ['server_name' => 'sni.example.test']];
        $clean = Surfboard::buildTrojan('test-password', $this->server($settings));
        $dirtySettings = $settings;
        $dirtySettings['tls_settings']['server_name'] = "s,ni\r\nINJECT";
        $dirty = Surfboard::buildTrojan("p,w\r\nINJECT", $this->server($dirtySettings, ['name' => 'No,de']));
        $this->assertLineShape($clean, $dirty);
    }

    public function test_surfboard_anytls_strips_injection(): void
    {
        $settings = ['tls' => ['server_name' => 'sni.example.test']];
        $clean = Surfboard::buildAnyTLS('test-password', $this->server($settings));
        $dirtySettings = $settings;
        $dirtySettings['tls']['server_name'] = "s,ni\r\nINJECT";
        $dirty = Surfboard::buildAnyTLS("p,w\r\nINJECT", $this->server($dirtySettings, ['name' => 'No,de']));
        $this->assertLineShape($clean, $dirty);
    }

    // ---- Surge ----

    public function test_surge_shadowsocks_strips_injection(): void
    {
        $settings = ['cipher' => 'aes-256-gcm'];
        $clean = Surge::buildShadowsocks('test-password', $this->server($settings));
        $dirty = Surge::buildShadowsocks("p,w\r\nINJECT = ss,evil,1", $this->server($settings, [
            'name' => "No,de\r\nINJECT",
            'host' => 'ho,st',
        ]));
        $this->assertLineShape($clean, $dirty);
    }

    public function test_surge_shadowsocks_obfs_without_obfs_key_is_tolerated(): void
    {
        $line = Surge::buildShadowsocks('pw', $this->server([
            'cipher' => 'aes-256-gcm',
            'plugin' => 'obfs',
            'plugin_opts' => 'obfs-host=cdn.example.test;path=/ws',
        ]));
        $this->assertStringContainsString('obfs-host=cdn.example.test', $line);
        $this->assertDoesNotMatchRegularExpression('/(?<![a-z-])obfs=/', $line);
    }

    public function test_surge_vmess_strips_injection(): void
    {
        $settings = [
            'tls' => 1,
            'network' => 'ws',
            'tls_settings' => ['server_name' => 'sni.example.test'],
            'network_settings' => ['path' => '/ws', 'headers' => ['Host' => 'cdn.example.test']],
        ];
        $clean = Surge::buildVmess('uuid-1', $this->server($settings));
        $dirtySettings = $settings;
        $dirtySettings['tls_settings']['server_name'] = "s,ni\r\nINJECT";
        $dirtySettings['network_settings']['path'] = '/w,s';
        $dirtySettings['network_settings']['headers']['Host'] = "cd,n\r\nINJECT";
        $dirty = Surge::buildVmess('uuid-1', $this->server($dirtySettings, ['name' => 'No,de']));
        $this->assertLineShape($clean, $dirty);
    }

    public function test_surge_trojan_strips_injection(): void
    {
        $settings = ['tls' => 1, 'network' => 'tcp', 'tls_settings' => ['server_name' => 'sni.example.test']];
        $clean = Surge::buildTrojan('test-password', $this->server($settings));
        $dirtySettings = $settings;
        $dirtySettings['tls_settings']['server_name'] = "s,ni\r\nINJECT";
        $dirty = Surge::buildTrojan("p,w\r\nINJECT", $this->server($dirtySettings, ['name' => 'No,de']));
        $this->assertLineShape($clean, $dirty);
    }

    public function test_surge_anytls_strips_injection(): void
    {
        $settings = ['tls' => ['server_name' => 'sni.example.test']];
        $clean = Surge::buildAnyTLS('test-password', $this->server($settings));
        $dirtySettings = $settings;
        $dirtySettings['tls']['server_name'] = "s,ni\r\nINJECT";
        $dirty = Surge::buildAnyTLS("p,w\r\nINJECT", $this->server($dirtySettings, ['name' => 'No,de']));
        $this->assertLineShape($clean, $dirty);
    }

    public function test_surge_hysteria_strips_injection(): void
    {
        $settings = [
            'version' => 2,
            'tls' => ['server_name' => 'sni.example.test'],
            'bandwidth' => ['up' => 100, 'down' => 200],
        ];
        $clean = Surge::buildHysteria('test-password', $this->server($settings));
        $dirtySettings = $settings;
        $dirtySettings['tls']['server_name'] = "s,ni\r\nINJECT";
        $dirtySettings['bandwidth']['up'] = "100,evil\r\nINJECT";
        $dirty = Surge::buildHysteria("p,w\r\nINJECT", $this->server($dirtySettings, ['name' => 'No,de']));
        $this->assertLineShape($clean, $dirty);
    }

    public function test_surge_hysteria_tolerates_missing_settings_keys(): void
    {
        // Only the version gate present: no tls / bandwidth keys at all.
        $line = Surge::buildHysteria('pw', $this->server(['version' => 2]));
        $this->assertStringContainsString('hysteria2', $line);
        // No version -> not a hysteria2 node Surge can use.
        $this->assertSame('', Surge::buildHysteria('pw', $this->server([])));
        // protocol_settings key missing entirely.
        $server = $this->server([]);
        unset($server['protocol_settings']);
        $this->assertSame('', Surge::buildHysteria('pw', $server));
    }

    public function test_surge_socks_keeps_zero_credentials_positionally(): void
    {
        $line = Surge::buildSocks('0', $this->server([]));
        $fields = explode(',', rtrim($line, "\r\n"));
        $this->assertSame(['Node = socks5', 'node.example.test', '443', '0', '0', 'udp-relay=true'], $fields);
    }

    public function test_surge_socks_strips_injection(): void
    {
        $clean = Surge::buildSocks('test-password', $this->server([]));
        $dirty = Surge::buildSocks("p,w\r\nINJECT", $this->server([], ['name' => 'No,de', 'host' => 'ho,st']));
        $this->assertLineShape($clean, $dirty);
    }

    public function test_surge_http_keeps_zero_credentials_positionally(): void
    {
        $line = Surge::buildHttp('0', $this->server([]));
        $fields = explode(',', rtrim($line, "\r\n"));
        $this->assertSame(['Node = http', 'node.example.test', '443', '0', '0'], $fields);
    }

    public function test_surge_http_strips_injection(): void
    {
        $clean = Surge::buildHttp('test-password', $this->server([]));
        $dirty = Surge::buildHttp("p,w\r\nINJECT", $this->server([], ['name' => 'No,de', 'host' => 'ho,st']));
        $this->assertLineShape($clean, $dirty);
    }
}

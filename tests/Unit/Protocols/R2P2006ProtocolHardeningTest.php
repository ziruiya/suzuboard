<?php

namespace Tests\Unit\Protocols;

use App\Protocols\Clash;
use App\Protocols\ClashMeta;
use App\Protocols\General;
use App\Protocols\Loon;
use Tests\TestCase;

/**
 * R2-P2-006 regression coverage (F-F-01-01/02/05/06/11/13/15/16/17/18):
 * subscription protocol builders must survive malformed templates and
 * node settings, and must not let attacker-shaped values (Host header,
 * node names, passwords) inject extra fields into generated configs.
 */
class R2P2006ProtocolHardeningTest extends TestCase
{
    private function user(): array
    {
        return ['u' => 0, 'd' => 0, 'transfer_enable' => 0, 'expired_at' => null];
    }

    private function server(array $protocolSettings, array $overrides = []): array
    {
        return array_merge([
            'name' => 'node-1',
            'host' => 'node.example.test',
            'port' => 443,
            'protocol_settings' => $protocolSettings,
        ], $overrides);
    }

    // ---- F-F-01-02 / F-F-01-06: Host header injection into rules ----

    public function test_clash_build_rules_rejects_injected_host(): void
    {
        foreach ([Clash::class, ClashMeta::class] as $cls) {
            $protocol = new $cls($this->user(), []);
            foreach (['evil.example.test,PROXY', "evil.example.test\r\nINJECT,PROXY", 'exa mple.test', 'under_score.test'] as $host) {
                request()->headers->set('Host', $host);
                $config = $protocol->buildRules(['rules' => ['MATCH,DIRECT']]);
                $this->assertSame(['MATCH,DIRECT'], $config['rules'], "$cls must not add a rule for Host: $host");
            }
        }
    }

    public function test_clash_build_rules_accepts_plain_host_and_strips_port(): void
    {
        foreach ([Clash::class, ClashMeta::class] as $cls) {
            $protocol = new $cls($this->user(), []);
            request()->headers->set('Host', 'Sub.Example.Test:8443');
            $config = $protocol->buildRules(['rules' => ['MATCH,DIRECT']]);
            $this->assertSame(['DOMAIN,sub.example.test,DIRECT', 'MATCH,DIRECT'], $config['rules'], $cls);
        }
    }

    // ---- F-F-01-01 / F-F-01-05: buildRules with missing rules key ----

    public function test_clash_build_rules_tolerates_missing_rules_key(): void
    {
        foreach ([Clash::class, ClashMeta::class] as $cls) {
            $protocol = new $cls($this->user(), []);
            request()->headers->set('Host', 'subscription.example.test');
            $config = $protocol->buildRules([]);
            $this->assertSame(['DOMAIN,subscription.example.test,DIRECT'], $config['rules'], $cls);
            $config = $protocol->buildRules(['rules' => null]);
            $this->assertSame(['DOMAIN,subscription.example.test,DIRECT'], $config['rules'], $cls);
        }
    }

    // ---- F-F-01-11: General vmess header values as string / empty ----

    public function test_general_vmess_accepts_string_header_values(): void
    {
        $server = $this->server([
            'network' => 'tcp',
            'network_settings' => ['header' => ['type' => 'http', 'request' => [
                'path' => '/single-path',
                'headers' => ['Host' => 'single.example.test'],
            ]]],
        ]);
        $decoded = $this->decodeVmess(General::buildVmess('uuid-1', $server));
        $this->assertSame('/single-path', $decoded['path']);
        $this->assertSame('single.example.test', $decoded['host']);
    }

    public function test_general_vmess_accepts_empty_header_arrays(): void
    {
        $server = $this->server([
            'network' => 'tcp',
            'network_settings' => ['header' => ['type' => 'http', 'request' => [
                'path' => [],
                'headers' => ['Host' => []],
            ]]],
        ]);
        $decoded = $this->decodeVmess(General::buildVmess('uuid-1', $server));
        $this->assertSame('/', $decoded['path']);
        $this->assertNull($decoded['host']);
    }

    private function decodeVmess(string $uri): array
    {
        $this->assertStringStartsWith('vmess://', $uri);
        return json_decode(base64_decode(substr(trim($uri), strlen('vmess://'))), true);
    }

    // ---- F-F-01-13: socks/http credentials are URL-safe base64 ----

    public function test_general_socks_and_http_credentials_cannot_break_authority(): void
    {
        // Password chosen so "{$pw}:{$pw}" base64 contains '+' and '/'.
        $password = "\xfb\xff\xfe";
        foreach (['buildSocks', 'buildHttp'] as $method) {
            $uri = General::$method($password, $this->server([]));
            $authority = strstr(strstr($uri, '://'), '@', true);
            $credentials = substr(strstr($uri, '://'), 3);
            $credentials = strstr($credentials, '@', true);
            $this->assertStringNotContainsString('/', $credentials, $method);
            $this->assertStringNotContainsString('+', $credentials, $method);
            $this->assertStringNotContainsString('=', $credentials, $method);
            $this->assertNotFalse($authority, $method);
            // Round-trips back to the original credential pair.
            $padded = strtr($credentials, '-_', '+/') . str_repeat('=', (4 - strlen($credentials) % 4) % 4);
            $this->assertSame("{$password}:{$password}", base64_decode($padded, true), $method);
        }
    }

    // ---- F-F-01-15: Loon field injection ----

    public function test_loon_fields_cannot_inject_commas_or_lines(): void
    {
        $evilName = "evil,name\r\nForged=trojan,attacker.example.test,443,pw";
        $lines = [
            Loon::buildShadowsocks('pw,1', $this->server(['cipher' => 'aes-256-gcm'], ['name' => $evilName, 'host' => "ho,st\r\nx"])),
            Loon::buildVmess('uuid,1', $this->server([], ['name' => $evilName])),
            Loon::buildTrojan("pw\r\n2", $this->server([], ['name' => $evilName])),
            Loon::buildVless('pw,3', $this->server([], ['name' => $evilName])),
            Loon::buildAnyTLS('pw,4', $this->server([], ['name' => $evilName])),
            Loon::buildHysteria('pw,5', $this->server(['version' => 2, 'tls' => ['server_name' => "sni,evil\r\nx"]], ['name' => $evilName]), $this->user()),
        ];
        // Expected structural comma counts (fields - 1) per builder: the
        // evil values must not add a single extra field or line.
        $expectedCommas = [6, 7, 4, 7, 4, 5];
        foreach ($lines as $i => $line) {
            $this->assertSame(1, substr_count($line, "\r\n"), $line);
            $body = rtrim($line, "\r\n");
            $this->assertStringNotContainsString("\n", $body);
            $this->assertStringNotContainsString("\r", $body);
            $this->assertSame($expectedCommas[$i], substr_count($body, ','), $line);
        }
    }

    // ---- F-F-01-16: Loon shadowsocks obfs without obfs key ----

    public function test_loon_shadowsocks_plugin_opts_without_obfs_key(): void
    {
        $server = $this->server([
            'cipher' => 'aes-256-gcm',
            'plugin' => 'obfs',
            'plugin_opts' => 'obfs-host=cdn.example.test;path=/obfs',
        ]);
        $line = Loon::buildShadowsocks('pw', $server);
        $this->assertStringContainsString('obfs-host=cdn.example.test', $line);
        $this->assertStringContainsString('obfs-uri=/obfs', $line);
        $this->assertStringNotContainsString('obfs-name=', $line);
    }

    // ---- F-F-01-17: Loon vmess header values as string / empty ----

    public function test_loon_vmess_accepts_string_and_empty_header_values(): void
    {
        $base = ['network' => 'tcp', 'network_settings' => ['header' => ['type' => 'http', 'request' => [
            'path' => '/one-path',
            'headers' => ['Host' => 'one.example.test'],
        ]]]];
        $line = Loon::buildVmess('uuid', $this->server($base));
        $this->assertStringContainsString('path=/one-path', $line);
        $this->assertStringContainsString('host=one.example.test', $line);

        $base['network_settings']['header']['request'] = ['path' => [], 'headers' => ['Host' => []]];
        $line = Loon::buildVmess('uuid', $this->server($base));
        $this->assertStringNotContainsString('path=', $line);
        $this->assertStringNotContainsString('host=', $line);
    }

    // ---- F-F-01-18: Loon hysteria missing keys / wrong version ----

    public function test_loon_hysteria_missing_keys_returns_empty_string(): void
    {
        $this->assertSame('', Loon::buildHysteria('pw', $this->server([]), $this->user()));
        $this->assertSame('', Loon::buildHysteria('pw', $this->server(['version' => 1]), $this->user()));
        // version 2 but no tls key at all: must not warn, sni falls back to (null)
        $line = Loon::buildHysteria('pw', $this->server(['version' => 2]), $this->user());
        $this->assertStringContainsString('(null)', $line);
        // string version "2" behaves like int 2
        $line = Loon::buildHysteria('pw', $this->server(['version' => '2', 'tls' => ['server_name' => 'sni.example.test']]), $this->user());
        $this->assertStringContainsString('sni=sni.example.test', $line);
    }
}

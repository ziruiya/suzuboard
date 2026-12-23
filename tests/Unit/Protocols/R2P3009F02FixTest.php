<?php

namespace Tests\Unit\Protocols;

use App\Models\Server;
use App\Protocols\QuantumultX;
use App\Protocols\Shadowrocket;
use App\Protocols\SingBox;
use App\Protocols\Stash;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class R2P3009F02FixTest extends TestCase
{
    // F-F-02-04: QX AnyTLS must always emit tls-verification explicitly.
    public function test_qx_anytls_allow_insecure_true_emits_tls_verification_false(): void
    {
        $out = QuantumultX::buildAnyTLS('pw', $this->anyTlsServer(true));
        $this->assertStringContainsString('tls-verification=false', $out);
    }

    public function test_qx_anytls_allow_insecure_false_emits_tls_verification_true(): void
    {
        $out = QuantumultX::buildAnyTLS('pw', $this->anyTlsServer(false));
        $this->assertStringContainsString('tls-verification=true', $out);
        $missing = QuantumultX::buildAnyTLS('pw', $this->anyTlsServer(null));
        $this->assertStringContainsString('tls-verification=true', $missing);
    }

    private function anyTlsServer(?bool $allowInsecure): array
    {
        $tls = ['server_name' => 'sni.example.test'];
        if ($allowInsecure !== null) {
            $tls['allow_insecure'] = $allowInsecure;
        }
        return [
            'name' => 'Node', 'host' => 'node.example.test', 'port' => 443,
            'type' => Server::TYPE_ANYTLS,
            'protocol_settings' => ['tls' => $tls],
        ];
    }

    // F-F-02-09: Shadowrocket tcp-http without a configured Host must not
    // fabricate www.example.com as obfsParam; a configured Host is kept.
    public function test_shadowrocket_vmess_tcp_http_without_host_omits_obfs_param(): void
    {
        $query = $this->shadowrocketQuery(Shadowrocket::buildVmess('uuid-1', $this->tcpHttpServer(Server::TYPE_VMESS, null)));
        $this->assertArrayNotHasKey('obfsParam', $query);
    }

    public function test_shadowrocket_vmess_tcp_http_with_host_keeps_obfs_param(): void
    {
        $query = $this->shadowrocketQuery(Shadowrocket::buildVmess('uuid-1', $this->tcpHttpServer(Server::TYPE_VMESS, ['cdn.example.test'])));
        $this->assertSame('cdn.example.test', $query['obfsParam'] ?? null);
    }

    public function test_shadowrocket_vless_tcp_http_without_host_omits_obfs_param(): void
    {
        $query = $this->shadowrocketQuery(Shadowrocket::buildVless('uuid-1', $this->tcpHttpServer(Server::TYPE_VLESS, null)));
        $this->assertArrayNotHasKey('obfsParam', $query);
    }

    public function test_shadowrocket_vless_tcp_http_with_host_keeps_obfs_param(): void
    {
        $query = $this->shadowrocketQuery(Shadowrocket::buildVless('uuid-1', $this->tcpHttpServer(Server::TYPE_VLESS, ['cdn.example.test'])));
        $this->assertSame('cdn.example.test', $query['obfsParam'] ?? null);
    }

    private function tcpHttpServer(string $type, ?array $hosts): array
    {
        $request = ['path' => ['/p']];
        if ($hosts !== null) {
            $request['headers'] = ['Host' => $hosts];
        }
        return [
            'name' => 'Node', 'host' => 'node.example.test', 'port' => 443,
            'type' => $type,
            'protocol_settings' => [
                'network' => 'tcp',
                'network_settings' => ['header' => ['type' => 'http', 'request' => $request]],
            ],
        ];
    }

    private function shadowrocketQuery(string $uri): array
    {
        $uri = trim($uri);
        $pos = strpos($uri, '?');
        $this->assertNotFalse($pos, 'uri has no query: ' . $uri);
        parse_str(substr($uri, $pos + 1), $query);
        return $query;
    }

    // F-F-02-26/27/28/30: SingBox dead constants, dead requirement entries,
    // commented-out transport line, version-ladder docblock.
    public function test_singbox_dead_template_constant_removed_and_default_kept(): void
    {
        $ref = new ReflectionClass(SingBox::class);
        $this->assertFalse($ref->hasConstant('CUSTOM_TEMPLATE_FILE'));
        $this->assertTrue($ref->hasConstant('DEFAULT_TEMPLATE_FILE'));
        $this->assertSame('resources/rules/default.sing-box.json', $ref->getConstant('DEFAULT_TEMPLATE_FILE'));
    }

    public function test_singbox_protocol_requirements_have_no_unreachable_entries(): void
    {
        $props = (new ReflectionClass(SingBox::class))->getDefaultProperties();
        $req = $props['protocolRequirements']['sing-box'] ?? [];
        foreach (['ssh', 'juicity', 'wireguard', 'naive'] as $dead) {
            $this->assertArrayNotHasKey($dead, $req);
        }
        foreach (['vless', 'vmess', 'trojan', 'hysteria', 'tuic', 'anytls', 'socks', 'http'] as $live) {
            $this->assertArrayHasKey($live, $req);
        }
    }

    public function test_singbox_dead_comment_and_version_docblock_aligned(): void
    {
        $src = file_get_contents(dirname(__DIR__, 3) . '/app/Protocols/SingBox.php');
        $this->assertStringNotContainsString("// 'early_data_header_name'", $src);
        $this->assertStringNotContainsString('sing-box >= 1.13.0: block/dns', $src);
        $this->assertStringContainsString('sing-box >= 1.12.0: block/dns', $src);
    }

    // F-F-02-38/39: Stash dead commented ports rule and dead CUSTOM constants;
    // DEFAULT_TEMPLATE_FILE stays (live via LoadsSubscriptionTemplates trait).
    public function test_stash_dead_constants_removed_and_default_kept(): void
    {
        $ref = new ReflectionClass(Stash::class);
        $this->assertFalse($ref->hasConstant('CUSTOM_TEMPLATE_FILE'));
        $this->assertFalse($ref->hasConstant('CUSTOM_CLASH_TEMPLATE_FILE'));
        $this->assertTrue($ref->hasConstant('DEFAULT_TEMPLATE_FILE'));
        $src = file_get_contents(dirname(__DIR__, 3) . '/app/Protocols/Stash.php');
        $this->assertStringNotContainsString("'protocol_settings.ports'", $src);
    }

    // F-F-02-40: Stash buildVless skip-cert-verify must be a real bool.
    public function test_stash_vless_skip_cert_verify_is_bool(): void
    {
        $server = [
            'name' => 'Node', 'host' => 'node.example.test', 'port' => 443,
            'type' => Server::TYPE_VLESS,
            'protocol_settings' => ['tls' => 1, 'tls_settings' => ['allow_insecure' => 1]],
        ];
        $stash = (new ReflectionClass(Stash::class))->newInstanceWithoutConstructor();
        $out = $stash->buildVless('uuid-1', $server);
        $this->assertSame(true, $out['skip-cert-verify']);

        $server['protocol_settings']['tls_settings'] = [];
        $out = $stash->buildVless('uuid-1', $server);
        $this->assertSame(false, $out['skip-cert-verify']);
    }

    // F-F-02-41: Stash buildTrojan Reality branch is unreachable (global ban);
    // a tls=2 input must fall back to the standard TLS shape, no reality-opts.
    public function test_stash_trojan_reality_input_uses_standard_tls_shape(): void
    {
        $server = [
            'name' => 'Node', 'host' => 'node.example.test', 'port' => 443,
            'type' => Server::TYPE_TROJAN,
            'protocol_settings' => [
                'tls' => 2, 'network' => 'tcp',
                'reality_settings' => ['allow_insecure' => true, 'server_name' => 'r.example.test', 'public_key' => 'pk', 'short_id' => 'sid'],
                'tls_settings' => ['allow_insecure' => false, 'server_name' => 't.example.test'],
            ],
        ];
        $out = Stash::buildTrojan('pw', $server);
        $this->assertArrayNotHasKey('reality-opts', $out);
        $this->assertSame('t.example.test', $out['sni'] ?? null);
        $this->assertSame(false, $out['skip-cert-verify']);
    }

    public function test_stash_trojan_standard_tls_shape_preserved(): void
    {
        $server = [
            'name' => 'Node', 'host' => 'node.example.test', 'port' => 443,
            'type' => Server::TYPE_TROJAN,
            'protocol_settings' => [
                'tls' => 1, 'network' => 'tcp',
                'tls_settings' => ['allow_insecure' => true, 'server_name' => 't.example.test'],
            ],
        ];
        $out = Stash::buildTrojan('pw', $server);
        $this->assertArrayNotHasKey('reality-opts', $out);
        $this->assertSame('t.example.test', $out['sni'] ?? null);
        $this->assertSame(true, $out['skip-cert-verify']);
    }

    // F-F-02-17: Shadowsocks dead empty-string initialisations removed.
    public function test_shadowsocks_dead_initialisations_removed(): void
    {
        $src = file_get_contents(dirname(__DIR__, 3) . '/app/Protocols/Shadowsocks.php');
        $this->assertStringNotContainsString("\$subs['bytes_used'] = '';", $src);
        $this->assertStringNotContainsString("\$subs['bytes_remaining'] = '';", $src);
    }
}

<?php

namespace Tests\Unit\Protocols;

use App\Models\Server;
use App\Protocols\General;
use App\Protocols\QuantumultX;
use App\Protocols\Shadowrocket;
use PHPUnit\Framework\TestCase;

/**
 * FIX-P6 regression coverage:
 *  - F-F-02-5: QuantumultX must not force over-tls onto plaintext
 *    socks5/http nodes; only nodes really configured with TLS get it.
 *  - URI-encoding family: usernames/passwords/node names containing
 *    URI-reserved characters (@ : / # space, CJK) must be percent-encoded
 *    in subscription URIs and round-trip back to the original value.
 */
class ProtocolUriEncodingTest extends TestCase
{
    private const SPECIAL_PASSWORD = 'p@ss:w/rd# 中 文';
    private const SPECIAL_NAME = '节点 @Test:#1';

    private function server(string $type, array $protocolSettings): array
    {
        return [
            'name' => self::SPECIAL_NAME,
            'host' => 'node.example.test',
            'port' => 8443,
            'type' => $type,
            'protocol_settings' => $protocolSettings,
        ];
    }

    // ---------------------------------------------------------------
    // QuantumultX over-tls (F-F-02-5)
    // ---------------------------------------------------------------

    public function test_quantumultx_plaintext_socks5_has_no_over_tls(): void
    {
        foreach ([[], ['tls' => 0]] as $settings) {
            $line = QuantumultX::buildSocks5('pw', $this->server(Server::TYPE_SOCKS, $settings));
            $this->assertStringStartsWith('socks5=node.example.test:8443', $line);
            $this->assertStringNotContainsString('over-tls', $line);
            $this->assertStringNotContainsString('tls-verification', $line);
            $this->assertStringNotContainsString('tls-host', $line);
        }
    }

    public function test_quantumultx_plaintext_http_has_no_over_tls(): void
    {
        foreach ([[], ['tls' => 0]] as $settings) {
            $line = QuantumultX::buildHttp('pw', $this->server(Server::TYPE_HTTP, $settings));
            $this->assertStringStartsWith('http=node.example.test:8443', $line);
            $this->assertStringNotContainsString('over-tls', $line);
            $this->assertStringNotContainsString('tls-verification', $line);
            $this->assertStringNotContainsString('tls-host', $line);
        }
    }

    public function test_quantumultx_tls_socks5_and_http_keep_over_tls(): void
    {
        $settings = [
            'tls' => 1,
            'tls_settings' => ['server_name' => 'sni.example.test', 'allow_insecure' => false],
        ];
        foreach (['buildSocks5' => Server::TYPE_SOCKS, 'buildHttp' => Server::TYPE_HTTP] as $builder => $type) {
            $line = QuantumultX::$builder('pw', $this->server($type, $settings));
            $this->assertStringContainsString('over-tls=true', $line, $builder);
            $this->assertStringContainsString('tls-verification=true', $line, $builder);
            $this->assertStringContainsString('tls-host=sni.example.test', $line, $builder);
        }
    }

    public function test_quantumultx_trojan_default_tls_still_over_tls(): void
    {
        $line = QuantumultX::buildTrojan('pw', $this->server(Server::TYPE_TROJAN, ['network' => 'tcp']));
        $this->assertStringContainsString('over-tls=true', $line);
    }

    // ---------------------------------------------------------------
    // General URI userinfo / fragment encoding
    // ---------------------------------------------------------------

    public function test_general_trojan_password_and_name_round_trip(): void
    {
        $uri = trim(General::buildTrojan(self::SPECIAL_PASSWORD, $this->server(
            Server::TYPE_TROJAN,
            ['tls' => 1, 'tls_settings' => ['server_name' => 'sni.example.test']]
        )));
        $parts = parse_url($uri);
        $this->assertSame(self::SPECIAL_PASSWORD, rawurldecode($parts['user']));
        $this->assertSame(self::SPECIAL_NAME, rawurldecode($parts['fragment']));
        $this->assertSame('node.example.test', $parts['host']);
        $this->assertSame(8443, $parts['port']);
    }

    public function test_general_hysteria2_password_round_trip(): void
    {
        $uri = trim(General::buildHysteria(self::SPECIAL_PASSWORD, $this->server(
            Server::TYPE_HYSTERIA,
            ['version' => 2, 'tls' => ['server_name' => 'sni.example.test', 'allow_insecure' => false]]
        )));
        $parts = parse_url($uri);
        $this->assertSame('hysteria2', $parts['scheme']);
        $this->assertSame(self::SPECIAL_PASSWORD, rawurldecode($parts['user']));
        $this->assertSame(self::SPECIAL_NAME, rawurldecode($parts['fragment']));
    }

    public function test_general_tuic_uuid_and_password_round_trip(): void
    {
        $uri = trim(General::buildTuic(self::SPECIAL_PASSWORD, $this->server(Server::TYPE_TUIC, [])));
        $parts = parse_url($uri);
        $this->assertSame(self::SPECIAL_PASSWORD, rawurldecode($parts['user']));
        $this->assertSame(self::SPECIAL_PASSWORD, rawurldecode($parts['pass']));
        $this->assertSame(self::SPECIAL_NAME, rawurldecode($parts['fragment']));
    }

    public function test_general_anytls_password_round_trip(): void
    {
        $uri = trim(General::buildAnyTLS(self::SPECIAL_PASSWORD, $this->server(
            Server::TYPE_ANYTLS,
            ['tls' => ['server_name' => 'sni.example.test', 'allow_insecure' => false]]
        )));
        $parts = parse_url($uri);
        $this->assertSame(self::SPECIAL_PASSWORD, rawurldecode($parts['user']));
        $this->assertSame(self::SPECIAL_NAME, rawurldecode($parts['fragment']));
    }

    public function test_general_vless_uuid_round_trip(): void
    {
        $uuid = 'uu@id:1/x';
        $uri = trim(General::buildVless($uuid, $this->server(
            Server::TYPE_VLESS,
            ['network' => 'tcp', 'tls' => 0]
        )));
        $parts = parse_url($uri);
        $this->assertSame($uuid, rawurldecode($parts['user']));
        $this->assertSame(self::SPECIAL_NAME, rawurldecode($parts['fragment']));
    }

    public function test_general_shadowsocks_userinfo_still_base64url_decodable(): void
    {
        $uri = trim(General::buildShadowsocks(self::SPECIAL_PASSWORD, $this->server(
            Server::TYPE_SHADOWSOCKS,
            ['cipher' => 'aes-256-gcm']
        )));
        $parts = parse_url($uri);
        $decoded = base64_decode(strtr($parts['user'], '-_', '+/'));
        $this->assertSame('aes-256-gcm:' . self::SPECIAL_PASSWORD, $decoded);
        $this->assertSame(self::SPECIAL_NAME, rawurldecode($parts['fragment']));
    }

    // ---------------------------------------------------------------
    // Shadowrocket URI userinfo / fragment encoding
    // ---------------------------------------------------------------

    public function test_shadowrocket_trojan_password_round_trip(): void
    {
        $uri = trim(Shadowrocket::buildTrojan(self::SPECIAL_PASSWORD, $this->server(
            Server::TYPE_TROJAN,
            ['tls' => 1, 'tls_settings' => ['server_name' => 'sni.example.test']]
        )));
        $parts = parse_url($uri);
        // F-TP-25-44: pin the exact component — for trojan:// URIs the
        // password belongs in the userinfo 'user' slot with no separate
        // 'pass' component; accepting either would let a builder move it
        // silently.
        $this->assertArrayNotHasKey('pass', $parts);
        $this->assertSame(self::SPECIAL_PASSWORD, rawurldecode($parts['user']));
        $this->assertSame(self::SPECIAL_NAME, rawurldecode($parts['fragment']));
    }

    public function test_shadowrocket_hysteria2_password_and_name_round_trip(): void
    {
        $uri = trim(Shadowrocket::buildHysteria(self::SPECIAL_PASSWORD, $this->server(
            Server::TYPE_HYSTERIA,
            ['version' => 2, 'tls' => ['server_name' => 'sni.example.test', 'allow_insecure' => false]]
        )));
        $parts = parse_url($uri);
        $this->assertSame('hysteria2', $parts['scheme']);
        $this->assertSame(self::SPECIAL_PASSWORD, rawurldecode($parts['user']));
        $this->assertSame(self::SPECIAL_NAME, rawurldecode($parts['fragment']));
    }

    public function test_shadowrocket_hysteria1_name_round_trip(): void
    {
        $uri = trim(Shadowrocket::buildHysteria('plain-password', $this->server(
            Server::TYPE_HYSTERIA,
            ['version' => 1, 'tls' => ['server_name' => 'sni.example.test', 'allow_insecure' => false]]
        )));
        $parts = parse_url($uri);
        $this->assertSame('hysteria', $parts['scheme']);
        $this->assertSame(self::SPECIAL_NAME, rawurldecode($parts['fragment']));
    }

    public function test_shadowrocket_anytls_password_round_trip(): void
    {
        $uri = trim(Shadowrocket::buildAnyTLS(self::SPECIAL_PASSWORD, $this->server(
            Server::TYPE_ANYTLS,
            ['tls' => ['server_name' => 'sni.example.test', 'allow_insecure' => false]]
        )));
        $parts = parse_url($uri);
        $this->assertSame(self::SPECIAL_PASSWORD, rawurldecode($parts['user']));
        $this->assertSame(self::SPECIAL_NAME, rawurldecode($parts['fragment']));
    }
}

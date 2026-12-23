<?php

namespace Tests\Unit\Protocols;

use App\Models\Server;
use App\Protocols\Clash;
use App\Protocols\ClashMeta;
use App\Protocols\General;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * R2-P3-008 (F-01 P3 cluster) regression coverage:
 *  - F-F-01-12: General::buildHysteria must treat a string "2" version as
 *    Hysteria2 (previously the strict === 2 comparison misrouted it to v1).
 *  - F-F-01-08: ClashMeta must not ship hard-coded fingerprint defaults
 *    (obfs host www.bing.com, restls-script '123') when unconfigured.
 *  - F-F-01-04 / F-F-01-10: dead CUSTOM_*_TEMPLATE_FILE constants removed.
 *  - F-F-01-03 / F-F-01-07: oversized template patterns are not treated as
 *    regexes (ReDoS surface bound) in Clash and ClashMeta.
 */
class R2P3008F01FixTest extends TestCase
{
    private function server(string $type, array $protocolSettings): array
    {
        return [
            'name' => 'Node-01',
            'host' => 'node.example.test',
            'port' => 8443,
            'type' => $type,
            'protocol_settings' => $protocolSettings,
        ];
    }

    // ---------------------------------------------------------------
    // F-F-01-12
    // ---------------------------------------------------------------

    public function test_general_hysteria_string_version_2_uses_hysteria2_scheme(): void
    {
        $uri = General::buildHysteria('pw', $this->server(Server::TYPE_HYSTERIA, ['version' => '2']));
        $this->assertStringStartsWith('hysteria2://', $uri);
    }

    public function test_general_hysteria_versions_keep_their_schemes(): void
    {
        $this->assertStringStartsWith('hysteria2://', General::buildHysteria('pw', $this->server(Server::TYPE_HYSTERIA, ['version' => 2])));
        $this->assertStringStartsWith('hysteria://', General::buildHysteria('pw', $this->server(Server::TYPE_HYSTERIA, ['version' => 1])));
        $this->assertStringStartsWith('hysteria://', General::buildHysteria('pw', $this->server(Server::TYPE_HYSTERIA, ['version' => '1'])));
        // Missing version keeps the historical default of 2.
        $this->assertStringStartsWith('hysteria2://', General::buildHysteria('pw', $this->server(Server::TYPE_HYSTERIA, [])));
    }

    // ---------------------------------------------------------------
    // F-F-01-08
    // ---------------------------------------------------------------

    public function test_clashmeta_obfs_without_host_omits_host_instead_of_bing_default(): void
    {
        $proxy = ClashMeta::buildShadowsocks('pw', $this->server(Server::TYPE_SHADOWSOCKS, [
            'cipher' => 'aes-256-gcm',
            'plugin' => 'obfs',
            'plugin_opts' => 'obfs=http',
        ]));
        $this->assertSame('http', $proxy['plugin-opts']['mode']);
        $this->assertArrayNotHasKey('host', $proxy['plugin-opts']);
        $this->assertStringNotContainsString('bing.com', (string) json_encode($proxy));
    }

    public function test_clashmeta_obfs_with_configured_host_keeps_it(): void
    {
        $proxy = ClashMeta::buildShadowsocks('pw', $this->server(Server::TYPE_SHADOWSOCKS, [
            'cipher' => 'aes-256-gcm',
            'plugin' => 'obfs',
            'plugin_opts' => 'obfs=http;obfs-host=cdn.example.test',
        ]));
        $this->assertSame('cdn.example.test', $proxy['plugin-opts']['host']);
    }

    public function test_clashmeta_restls_without_script_omits_placeholder(): void
    {
        $proxy = ClashMeta::buildShadowsocks('pw', $this->server(Server::TYPE_SHADOWSOCKS, [
            'cipher' => 'aes-256-gcm',
            'plugin' => 'restls',
            'plugin_opts' => 'host=tls.example.test;password=secret',
        ]));
        $this->assertSame('tls.example.test', $proxy['plugin-opts']['host']);
        $this->assertArrayNotHasKey('restls-script', $proxy['plugin-opts']);
    }

    public function test_clashmeta_restls_with_configured_script_keeps_it(): void
    {
        $proxy = ClashMeta::buildShadowsocks('pw', $this->server(Server::TYPE_SHADOWSOCKS, [
            'cipher' => 'aes-256-gcm',
            'plugin' => 'restls',
            'plugin_opts' => 'host=tls.example.test;password=secret;restls-script=real-script',
        ]));
        $this->assertSame('real-script', $proxy['plugin-opts']['restls-script']);
    }

    // ---------------------------------------------------------------
    // F-F-01-04 / F-F-01-10
    // ---------------------------------------------------------------

    public function test_dead_custom_template_constants_are_removed(): void
    {
        $this->assertFalse(defined(Clash::class . '::CUSTOM_TEMPLATE_FILE'));
        $this->assertFalse(defined(ClashMeta::class . '::CUSTOM_TEMPLATE_FILE'));
        $this->assertFalse(defined(ClashMeta::class . '::CUSTOM_CLASH_TEMPLATE_FILE'));
        // The live template constant must stay.
        $this->assertTrue(defined(Clash::class . '::DEFAULT_TEMPLATE_FILE'));
        $this->assertTrue(defined(ClashMeta::class . '::DEFAULT_TEMPLATE_FILE'));
    }

    // ---------------------------------------------------------------
    // F-F-01-03 / F-F-01-07
    // ---------------------------------------------------------------

    public function test_oversized_pattern_is_not_treated_as_regex(): void
    {
        $oversized = '/' . str_repeat('a', 300) . '/';
        foreach ([Clash::class, ClashMeta::class] as $class) {
            $instance = (new ReflectionClass($class))->newInstanceWithoutConstructor();
            $method = new \ReflectionMethod($class, 'isRegexMemoized');
            $method->setAccessible(true);
            $this->assertFalse($method->invoke($instance, $oversized), $class);
            $this->assertTrue($method->invoke($instance, '/^HK-/'), $class);
            $this->assertFalse($method->invoke($instance, 'plain-group-name'), $class);
        }
    }
}

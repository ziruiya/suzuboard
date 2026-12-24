<?php

namespace Tests\Feature\Subscribe;

use App\Models\Server;
use App\Models\SubscribeTemplate;
use App\Protocols\SingBox;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Relay\RelayTestCase;

/**
 * Regression guard for the 2026-12-14 hotfix: sing-box 1.14 removed the
 * legacy DNS server format, so the built-in template is kept in the modern
 * format and SingBox::adaptConfigForVersion() downgrades per client core
 * version. These tests pin the shape each version band must receive.
 */
class SingBoxVersionAdaptTest extends RelayTestCase
{
    private array $servers;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        SubscribeTemplate::setContent('singbox', null);
        $this->servers = [[
            'name' => 'Node',
            'type' => Server::TYPE_TROJAN,
            'host' => 'node.example.test',
            'port' => 443,
            'protocol_settings' => [],
        ]];
    }

    private function generate(?string $version): array
    {
        $user = ['uuid' => 'test-uuid', 'u' => 0, 'd' => 0, 'transfer_enable' => 0, 'expired_at' => null];
        $ua = $version === null ? null : "sing-box {$version}";
        return json_decode(
            (new SingBox($user, $this->servers, 'sing-box', $version, $ua))->handle()->getContent(),
            true
        );
    }

    public function test_modern_clients_get_new_dns_format(): void
    {
        foreach (['1.12.0', '1.13.0', '1.14.9'] as $version) {
            $config = $this->generate($version);
            foreach ($config['dns']['servers'] as $server) {
                $this->assertArrayHasKey('type', $server, $version);
                $this->assertArrayNotHasKey('address', $server, $version);
            }
            foreach ($config['dns']['rules'] as $rule) {
                $this->assertArrayNotHasKey('outbound', $rule, $version);
            }
            $this->assertSame('local', $config['route']['default_domain_resolver'] ?? null, $version);
            $types = array_column($config['outbounds'], 'type');
            $this->assertNotContains('block', $types, $version);
            $this->assertNotContains('dns', $types, $version);
            $actions = array_column($config['route']['rules'], 'action');
            $this->assertContains('sniff', $actions, $version);
            $this->assertContains('hijack-dns', $actions, $version);
            foreach ($config['inbounds'] as $inbound) {
                $this->assertArrayNotHasKey('sniff', $inbound, $version);
                $this->assertArrayNotHasKey('domain_strategy', $inbound, $version);
            }
        }
    }

    public function test_malformed_and_unknown_versions_fall_back_deterministically(): void
    {
        // A 'v' prefix is stripped by the UA parser and a future major
        // version compares above every ladder rung: both receive the
        // modern form, exactly like a known current release.
        foreach (['v1.13.0', '2.0.0'] as $version) {
            $config = $this->generate($version);
            foreach ($config['dns']['servers'] as $server) {
                $this->assertArrayHasKey('type', $server, $version);
                $this->assertArrayNotHasKey('address', $server, $version);
            }
        }

        // An empty version string carries no version information at
        // all, which the adapter treats like a missing version: the
        // modern baseline form.
        $config = $this->generate('');
        foreach ($config['dns']['servers'] as $server) {
            $this->assertArrayHasKey('type', $server, 'empty version');
            $this->assertArrayNotHasKey('address', $server, 'empty version');
        }

        // A two-component '1.12' parses as a version below the 1.12.0
        // rung (version_compare semantics), so the DNS servers are
        // downgraded to the legacy address format while the >= 1.11
        // rule actions are kept.
        $config = $this->generate('1.12');
        foreach ($config['dns']['servers'] as $server) {
            $this->assertArrayHasKey('address', $server, '1.12');
            $this->assertArrayNotHasKey('type', $server, '1.12');
        }
        $actions = array_column($config['route']['rules'], 'action');
        $this->assertContains('sniff', $actions, '1.12');
    }

    public function test_local_dns_server_detour_only_dropped_for_modern_cores(): void
    {
        // Regression (2026-12-18): sing-box >= 1.12 refuses to start when a
        // typed DNS server detours to an empty direct outbound
        // ("detour to an empty direct outbound makes no sense"), so the
        // modern form must omit the local server's detour. Legacy cores
        // (< 1.12) dial through the default outbound when no detour is set,
        // which loops DNS resolution back into the local transport, so the
        // legacy form must keep detour: direct. Both directions are pinned.
        foreach ([null, '1.14.9', '1.12.0'] as $version) {
            $config = $this->generate($version);
            $byTag = [];
            foreach ($config['dns']['servers'] as $server) {
                $byTag[$server['tag']] = $server;
            }
            $label = $version ?? 'null';
            $this->assertArrayNotHasKey('detour', $byTag['local'], $label);
            $this->assertSame('节点选择', $byTag['remote']['detour'] ?? null, $label);
        }
        foreach (['1.11.15', '1.9.7'] as $version) {
            $config = $this->generate($version);
            $byTag = [];
            foreach ($config['dns']['servers'] as $server) {
                $byTag[$server['tag']] = $server;
            }
            $this->assertSame('direct', $byTag['local']['detour'] ?? null, $version);
        }
    }

    public function test_111_gets_legacy_dns_but_keeps_actions(): void
    {
        $config = $this->generate('1.11.15');
        foreach ($config['dns']['servers'] as $server) {
            $this->assertArrayHasKey('address', $server);
            $this->assertArrayNotHasKey('type', $server);
        }
        $this->assertSame(['outbound' => ['any'], 'server' => 'local'], $config['dns']['rules'][0]);
        $this->assertArrayNotHasKey('default_domain_resolver', $config['route']);
        $actions = array_column($config['route']['rules'], 'action');
        $this->assertContains('sniff', $actions);
        $this->assertContains('hijack-dns', $actions);
    }

    public function test_pre_111_gets_full_legacy_shape(): void
    {
        $config = $this->generate('1.9.7');
        foreach ($config['route']['rules'] as $rule) {
            $this->assertArrayNotHasKey('action', $rule);
        }
        $types = array_column($config['outbounds'], 'type');
        $this->assertContains('dns', $types);
        foreach ($config['dns']['servers'] as $server) {
            $this->assertArrayHasKey('address', $server);
        }
        foreach ($config['inbounds'] as $inbound) {
            $this->assertTrue($inbound['sniff']);
            $this->assertSame('prefer_ipv4', $inbound['domain_strategy']);
        }
        $tun = $config['inbounds'][0];
        $this->assertArrayHasKey('inet4_address', $tun);
        $this->assertArrayNotHasKey('address', $tun);
    }
}

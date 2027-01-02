<?php

namespace Tests\Feature\Subscribe;

use App\Models\PoolLabel;
use App\Models\PoolParentDomain;
use App\Models\Server;
use App\Models\SubscribeTemplate;
use App\Protocols\SingBox;
use App\Support\AiDomainSplit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Relay\RelayTestCase;

/**
 * Batch-2 grouping plan R5: SingBox payloads gain the
 * subscription-domain DIRECT rule the Clash family always had.
 * The host is decided by Helper::trustedSubscribeDomain (registry
 * ACTIVE names + admin subscribe_url list are trusted, everything
 * else falls back to the trusted subscribe host, registry faults
 * fail open), then Clash-normalised (port stripped, lower-cased).
 * The rule is independent of the AI split gate and sits immediately
 * ahead of the AI rules at the shared anchor.
 */
class SingBoxSubscribeDomainDirectTest extends RelayTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        SubscribeTemplate::setContent('singbox', null);
        admin_setting(['subscribe_url' => 'https://subs.example.test']);
    }

    private function user(): array
    {
        return [
            'id' => 4242,
            'uuid' => 'test-uuid',
            'token' => 'test-token',
            'u' => 0,
            'd' => 0,
            'transfer_enable' => 0,
            'expired_at' => null,
        ];
    }

    private function server(string $name): array
    {
        return [
            'name' => $name,
            'host' => 'node.example.test',
            'port' => 443,
            'type' => Server::TYPE_SHADOWSOCKS,
            'password' => 'test-password',
            'protocol_settings' => ['cipher' => 'aes-256-gcm'],
        ];
    }

    /** Clean-exit nodes only (no AI split group is created from dirty ones). */
    private function dirtyServers(): array
    {
        return [$this->server('A-日本1'), $this->server('A-日本2')];
    }

    private function mixedServers(): array
    {
        return [...$this->dirtyServers(), $this->server('A-台湾1'), $this->server('B-新加坡1')];
    }

    private function generate(array $servers, ?string $version = null): array
    {
        $ua = $version === null ? null : "sing-box {$version}";
        $response = (new SingBox($this->user(), $servers, 'sing-box', $version, $ua))->handle();
        $this->assertSame(200, $response->getStatusCode());
        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** The injected rule is the only route rule carrying a domain list bound for direct. */
    private function directDomainRules(array $config): array
    {
        return array_values(array_filter(
            $config['route']['rules'] ?? [],
            fn ($rule) => isset($rule['domain']) && ($rule['outbound'] ?? null) === 'direct'
        ));
    }

    private function makeLabel(string $fqdn, string $state): PoolLabel
    {
        $domain = PoolParentDomain::where('domain', 'example.test')->first() ?? PoolParentDomain::create([
            'domain' => 'example.test',
            'tld' => 'test',
            'registrar' => 'RegistrarA',
            'dns_provider' => 'DnsHostA',
            'role' => PoolParentDomain::ROLE_IN_USE,
            'enabled' => true,
        ]);
        return PoolLabel::create([
            'label' => explode('.', $fqdn)[0],
            'parent_domain_id' => $domain->id,
            'fqdn' => $fqdn,
            'state' => $state,
            'minted_at' => now(),
        ]);
    }

    public function test_host_in_pool_registry_gets_direct_rule(): void
    {
        $this->makeLabel('pool.example.test', PoolLabel::STATE_ACTIVE);
        request()->headers->set('Host', 'pool.example.test');
        $rules = $this->directDomainRules($this->generate($this->dirtyServers()));
        $this->assertCount(1, $rules);
        $this->assertSame(['pool.example.test'], $rules[0]['domain']);
        $this->assertSame('direct', $rules[0]['outbound']);
    }

    public function test_host_in_admin_subscribe_list_gets_direct_rule(): void
    {
        $this->makeLabel('pool.example.test', PoolLabel::STATE_ACTIVE);
        request()->headers->set('Host', 'subs.example.test');
        $rules = $this->directDomainRules($this->generate($this->dirtyServers()));
        $this->assertCount(1, $rules);
        $this->assertSame(['subs.example.test'], $rules[0]['domain']);
    }

    public function test_untrusted_host_falls_back_to_trusted_subscribe_host(): void
    {
        $this->makeLabel('pool.example.test', PoolLabel::STATE_ACTIVE);
        request()->headers->set('Host', 'evil.example.test');
        $config = $this->generate($this->dirtyServers());
        $rules = $this->directDomainRules($config);
        $this->assertCount(1, $rules);
        $this->assertSame(['subs.example.test'], $rules[0]['domain']);
        $this->assertStringNotContainsString('evil.example.test', (string) json_encode($config['route']['rules']));
    }

    public function test_retired_pool_label_is_not_trusted(): void
    {
        $this->makeLabel('pool.example.test', PoolLabel::STATE_RETIRED);
        $this->makeLabel('other.example.test', PoolLabel::STATE_ACTIVE);
        request()->headers->set('Host', 'pool.example.test');
        $rules = $this->directDomainRules($this->generate($this->dirtyServers()));
        $this->assertCount(1, $rules);
        $this->assertSame(['subs.example.test'], $rules[0]['domain']);
    }

    public function test_empty_registry_fails_open_and_port_is_stripped(): void
    {
        request()->headers->set('Host', 'anything.example.test:8443');
        $rules = $this->directDomainRules($this->generate($this->dirtyServers()));
        $this->assertCount(1, $rules);
        // Unlike the Surge text rule (which keeps the port), a
        // sing-box domain entry with a port would never match.
        $this->assertSame(['anything.example.test'], $rules[0]['domain']);
    }

    public function test_unreadable_registry_fails_open(): void
    {
        Schema::drop('pool_labels');
        request()->headers->set('Host', 'anything.example.test');
        $rules = $this->directDomainRules($this->generate($this->dirtyServers()));
        $this->assertCount(1, $rules);
        $this->assertSame(['anything.example.test'], $rules[0]['domain']);
    }

    public function test_missing_host_header_uses_fallback_host(): void
    {
        $this->makeLabel('pool.example.test', PoolLabel::STATE_ACTIVE);
        request()->headers->remove('Host');
        $rules = $this->directDomainRules($this->generate($this->dirtyServers()));
        $this->assertCount(1, $rules);
        $this->assertSame(['subs.example.test'], $rules[0]['domain']);
    }

    public function test_malicious_host_cannot_inject_a_rule(): void
    {
        $this->makeLabel('pool.example.test', PoolLabel::STATE_ACTIVE);
        request()->headers->set('Host', 'evil host,DIRECT');
        // A host this malformed is rejected even by subscribe-URL
        // generation itself (Symfony refuses it as a request host);
        // the DIRECT step must fail safe - no injected rule, and the
        // payload is still generated normally.
        $config = $this->generate($this->dirtyServers());
        $this->assertSame([], $this->directDomainRules($config));
        $this->assertStringNotContainsString('evil host', (string) json_encode($config['route']['rules']));
        $this->assertNotEmpty($config['route']['rules'], 'the rest of the payload must be untouched');
    }

    public function test_direct_rule_sits_before_ai_rules_and_generic_rules(): void
    {
        $this->makeLabel('pool.example.test', PoolLabel::STATE_ACTIVE);
        request()->headers->set('Host', 'pool.example.test');
        $config = $this->generate($this->mixedServers());
        $rules = $config['route']['rules'];
        $directIndex = $aiIndexes = $genericIndex = null;
        foreach ($rules as $i => $rule) {
            if (isset($rule['domain']) && ($rule['outbound'] ?? null) === 'direct') {
                $directIndex = $i;
            }
            if (($rule['outbound'] ?? null) === AiDomainSplit::GROUP_NAME) {
                $aiIndexes[] = $i;
            }
            if ($genericIndex === null && (isset($rule['rule_set']) || isset($rule['ip_is_private']))) {
                $genericIndex = $i;
            }
        }
        $this->assertNotNull($directIndex);
        $this->assertCount(2, $aiIndexes ?? [], 'AI rules must still be injected');
        $this->assertNotNull($genericIndex);
        $this->assertLessThan(min($aiIndexes), $directIndex, 'DIRECT must precede the AI rules');
        $this->assertLessThan($genericIndex, max($aiIndexes), 'AI rules must precede the generic rules');
    }

    public function test_direct_rule_present_without_clean_nodes(): void
    {
        $this->makeLabel('pool.example.test', PoolLabel::STATE_ACTIVE);
        request()->headers->set('Host', 'pool.example.test');
        $config = $this->generate($this->dirtyServers());
        $tags = array_column($config['outbounds'], 'tag');
        $this->assertNotContains(AiDomainSplit::GROUP_NAME, $tags, 'precondition: no AI split group');
        $rules = $this->directDomainRules($config);
        $this->assertCount(1, $rules, 'DIRECT rule must not be gated on the AI split');
        $this->assertSame(['pool.example.test'], $rules[0]['domain']);
    }

    public function test_direct_rule_survives_version_adaptation(): void
    {
        $this->makeLabel('pool.example.test', PoolLabel::STATE_ACTIVE);
        request()->headers->set('Host', 'pool.example.test');
        foreach (['1.12.0', '1.11.0'] as $version) {
            $rules = $this->directDomainRules($this->generate($this->dirtyServers(), $version));
            $this->assertCount(1, $rules, "version {$version}");
            $this->assertSame(['pool.example.test'], $rules[0]['domain'], "version {$version}");
            $this->assertSame('direct', $rules[0]['outbound'], "version {$version}");
        }
    }

    public function test_template_without_route_rules_gets_no_rule_and_no_error(): void
    {
        SubscribeTemplate::setContent('singbox', (string) json_encode([
            'outbounds' => [
                ['type' => 'selector', 'tag' => '节点选择', 'outbounds' => []],
                ['type' => 'direct', 'tag' => 'direct'],
            ],
        ]));
        request()->headers->set('Host', 'pool.example.test');
        $config = $this->generate($this->dirtyServers());
        $this->assertSame([], $this->directDomainRules($config));
    }

    public function test_template_without_direct_outbound_gets_no_rule_and_no_error(): void
    {
        SubscribeTemplate::setContent('singbox', (string) json_encode([
            'outbounds' => [
                ['type' => 'selector', 'tag' => '节点选择', 'outbounds' => []],
            ],
            'route' => [
                'rules' => [
                    ['ip_is_private' => true, 'outbound' => '节点选择'],
                ],
            ],
        ]));
        $this->makeLabel('pool.example.test', PoolLabel::STATE_ACTIVE);
        request()->headers->set('Host', 'pool.example.test');
        $config = $this->generate($this->dirtyServers());
        $this->assertSame([], $this->directDomainRules($config));
    }
}

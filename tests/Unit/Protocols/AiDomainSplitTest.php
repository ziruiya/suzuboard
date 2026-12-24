<?php

namespace Tests\Unit\Protocols;

use App\Models\Server;
use App\Protocols\Clash;
use App\Protocols\ClashMeta;
use App\Protocols\SingBox;
use App\Support\AiDomainSplit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * AI domain split (2026-12-24): AI service domains are steered to a
 * dedicated group of clean-exit nodes (Taiwan/Singapore/US/UK) because
 * the Japan exits are dirty records in Google's geo database.
 * See App\Support\AiDomainSplit.
 */
class AiDomainSplitTest extends TestCase
{
    use RefreshDatabase;

    private const CLEAN = ['A-台湾1', 'A-台湾1·IPv6', 'B-新加坡1', 'VIP-美国2', 'C-英国1'];
    private const DIRTY = ['A-日本1', 'A-日本2', 'A-香港1'];

    protected function setUp(): void
    {
        parent::setUp();
        // subscribe_template() reads through the cache; the test env has
        // no Redis, so swap the redis store for the array driver (same
        // approach as SingBoxTemplateTest).
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
    }

    public function test_clean_names_keeps_only_clean_exit_keywords(): void
    {
        $this->assertSame(
            self::CLEAN,
            AiDomainSplit::cleanNames([...self::DIRTY, ...self::CLEAN, 'VIP-香港1·IPv6', ''])
        );
    }

    public function test_clash_steers_ai_domains_to_clean_group(): void
    {
        $config = $this->clashConfig(new Clash($this->user(), $this->mixedServers()));

        $group = $this->groupByName($config, AiDomainSplit::GROUP_NAME);
        $this->assertNotNull($group, 'AI split group must exist');
        $this->assertSame('url-test', $group['type']);
        $this->assertSame(self::CLEAN, $group['proxies']);

        $this->assertAiRulesLead($config['rules']);
    }

    public function test_clash_meta_steers_ai_domains_to_clean_group(): void
    {
        $config = $this->clashConfig(new ClashMeta($this->user(), $this->mixedServers()));

        $group = $this->groupByName($config, AiDomainSplit::GROUP_NAME);
        $this->assertNotNull($group, 'AI split group must exist');
        $this->assertSame('url-test', $group['type']);
        $this->assertSame(self::CLEAN, $group['proxies']);

        $this->assertAiRulesLead($config['rules']);
    }

    public function test_clash_without_clean_nodes_is_unchanged(): void
    {
        $config = $this->clashConfig(new Clash($this->user(), $this->dirtyServers()));

        $this->assertNull($this->groupByName($config, AiDomainSplit::GROUP_NAME));
        foreach ($config['rules'] as $rule) {
            $this->assertStringNotContainsString(AiDomainSplit::GROUP_NAME, $rule);
        }
        // Fallback behaviour untouched: the MATCH rule still ends the list.
        $this->assertStringStartsWith('MATCH,', (string) end($config['rules']));
    }

    public function test_sing_box_steers_ai_domains_to_clean_group(): void
    {
        $config = $this->singBoxConfig($this->mixedServers());

        $ai = null;
        foreach ($config['outbounds'] as $outbound) {
            if (($outbound['tag'] ?? null) === AiDomainSplit::GROUP_NAME) {
                $ai = $outbound;
            }
        }
        $this->assertNotNull($ai, 'AI split outbound must exist');
        $this->assertSame('urltest', $ai['type']);
        $this->assertSame(self::CLEAN, $ai['outbounds']);

        $rules = $config['route']['rules'];
        $aiIndexes = [];
        $geositeIndex = null;
        foreach ($rules as $i => $rule) {
            if (($rule['outbound'] ?? null) === AiDomainSplit::GROUP_NAME) {
                $aiIndexes[] = $i;
            }
            if (isset($rule['rule_set'])) {
                $geositeIndex = $i;
            }
        }
        $this->assertCount(2, $aiIndexes, 'expected exact-domain and suffix AI rules');
        $this->assertContains('gemini.google.com', $rules[$aiIndexes[0]]['domain']);
        $this->assertContains('oauthaccountmanager.googleapis.com', $rules[$aiIndexes[0]]['domain']);
        $this->assertContains('openai.com', $rules[$aiIndexes[1]]['domain_suffix']);
        $this->assertContains('anthropic.com', $rules[$aiIndexes[1]]['domain_suffix']);
        // AI rules must sit ahead of the generic geosite-cn direct rule.
        $this->assertNotNull($geositeIndex);
        $this->assertLessThan($geositeIndex, max($aiIndexes));

        // Non-AI routing untouched: the main selector still exists and
        // still offers the auto group, and the cn direct rule survives.
        $tags = array_column($config['outbounds'], 'tag');
        $this->assertContains('节点选择', $tags);
        $this->assertContains('自动选择', $tags);
    }

    public function test_sing_box_without_clean_nodes_is_unchanged(): void
    {
        $config = $this->singBoxConfig($this->dirtyServers());

        $tags = array_column($config['outbounds'], 'tag');
        $this->assertNotContains(AiDomainSplit::GROUP_NAME, $tags);
        foreach ($config['route']['rules'] as $rule) {
            $this->assertNotSame(AiDomainSplit::GROUP_NAME, $rule['outbound'] ?? null);
        }
        $template = json_decode(file_get_contents(resource_path('rules/default.sing-box.json')), true);
        $this->assertCount(count($template['route']['rules']), $config['route']['rules']);
    }

    /**
     * Every AI rule must be present and must precede the first generic
     * template rule; non-AI rules keep their relative order and the
     * MATCH fallback stays last.
     */
    private function assertAiRulesLead(array $rules): void
    {
        $expected = AiDomainSplit::clashRules(AiDomainSplit::GROUP_NAME);
        $this->assertCount(12, $expected);
        foreach ($expected as $rule) {
            $this->assertContains($rule, $rules);
        }

        $firstGeneric = null;
        foreach ($rules as $i => $rule) {
            if (str_starts_with($rule, 'DOMAIN-KEYWORD,admarvel,')) {
                $firstGeneric = $i;
                break;
            }
        }
        $this->assertNotNull($firstGeneric, 'template generic rules must still be present');
        foreach ($expected as $rule) {
            $this->assertLessThan($firstGeneric, array_search($rule, $rules, true), $rule);
        }

        // The pre-existing generic AI-adjacent rules are still there,
        // just shadowed by the earlier split rules.
        $genericOpenai = array_values(array_filter(
            $rules,
            fn($rule) => str_starts_with($rule, 'DOMAIN-KEYWORD,openai,')
        ));
        $this->assertNotEmpty($genericOpenai);
        $this->assertStringStartsWith('MATCH,', (string) end($rules));
    }

    private function groupByName(array $config, string $name): ?array
    {
        foreach ($config['proxy-groups'] ?? [] as $group) {
            if (($group['name'] ?? null) === $name) {
                return $group;
            }
        }
        return null;
    }

    private function clashConfig($protocol): array
    {
        $yaml = $protocol->handle()->getContent();
        return Yaml::parse($yaml);
    }

    private function singBoxConfig(array $servers): array
    {
        $content = (new SingBox($this->user(), $servers))->handle()->getContent();
        return json_decode($content, true, flags: JSON_THROW_ON_ERROR);
    }

    private function user(): array
    {
        return ['uuid' => 'test-uuid', 'u' => 0, 'd' => 0, 'transfer_enable' => 0, 'expired_at' => null];
    }

    private function mixedServers(): array
    {
        return array_map(fn($name) => $this->server($name), [...self::DIRTY, ...self::CLEAN]);
    }

    private function dirtyServers(): array
    {
        return array_map(fn($name) => $this->server($name), self::DIRTY);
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
}

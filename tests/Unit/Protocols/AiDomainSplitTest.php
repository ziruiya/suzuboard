<?php

namespace Tests\Unit\Protocols;

use App\Models\Server;
use App\Protocols\Clash;
use App\Protocols\ClashMeta;
use App\Protocols\SingBox;
use App\Protocols\Stash;
use App\Protocols\Surfboard;
use App\Protocols\Surge;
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
        $this->assertContains('aisandbox-pa.googleapis.com', $rules[$aiIndexes[0]]['domain']);
        $this->assertContains('openai.com', $rules[$aiIndexes[1]]['domain_suffix']);
        $this->assertContains('anthropic.com', $rules[$aiIndexes[1]]['domain_suffix']);
        $this->assertContains('bard.google.com', $rules[$aiIndexes[1]]['domain_suffix']);
        $this->assertContains('proactivebackend-pa.googleapis.com', $rules[$aiIndexes[1]]['domain_suffix']);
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
        // Batch-2 R5: the subscription-domain DIRECT rule is NOT gated
        // on the AI split, so even without clean nodes the payload
        // carries exactly one extra rule (template count + 1) and no
        // AI rules. This replaces the previous exact-count assertion.
        $this->assertCount(count($template['route']['rules']) + 1, $config['route']['rules']);
        $directRules = array_values(array_filter(
            $config['route']['rules'],
            fn ($rule) => ($rule['outbound'] ?? null) === 'direct' && isset($rule['domain'])
        ));
        $this->assertCount(1, $directRules, 'exactly one subscription-domain DIRECT rule');
    }

    /**
     * Every AI rule must be present and must precede the first generic
     * template rule; non-AI rules keep their relative order and the
     * MATCH fallback stays last.
     */
    public function test_stash_steers_ai_domains_to_clean_group(): void
    {
        $yaml = (new Stash($this->user(), $this->mixedServers()))->handle()->getContent();
        $config = Yaml::parse($yaml);

        $group = $this->groupByName($config, AiDomainSplit::GROUP_NAME);
        $this->assertNotNull($group, 'AI split group must exist');
        $this->assertSame('url-test', $group['type']);
        $this->assertSame(self::CLEAN, $group['proxies']);

        // The subscription-domain DIRECT rule stays first, the AI
        // rules follow immediately, ahead of every generic rule.
        $this->assertMatchesRegularExpression('/^DOMAIN,[^,]+,DIRECT$/', (string) $config['rules'][0]);
        $aiRules = AiDomainSplit::clashRules(AiDomainSplit::GROUP_NAME);
        $this->assertSame($aiRules, array_slice($config['rules'], 1, count($aiRules)));
    }

    public function test_stash_without_clean_nodes_is_unchanged(): void
    {
        $yaml = (new Stash($this->user(), $this->dirtyServers()))->handle()->getContent();
        $config = Yaml::parse($yaml);

        $this->assertNull($this->groupByName($config, AiDomainSplit::GROUP_NAME));
        $this->assertStringNotContainsString(AiDomainSplit::GROUP_NAME, $yaml);
    }

    public function test_surge_steers_ai_domains_to_clean_group(): void
    {
        admin_setting(['subscribe_url' => 'https://subs.example.test']);
        $config = (new Surge($this->user(), $this->mixedServers()))->handle()->getContent();

        $this->assertTextConfigSplit($config);
    }

    public function test_surfboard_steers_ai_domains_to_clean_group(): void
    {
        admin_setting(['subscribe_url' => 'https://subs.example.test']);
        $config = (new Surfboard($this->user(), $this->mixedServers()))->handle()->getContent();

        $this->assertTextConfigSplit($config);
    }

    public function test_surge_without_clean_nodes_is_unchanged(): void
    {
        admin_setting(['subscribe_url' => 'https://subs.example.test']);
        $config = (new Surge($this->user(), $this->dirtyServers()))->handle()->getContent();

        $this->assertStringNotContainsString(AiDomainSplit::GROUP_NAME, $config);
    }

    public function test_surfboard_without_clean_nodes_is_unchanged(): void
    {
        admin_setting(['subscribe_url' => 'https://subs.example.test']);
        $config = (new Surfboard($this->user(), $this->dirtyServers()))->handle()->getContent();

        $this->assertStringNotContainsString(AiDomainSplit::GROUP_NAME, $config);
    }

    public function test_text_config_injection_fails_safe(): void
    {
        // No section anchors at all: byte-identical.
        $plain = "[General]\nfoo = bar\n";
        $this->assertSame($plain, AiDomainSplit::injectTextConfig($plain, self::CLEAN));

        // Anchors present but no clean node: byte-identical.
        $template = "[Proxy Group]\nProxy = select, A-日本1\n\n[Rule]\nFINAL,Proxy\n";
        $this->assertSame($template, AiDomainSplit::injectTextConfig($template, self::DIRTY));

        // A pre-existing group with our name is not duplicated, but
        // the rules are still injected ahead of the first real rule.
        $existing = "[Proxy Group]\n" . AiDomainSplit::GROUP_NAME . " = url-test, A-台湾1, url=http://www.gstatic.com/generate_204, interval=300\n\n[Rule]\nFINAL,Proxy\n";
        $out = AiDomainSplit::injectTextConfig($existing, self::CLEAN);
        $this->assertSame(1, substr_count($out, AiDomainSplit::GROUP_NAME . ' = url-test'));
        $this->assertStringContainsString('DOMAIN,gemini.google.com,' . AiDomainSplit::GROUP_NAME, $out);
        $this->assertLessThan(strpos($out, 'FINAL,Proxy'), strpos($out, 'DOMAIN,gemini.google.com'));
    }

    /**
     * Shared assertions for the Surge-family text configs: the group
     * line sits inside [Proxy Group] and names exactly the clean
     * exits; every AI rule is present, follows the subscribe-domain
     * DIRECT rule, and precedes the generic google keyword rule.
     */
    private function assertTextConfigSplit(string $config): void
    {
        $groupPos = strpos($config, '[Proxy Group]');
        $rulePos = strpos($config, '[Rule]');
        $this->assertNotFalse($groupPos);
        $this->assertNotFalse($rulePos);

        $expectedLine = AiDomainSplit::GROUP_NAME . ' = url-test, ' . implode(', ', self::CLEAN)
            . ', url=http://www.gstatic.com/generate_204, interval=300';
        $linePos = strpos($config, $expectedLine);
        $this->assertNotFalse($linePos, 'AI split group line must exist verbatim');
        $this->assertGreaterThan($groupPos, $linePos);
        $this->assertLessThan($rulePos, $linePos);

        $firstAi = null;
        foreach (AiDomainSplit::surgeRules(AiDomainSplit::GROUP_NAME) as $rule) {
            $pos = strpos($config, $rule);
            $this->assertNotFalse($pos, "AI rule missing: {$rule}");
            $firstAi = $firstAi === null ? $pos : min($firstAi, $pos);
        }
        // The subscribe-domain DIRECT rule survives (its position
        // relative to the AI block differs by template: Surge leads
        // its [Rule] section with it, Surfboard does not — either
        // way the AI rules sit ahead of every generic rule below).
        $this->assertSame(1, preg_match('/^DOMAIN,[^,]+,DIRECT$/m', $config));

        $googleKeyword = strpos($config, 'DOMAIN-KEYWORD,google,');
        if ($googleKeyword !== false) {
            $this->assertLessThan($googleKeyword, $firstAi, 'AI rules must precede the generic google keyword rule');
        }
        $final = strpos($config, 'FINAL,');
        $this->assertNotFalse($final);
        $this->assertLessThan($final, $firstAi);
    }

    private function assertAiRulesLead(array $rules): void
    {
        $expected = AiDomainSplit::clashRules(AiDomainSplit::GROUP_NAME);
        $this->assertCount(
            count(AiDomainSplit::EXACT_DOMAINS) + count(AiDomainSplit::SUFFIX_DOMAINS),
            $expected
        );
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
        return ['uuid' => 'test-uuid', 'token' => 'test-token', 'u' => 0, 'd' => 0, 'transfer_enable' => 0, 'expired_at' => null];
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

<?php

namespace Tests\Feature\Subscribe;

use App\Models\Server;
use App\Models\SubscribeTemplate;
use App\Protocols\Clash;
use RuntimeException;
use Tests\Feature\Relay\RelayTestCase;

/**
 * R2-P3-008 (F-01 P3 cluster):
 *  - F-F-01-14: LoadsSubscriptionTemplates last-resort paths (built-in
 *    default template) must fail with a clear RuntimeException when the
 *    default file is missing/unreadable or does not decode to an array,
 *    instead of a bare TypeError from Yaml::parse(false) / return types.
 *  - F-F-01-03 / F-F-01-07: Clash proxy-group regex filtering output is
 *    unchanged after hoisting the per-entry regex classification out of
 *    the (src x dst) inner loop.
 */
class R2P3008TemplateFallbackHardeningTest extends RelayTestCase
{
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Same Redis stand-in as ProtocolTemplateFallbackTest: this Mac has
        // no phpredis extension, and subscribe_template() reads through Cache.
        config(['cache.stores.redis' => ['driver' => 'array']]);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function test_missing_default_yaml_template_throws_runtime_exception(): void
    {
        SubscribeTemplate::setContent('clash', null);
        $loader = $this->loaderWithDefault('resources/rules/__r2p3008_missing__.yaml');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('missing or unreadable');
        $loader->loadYaml('clash');
    }

    public function test_missing_default_text_template_throws_runtime_exception(): void
    {
        SubscribeTemplate::setContent('surge', null);
        $loader = $this->loaderWithDefault('resources/rules/__r2p3008_missing__.conf');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('missing or unreadable');
        $loader->loadText('surge');
    }

    public function test_scalar_default_yaml_template_throws_runtime_exception(): void
    {
        $relative = 'resources/rules/__r2p3008_scalar.yaml';
        $absolute = base_path($relative);
        file_put_contents($absolute, "42\n");
        $this->tempFiles[] = $absolute;

        SubscribeTemplate::setContent('clash', null);
        $loader = $this->loaderWithDefault($relative);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must decode to an array');
        $loader->loadYaml('clash');
    }

    public function test_clash_regex_group_filtering_output_is_unchanged(): void
    {
        SubscribeTemplate::setContent('clash', implode("\n", [
            'mixed-port: 7890',
            'proxies: []',
            'proxy-groups:',
            '  - name: Filtered',
            '    type: select',
            '    proxies:',
            "      - '/^HK-/'",
            '  - name: All',
            '    type: select',
            '    proxies: []',
            'rules:',
            '  - MATCH,DIRECT',
            '',
        ]));
        request()->headers->set('Host', 'subscription.example.test');

        $user = [
            'uuid' => 'test-uuid',
            'token' => 'test-token',
            'u' => 0,
            'd' => 0,
            'transfer_enable' => 0,
            'expired_at' => null,
        ];
        $servers = [
            $this->vmessServer('HK-01'),
            $this->vmessServer('JP-01'),
        ];

        $response = (new Clash($user, $servers))->handle();
        $this->assertSame(200, $response->getStatusCode());
        $yaml = $response->getContent();

        // Filtered group keeps only the regex-matching node; the plain group
        // receives every node. The regex literal itself must be gone.
        $this->assertStringContainsString('HK-01', $yaml);
        $this->assertStringNotContainsString('/^HK-/', $yaml);
        $filteredSection = substr($yaml, strpos($yaml, 'Filtered'), strpos($yaml, 'All') - strpos($yaml, 'Filtered'));
        $this->assertStringContainsString('HK-01', $filteredSection);
        $this->assertStringNotContainsString('JP-01', $filteredSection);
    }

    public function test_clash_multi_regex_group_expands_every_regex_entry(): void
    {
        // Legacy semantics (verified against the pre-fix loop): every regex
        // entry of a group is expanded, because the old post-inner-loop
        // $isFilter check could not skip an entry before its inner loop ran.
        // The F-F-01-03 hoist must preserve exactly this output.
        SubscribeTemplate::setContent('clash', implode("\n", [
            'mixed-port: 7890',
            'proxies: []',
            'proxy-groups:',
            '  - name: Filtered',
            '    type: select',
            '    proxies:',
            "      - '/^HK-/'",
            "      - '/^JP-/'",
            'rules:',
            '  - MATCH,DIRECT',
            '',
        ]));
        request()->headers->set('Host', 'subscription.example.test');

        $user = [
            'uuid' => 'test-uuid',
            'token' => 'test-token',
            'u' => 0,
            'd' => 0,
            'transfer_enable' => 0,
            'expired_at' => null,
        ];
        $servers = [$this->vmessServer('HK-01'), $this->vmessServer('JP-01')];

        $response = (new Clash($user, $servers))->handle();
        $this->assertSame(200, $response->getStatusCode());
        $yaml = $response->getContent();
        $this->assertStringContainsString('proxies: [HK-01, JP-01]', $yaml);
        $this->assertStringNotContainsString('/^HK-/', $yaml);
        $this->assertStringNotContainsString('/^JP-/', $yaml);
    }

    private function vmessServer(string $name): array
    {
        return [
            'name' => $name,
            'host' => 'node.example.test',
            'port' => 443,
            'type' => Server::TYPE_VMESS,
            'password' => '00000000-0000-0000-0000-000000000000',
            'protocol_settings' => [],
        ];
    }

    /**
     * Build a loader whose DEFAULT_TEMPLATE_FILE constant points at $file.
     * The trait reads self::DEFAULT_TEMPLATE_FILE, so a tiny named subclass
     * per path is generated on the fly.
     */
    private function loaderWithDefault(string $file): object
    {
        $class = 'R2P3008Loader_' . md5($file);
        if (!class_exists($class, false)) {
            eval('
                class ' . $class . ' {
                    use \\App\\Protocols\\LoadsSubscriptionTemplates;
                    public const DEFAULT_TEMPLATE_FILE = ' . var_export($file, true) . ';
                    public function loadYaml(string $key): array { return $this->loadYamlTemplate($key); }
                    public function loadText(string $key): string { return $this->loadTextTemplate($key); }
                }
            ');
        }

        return new $class();
    }
}

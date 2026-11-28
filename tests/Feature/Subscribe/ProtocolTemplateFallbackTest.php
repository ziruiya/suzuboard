<?php

namespace Tests\Feature\Subscribe;

use App\Models\SubscribeTemplate;
use App\Protocols\Clash;
use App\Protocols\ClashMeta;
use App\Protocols\Stash;
use App\Protocols\Surfboard;
use App\Protocols\Surge;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Relay\RelayTestCase;

class ProtocolTemplateFallbackTest extends RelayTestCase
{
    private const YAML_TEMPLATE = "mixed-port: 17890\nproxies: []\nproxy-groups: []\nrules:\n  - MATCH,DIRECT\n";
    private const YAML_EXPECTED = "mixed-port: 17890\nproxies: []\nproxy-groups: []\nrules:\n    - 'DOMAIN,subscription.example.test,DIRECT'\n    - 'MATCH,DIRECT'\n";
    private const TEXT_TEMPLATE = " \t\r\n[General]\r\n# \$subs_domain\r\n[Proxy Group]\r\nChoice = select, DIRECT\r\n\t ";
    private const TEXT_EXPECTED = " \t\r\n[General]\r\n# subscription.example.test\r\n[Proxy Group]\r\nChoice = select, DIRECT\r\n\t ";

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        request()->headers->set('Host', 'subscription.example.test');
    }

    public static function protocols(): array
    {
        return [
            'clash' => ['clash', Clash::class, 'mixed-port: 7890'],
            'clashmeta' => ['clashmeta', ClashMeta::class, 'mixed-port: 7890'],
            'stash' => ['stash', Stash::class, 'mixed-port: 7890'],
            'surge' => ['surge', Surge::class, 'doh-server = https://doh.pub/dns-query'],
            'surfboard' => ['surfboard', Surfboard::class, 'tls-provider = default'],
        ];
    }

    public static function invalidTemplates(): iterable
    {
        foreach (self::protocols() as $key => [$template, $protocol, $marker]) {
            if (in_array($key, ['clash', 'clashmeta', 'stash'], true)) {
                yield "$key invalid YAML" => [$template, $protocol, $marker, 'rules: [', 'Malformed inline YAML string'];
                yield "$key scalar YAML" => [$template, $protocol, $marker, '42', 'YAML template must decode to an array'];
            } else {
                yield "$key empty text" => [$template, $protocol, $marker, '', 'Template is empty after trimming'];
                yield "$key whitespace text" => [$template, $protocol, $marker, " \t\r\n", 'Template is empty after trimming'];
            }
        }
    }

    public static function customTemplates(): iterable
    {
        foreach (self::protocols() as $key => [$template, $protocol]) {
            $isYaml = in_array($key, ['clash', 'clashmeta', 'stash'], true);
            yield $key => [
                $template,
                $protocol,
                $isYaml ? self::YAML_TEMPLATE : self::TEXT_TEMPLATE,
                $isYaml ? self::YAML_EXPECTED : self::TEXT_EXPECTED,
            ];
        }
    }

    #[DataProvider('protocols')]
    public function test_null_silently_selects_the_built_in_template(string $key, string $protocol, string $marker): void
    {
        SubscribeTemplate::setContent($key, null);
        Log::spy();

        $this->assertStringContainsString($marker, $this->generate($protocol));
        $this->assertNull(subscribe_template($key));
        Log::shouldNotHaveReceived('warning');
    }

    #[DataProvider('invalidTemplates')]
    public function test_invalid_template_warns_and_uses_the_built_in_template(
        string $key,
        string $protocol,
        string $marker,
        string $invalid,
        string $reason,
    ): void {
        SubscribeTemplate::setContent($key, $invalid);
        Log::spy();

        $this->assertStringContainsString($marker, $this->generate($protocol));
        $this->assertSame($invalid, subscribe_template($key));
        Log::shouldHaveReceived('warning')->once();
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context): bool =>
                $message === 'Invalid subscription template; using built-in default'
                && ($context['template'] ?? null) === $key
                && str_contains($context['reason'] ?? '', $reason)
        );
    }

    #[DataProvider('customTemplates')]
    public function test_custom_template_keeps_its_baseline_output(
        string $key,
        string $protocol,
        string $custom,
        string $expected,
    ): void {
        SubscribeTemplate::setContent($key, $custom);
        Log::spy();

        $this->assertSame($expected, $this->generate($protocol));
        Log::shouldNotHaveReceived('warning');
    }

    private function generate(string $protocol): string
    {
        $user = [
            'uuid' => 'test-uuid',
            'token' => 'test-token',
            'u' => 0,
            'd' => 0,
            'transfer_enable' => 0,
            'expired_at' => null,
        ];

        $response = (new $protocol($user, []))->handle();
        $this->assertSame(200, $response->getStatusCode());

        return $response->getContent();
    }
}

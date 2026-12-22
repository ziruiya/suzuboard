<?php

namespace Tests\Feature\Subscribe;

use App\Models\SubscribeTemplate;
use App\Protocols\Clash;
use App\Protocols\ClashMeta;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Relay\RelayTestCase;

/**
 * R2-P2-006 (F-F-01-01 / F-F-01-05): a stored Clash/ClashMeta template
 * that decodes to an array but lacks the proxies / proxy-groups / rules
 * keys (or has groups without a proxies key) must still produce a
 * subscription instead of warnings / a TypeError.
 */
class R2P2006TemplateMissingKeysTest extends RelayTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        request()->headers->set('Host', 'subscription.example.test');
    }

    public static function templates(): iterable
    {
        yield 'only port' => ["mixed-port: 17890\n"];
        yield 'no rules key' => ["proxies: []\nproxy-groups: []\n"];
        yield 'group without proxies key' => ["proxies: []\nproxy-groups:\n  - name: EmptyGroup\nrules: []\n"];
        yield 'scalar group entry' => ["proxies: []\nproxy-groups:\n  - justastring\nrules: []\n"];
        yield 'null sections' => ["proxies: ~\nproxy-groups: ~\nrules: ~\n"];
    }

    #[DataProvider('templates')]
    public function test_clash_handles_template_with_missing_keys(string $template): void
    {
        SubscribeTemplate::setContent('clash', $template);
        $response = (new Clash($this->user(), []))->handle();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('DOMAIN,subscription.example.test,DIRECT', $response->getContent());
    }

    #[DataProvider('templates')]
    public function test_clashmeta_handles_template_with_missing_keys(string $template): void
    {
        SubscribeTemplate::setContent('clashmeta', $template);
        $response = (new ClashMeta($this->user(), []))->handle();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('DOMAIN,subscription.example.test,DIRECT', $response->getContent());
    }

    private function user(): array
    {
        return [
            'uuid' => 'test-uuid',
            'token' => 'test-token',
            'u' => 0,
            'd' => 0,
            'transfer_enable' => 0,
            'expired_at' => null,
        ];
    }
}

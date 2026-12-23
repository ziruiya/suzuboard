<?php

namespace Tests\Feature\Subscribe;

use App\Protocols\Surfboard;
use App\Protocols\Surge;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Relay\RelayTestCase;

class R2P3010HandleHeadersTest extends RelayTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));
        // Same environmental workaround as AuditTailFixesTest: the
        // Setting singleton and SubscribeTemplate hardcode the redis
        // cache store, which does not exist in the test environment.
        config()->set('cache.stores.redis', ['driver' => 'array']);
        Cache::forgetDriver('redis');
        app()->forgetInstance(\App\Support\Setting::class);
        admin_setting(['subscribe_url' => 'https://subs.example.test']);
    }

    private function user(int $u, int $d, int $transferEnable): array
    {
        return [
            'uuid' => 'test-uuid',
            'token' => 'test-token',
            'u' => $u,
            'd' => $d,
            'transfer_enable' => $transferEnable,
            'expired_at' => null,
        ];
    }

    // F-F-03-15: Surfboard handle() sets the same content-type as its
    // Surge sibling.
    public function test_surfboard_handle_sets_octet_stream_content_type(): void
    {
        $response = (new Surfboard($this->user(0, 0, 0), []))->handle();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/octet-stream', $response->headers->get('content-type'));
    }

    public function test_surge_handle_keeps_octet_stream_content_type(): void
    {
        $response = (new Surge($this->user(0, 0, 0), []))->handle();
        $this->assertSame('application/octet-stream', $response->headers->get('content-type'));
    }

    // F-F-03-14 / F-F-03-46: an over-quota user sees 0 remaining
    // traffic in the subscribe info line, never a negative number.
    public function test_surfboard_handle_clamps_negative_remaining_traffic(): void
    {
        $gb = 1024 * 1024 * 1024;
        $content = (new Surfboard($this->user(2 * $gb, 0, $gb), []))->handle()->getContent();
        $this->assertStringContainsString('剩余流量：0GB', $content);
        $this->assertStringNotContainsString('剩余流量：-', $content);
    }

    public function test_surge_handle_clamps_negative_remaining_traffic(): void
    {
        $gb = 1024 * 1024 * 1024;
        $content = (new Surge($this->user(2 * $gb, 0, $gb), []))->handle()->getContent();
        $this->assertStringContainsString('剩余流量：0GB', $content);
        $this->assertStringNotContainsString('剩余流量：-', $content);
    }

    public function test_surfboard_handle_keeps_positive_remaining_traffic(): void
    {
        $gb = 1024 * 1024 * 1024;
        $content = (new Surfboard($this->user($gb, 0, 3 * $gb), []))->handle()->getContent();
        $this->assertStringContainsString('剩余流量：2GB', $content);
    }
}

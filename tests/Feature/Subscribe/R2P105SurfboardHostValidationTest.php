<?php

namespace Tests\Feature\Subscribe;

use App\Protocols\Surfboard;
use Tests\Feature\Relay\RelayTestCase;

/**
 * R2-P1-05 (F-F-03-01): Surfboard must apply the same FIX-P11 Host
 * validation as Surge - a malformed Host (comma / newline injection)
 * must never reach the outbound config; it falls back to the trusted
 * subscribe link's host.
 */
class R2P105SurfboardHostValidationTest extends RelayTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        admin_setting(['subscribe_url' => 'https://subs.example.test']);
    }

    private function generate(): string
    {
        $user = [
            'uuid' => 'test-uuid',
            'token' => 'test-token',
            'u' => 0,
            'd' => 0,
            'transfer_enable' => 0,
            'expired_at' => null,
        ];
        $response = (new Surfboard($user, []))->handle();
        $this->assertSame(200, $response->getStatusCode());
        return $response->getContent();
    }

    public function test_comma_newline_host_injection_is_blocked(): void
    {
        request()->headers->set('Host', "evil.example.com,PROXY\nINJECTED,evil2.example.com,DIRECT");
        try {
            $content = $this->generate();
        } catch (\Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException $e) {
            // Fail-closed before any config is emitted: Symfony's Host
            // check inside Helper::getSubscribeUrl() (route generation)
            // rejects comma/newline hosts - the same behaviour Surge
            // exhibits, since both call getSubscribeUrl() first.
            $this->addToAssertionCount(1);
            return;
        }
        $this->assertStringNotContainsString('evil.example.com', $content);
        $this->assertStringNotContainsString('INJECTED', $content);
        $this->assertStringContainsString('DOMAIN,subs.example.test,DIRECT', $content);
    }

    public function test_malformed_host_falls_back_to_trusted_domain(): void
    {
        request()->headers->set('Host', 'bad_host.example.com');
        $content = $this->generate();
        $this->assertStringNotContainsString('bad_host.example.com', $content);
        $this->assertStringContainsString('DOMAIN,subs.example.test,DIRECT', $content);
    }

    public function test_wellformed_host_still_used_for_direct_rule(): void
    {
        request()->headers->set('Host', 'subscription.example.test');
        $content = $this->generate();
        $this->assertStringContainsString('DOMAIN,subscription.example.test,DIRECT', $content);
        $this->assertStringContainsString('https://subs.example.test', $content);
    }
}

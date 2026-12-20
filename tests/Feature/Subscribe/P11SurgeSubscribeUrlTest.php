<?php

namespace Tests\Feature\Subscribe;

use App\Protocols\Surge;
use Tests\Feature\Relay\RelayTestCase;

/**
 * FIX-P11 (F-F-03-53): the Surge token-bearing subscribe link must
 * never be built from the request Host header.
 */
class P11SurgeSubscribeUrlTest extends RelayTestCase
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
        $response = (new Surge($user, []))->handle();
        $this->assertSame(200, $response->getStatusCode());
        return $response->getContent();
    }

    public function test_subscribe_link_ignores_attacker_host_header(): void
    {
        request()->headers->set('Host', 'evil.example.com');
        $content = $this->generate();
        // The token-bearing link must not point at the attacker host
        // (the host may still appear in the DOMAIN direct rule, like
        // every other protocol exporter - it carries no token there).
        $this->assertStringNotContainsString('https://evil.example.com', $content);
        $this->assertDoesNotMatchRegularExpression('/MANAGED-CONFIG [^ ]*evil\.example\.com/', $content);
        // The managed-config link still carries the token path, on the
        // configured subscribe base.
        $this->assertMatchesRegularExpression('/#!MANAGED-CONFIG https:\/\/subs\.example\.test\/\S*test-token/', $content);
    }

    public function test_malformed_host_falls_back_to_trusted_domain(): void
    {
        // Underscore is not a valid hostname character for the DOMAIN
        // rule; the raw Host must not be copied into the config.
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

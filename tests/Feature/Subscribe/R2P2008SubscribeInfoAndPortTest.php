<?php

namespace Tests\Feature\Subscribe;

use App\Protocols\Surfboard;
use App\Protocols\Surge;
use Tests\Feature\Relay\RelayTestCase;

/**
 * R2-P2-008 regression coverage for the handle()-level findings:
 *  - F-F-03-20: a Host with a syntactically valid but out-of-range port
 *    (>65535) must fall back to the trusted subscribe host in Surge.
 *  - F-F-03-13 / F-F-03-45: the admin-controlled app name must not be
 *    able to break the SubscribeInfo line (comma) or inject a new line
 *    (CR/LF) in either Surfboard or Surge output.
 */
class R2P2008SubscribeInfoAndPortTest extends RelayTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        admin_setting(['subscribe_url' => 'https://subs.example.test']);
    }

    private function generate(string $protocolClass): string
    {
        $user = [
            'uuid' => 'test-uuid',
            'token' => 'test-token',
            'u' => 0,
            'd' => 0,
            'transfer_enable' => 0,
            'expired_at' => null,
        ];
        $response = (new $protocolClass($user, []))->handle();
        $this->assertSame(200, $response->getStatusCode());
        return $response->getContent();
    }

    public function test_surge_out_of_range_port_falls_back_to_trusted_domain(): void
    {
        request()->headers->set('Host', 'subscription.example.test:99999');
        $content = $this->generate(Surge::class);
        $this->assertStringNotContainsString('99999', $content);
        $this->assertStringContainsString('DOMAIN,subs.example.test,DIRECT', $content);
    }

    public function test_surge_valid_port_still_used_for_direct_rule(): void
    {
        request()->headers->set('Host', 'subscription.example.test:8443');
        $content = $this->generate(Surge::class);
        $this->assertStringContainsString('DOMAIN,subscription.example.test:8443,DIRECT', $content);
    }

    public function test_app_name_cannot_break_subscribe_info_line(): void
    {
        admin_setting(['app_name' => "Evil,Name\nFakeLine"]);
        foreach ([Surge::class, Surfboard::class] as $cls) {
            $content = $this->generate($cls);
            $this->assertStringNotContainsString('Evil,Name', $content, $cls);
            $this->assertStringNotContainsString("\nFakeLine", $content, $cls);
            $this->assertStringContainsString('title=EvilNameFakeLine订阅信息', $content, $cls);
        }
    }
}

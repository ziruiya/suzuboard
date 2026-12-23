<?php

namespace Tests\Feature\Subscribe;

use App\Models\Server;
use App\Protocols\Shadowrocket;
use App\Protocols\Shadowsocks;
use Tests\TestCase;

class R2P3009SubscriptionUserinfoTest extends TestCase
{
    // F-F-02-18: Shadowsocks (SIP008) response carries subscription-userinfo.
    // F-F-02-16: bytes_remaining is clamped at zero when the user is over quota.
    public function test_shadowsocks_handle_emits_userinfo_header_and_clamps_remaining(): void
    {
        $user = ['uuid' => 'u-1', 'u' => 900, 'd' => 200, 'transfer_enable' => 1000, 'expired_at' => 1893456000];
        $response = (new Shadowsocks($user, [$this->ssServer()]))->handle();

        $this->assertSame(
            'upload=900; download=200; total=1000; expire=1893456000',
            $response->headers->get('subscription-userinfo')
        );
        $data = json_decode($response->getContent(), true);
        $this->assertSame(1100, $data['bytes_used']);
        $this->assertSame(0, $data['bytes_remaining']);
        $this->assertCount(1, $data['servers']);
    }

    public function test_shadowsocks_handle_under_quota_remaining_unchanged(): void
    {
        $user = ['uuid' => 'u-1', 'u' => 100, 'd' => 50, 'transfer_enable' => 1000, 'expired_at' => null];
        $response = (new Shadowsocks($user, [$this->ssServer()]))->handle();
        $data = json_decode($response->getContent(), true);
        $this->assertSame(150, $data['bytes_used']);
        $this->assertSame(850, $data['bytes_remaining']);
    }

    // F-F-02-13: Shadowrocket response carries subscription-userinfo
    // (the STATUS pseudo-node line stays as-is).
    public function test_shadowrocket_handle_emits_userinfo_header_and_keeps_status_line(): void
    {
        $user = ['uuid' => 'u-1', 'u' => 900, 'd' => 200, 'transfer_enable' => 1000, 'expired_at' => 1893456000];
        $response = (new Shadowrocket($user, []))->handle();

        $this->assertSame(
            'upload=900; download=200; total=1000; expire=1893456000',
            $response->headers->get('subscription-userinfo')
        );
        $this->assertStringContainsString('STATUS=', base64_decode($response->getContent()));
    }

    private function ssServer(): array
    {
        return [
            'id' => 1, 'name' => 'Node', 'host' => 'node.example.test', 'port' => 8388,
            'type' => Server::TYPE_SHADOWSOCKS, 'password' => 'pw',
            'protocol_settings' => ['cipher' => 'aes-256-gcm'],
        ];
    }
}

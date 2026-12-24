<?php

namespace Tests\Unit;

use App\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Tests\TestCase;

class TrustProxiesChainTest extends TestCase
{
    private function resolveIp(string $peer, ?string $xff = null): string
    {
        $server = ['REMOTE_ADDR' => $peer];
        if ($xff !== null) {
            $server['HTTP_X_FORWARDED_FOR'] = $xff;
        }

        $request = Request::create('/', 'GET', [], [], [], $server);
        $previous = Request::getTrustedProxies();
        $headers = Request::getTrustedHeaderSet();
        try {
            return (new TrustProxies())->handle($request, fn (Request $request) => $request->ip());
        } finally {
            Request::setTrustedProxies($previous, $headers);
        }
    }

    public function test_bunny_then_cloudflare(): void
    {
        // DB-06 golden: first Bunny range in config/trustedproxy-bunny.php as
        // generated 2026-12-15 is 5.9.71.119/32. Pin the literal so a wrong or
        // reordered config head fails instead of being read back as oracle.
        $edge = '5.9.71.119';
        $this->assertSame('5.9.71.119/32', (require config_path('trustedproxy-bunny.php'))[0]);
        $this->assertSame('192.0.2.1', $this->resolveIp('173.245.48.1', "192.0.2.1, $edge"));
    }

    public function test_cloudflare(): void
    {
        $this->assertSame('192.0.2.1', $this->resolveIp('173.245.48.1', '192.0.2.1'));
    }

    public function test_untrusted_peer_cannot_forge_forwarded_for(): void
    {
        foreach (['10.0.0.5', '173.245.48.1'] as $xff) {
            $this->assertSame('203.0.113.9', $this->resolveIp('203.0.113.9', $xff));
        }
    }

    public function test_direct_callback(): void
    {
        $this->assertSame('198.51.100.23', $this->resolveIp('198.51.100.23'));
    }

    public function test_ipv6_client_ip_forwarded_by_a_trusted_peer(): void
    {
        // F-TP-26-33: an IPv6 client entry in XFF must survive the walk.
        $this->assertSame('2001:db8::1', $this->resolveIp('173.245.48.1', '2001:db8::1'));
    }

    public function test_ipv6_peer_is_not_a_trusted_proxy(): void
    {
        // F-TP-26-33: no IPv6 range is in the trusted lists, so an IPv6
        // peer cannot speak for anyone else - its XFF is ignored.
        $this->assertSame('2001:db8::5', $this->resolveIp('2001:db8::5', '192.0.2.1'));
    }

    public function test_untrusted_hop_in_the_chain_stops_the_walk(): void
    {
        // F-TP-26-33: the chain walk stops at the first untrusted hop;
        // addresses left of it are claims, not facts.
        $this->assertSame('203.0.113.99', $this->resolveIp('173.245.48.1', '192.0.2.1, 203.0.113.99'));
    }

    public function test_forwarded_host_from_an_untrusted_peer_is_ignored(): void
    {
        // F-TP-26-33: X-Forwarded-Host is only honoured from trusted
        // proxies; a direct peer cannot rename the host.
        $request = Request::create('/', 'GET', [], [], [], [
            'REMOTE_ADDR' => '203.0.113.9',
            'HTTP_X_FORWARDED_FOR' => '192.0.2.1',
            'HTTP_X_FORWARDED_HOST' => 'evil.example.com',
            'HTTP_X_FORWARDED_PORT' => '8443',
        ]);
        $previous = Request::getTrustedProxies();
        $headers = Request::getTrustedHeaderSet();
        try {
            $host = (new TrustProxies())->handle($request, fn (Request $request) => $request->getHost());
        } finally {
            Request::setTrustedProxies($previous, $headers);
        }
        $this->assertSame('localhost', $host);
    }
}

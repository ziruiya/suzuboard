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
}

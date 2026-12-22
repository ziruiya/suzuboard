<?php

namespace Tests\Feature\Enterprise;

use App\Services\Enterprise\CloudflareEnterpriseDnsService;
use App\Services\Enterprise\EnterpriseRelayDnsService;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * DA-19 (F-P-18-14 / F-P-19-25): the two enterprise DNS services must
 * read the Cloudflare token (and, for the alias service, the zone id)
 * through config(), never env() at runtime. After `config:cache`,
 * env() outside config files returns null, so a runtime env() read
 * silently disables the alias service (permanent "pending") and makes
 * the relay service throw a false "not configured".
 *
 * These tests set ONLY the config keys (the process env carries no
 * SUZU_CF_* values under phpunit), which is exactly the production
 * config:cache situation: config values survive, runtime env() does
 * not.
 */
class EnterpriseCfConfigReadTest extends TestCase
{
    public function test_relay_dns_uses_config_token_when_no_constructor_token_given(): void
    {
        config(['suzu_endpoint.cloudflare.enterprise_api_token' => 'config-only-token']);

        Http::fake([
            '*/zones*' => Http::response(['success' => true, 'result' => [['id' => 'zone-from-config', 'name' => 'example.com']]]),
        ]);

        $dns = new EnterpriseRelayDnsService(null, 'example.com');

        $this->assertSame('zone-from-config', $dns->zoneId());
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer config-only-token'));
    }

    public function test_relay_dns_fails_closed_when_config_token_missing(): void
    {
        config(['suzu_endpoint.cloudflare.enterprise_api_token' => null]);

        $dns = new EnterpriseRelayDnsService(null, 'example.com');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SUZU_CF_API_TOKEN is not configured');

        $dns->zoneId();
    }

    public function test_enterprise_alias_uses_config_token_and_zone(): void
    {
        config([
            'suzu_endpoint.cloudflare.enterprise_api_token' => 'config-only-token',
            'suzu_endpoint.cloudflare.enterprise_zone_id' => 'zone-from-config',
        ]);

        Http::fake([
            '*/zones/zone-from-config/dns_records*' => Http::response(['success' => true, 'result' => []]),
        ]);

        $service = new CloudflareEnterpriseDnsService();

        $this->assertTrue($service->ensureAlias('alias.example.com', 'target.example.com'));
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer config-only-token')
            && str_contains($request->url(), '/zones/zone-from-config/dns_records'));
    }

    public function test_enterprise_alias_stays_pending_when_config_missing(): void
    {
        config([
            'suzu_endpoint.cloudflare.enterprise_api_token' => null,
            'suzu_endpoint.cloudflare.enterprise_zone_id' => null,
        ]);

        Http::fake();

        $service = new CloudflareEnterpriseDnsService();

        $this->assertFalse($service->ensureAlias('alias.example.com', 'target.example.com'));
        Http::assertNothingSent();
    }
}

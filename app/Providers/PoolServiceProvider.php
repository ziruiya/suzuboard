<?php
namespace App\Providers;
use App\Services\Pool\Dns\CloudflareDnsProvisioner;
use App\Services\Pool\DnsProvisioner;
use App\Services\Pool\NullDnsProvisioner;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

/**
 * Pool registry wiring (Filing-13, chief review: fail-closed).
 *
 * DnsProvisioner resolves ONLY on an explicit pool.dns.provider
 * binding (config/pool.php 'dns.provider', env POOL_DNS_PROVIDER):
 *  - 'cloudflare' -> the production CloudflareDnsProvisioner;
 *  - 'null'       -> NullDnsProvisioner, an explicit opt-in for tests
 *                    and pre-production drills only.
 * Anything else (including "not configured") throws: silently
 * falling back to the no-op provisioner would mint labels with no
 * real DNS record behind them.
 */
class PoolServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(DnsProvisioner::class, function ($app) {
            return match (config('pool.dns.provider')) {
                'cloudflare' => $app->make(CloudflareDnsProvisioner::class),
                'null' => $app->make(NullDnsProvisioner::class),
                default => throw new RuntimeException(
                    'DnsProvisioner is not bound: set POOL_DNS_PROVIDER explicitly '
                    . '(cloudflare for production, null for tests/drills only). Refusing to default to a silent no-op.'
                ),
            };
        });
    }
}

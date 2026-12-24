<?php

namespace App\Services\Pool;

use App\Models\PoolLabel;
use App\Models\PoolParentDomain;
use RuntimeException;

/**
 * No-op provisioner for tests and pre-S5 environments: records a
 * clearly-marked local reference and performs no external DNS writes.
 */
final class NullDnsProvisioner implements DnsProvisioner
{
    public function createRecord(PoolParentDomain $domain, string $label): string
    {
        $this->assertNotProduction();
        return 'null-dns:' . $domain->domain . ':' . $label;
    }

    public function deleteRecord(PoolLabel $label): void
    {
        $this->assertNotProduction();
        // Nothing external exists to delete.
    }

    /**
     * F-P-28-07: this no-op must never silently "succeed" in
     * production — a misbound container would mint labels whose DNS
     * records do not exist while the registry shows them minted.
     * The provider binding already refuses an unconfigured default;
     * this is the in-class guard for an explicit 'null' binding
     * leaking into a production environment.
     */
    private function assertNotProduction(): void
    {
        $env = null;
        if (function_exists('app')) {
            try {
                $env = app()->environment();
            } catch (\Throwable) {
                $env = null; // No application instance (plain unit tests).
            }
        }
        if ($env === 'production') {
            throw new RuntimeException(
                'NullDnsProvisioner must not be used in production: it records a local null-dns: reference and creates no external DNS record.'
            );
        }
    }
}

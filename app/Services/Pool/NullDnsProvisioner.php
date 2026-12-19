<?php

namespace App\Services\Pool;

use App\Models\PoolLabel;
use App\Models\PoolParentDomain;

/**
 * No-op provisioner for tests and pre-S5 environments: records a
 * clearly-marked local reference and performs no external DNS writes.
 */
final class NullDnsProvisioner implements DnsProvisioner
{
    public function createRecord(PoolParentDomain $domain, string $label): string
    {
        return 'null-dns:' . $domain->domain . ':' . $label;
    }

    public function deleteRecord(PoolLabel $label): void
    {
        // Nothing external exists to delete.
    }
}

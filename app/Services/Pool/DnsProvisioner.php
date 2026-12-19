<?php

namespace App\Services\Pool;

use App\Models\PoolLabel;
use App\Models\PoolParentDomain;

/**
 * Per-label DNS provisioning boundary.
 *
 * The verdict mandates one individual DNS record per label (no
 * wildcard DNS; unregistered labels must be NXDOMAIN). S2 defines this
 * interface and the registry bookkeeping only; the production
 * implementation against the real DNS hosts is wired in S5 when the
 * parent domains are purchased and their DNS hosting is placed.
 */
interface DnsProvisioner
{
    /**
     * Create the label's individual record under the parent domain.
     * Returns the provider-side record reference stored on the label.
     */
    public function createRecord(PoolParentDomain $domain, string $label): string;

    /** Remove the label's record (retirement path). */
    public function deleteRecord(PoolLabel $label): void;
}

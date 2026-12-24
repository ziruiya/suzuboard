<?php

namespace Tests\Feature\Enterprise;

use App\Models\EnterpriseInventoryAlert;
use App\Models\EnterpriseInventoryLog;

/**
 * F-TP-05-16: the shared fixture's fake DNS service must be able to
 * fail, so the builder's DNS-failure path is reachable. Production
 * behaviour on ensureAlias() === false is NOT fail-closed: the builder
 * raises a DNS_ALIAS_PENDING alert and logs kit.dns_pending, then
 * continues (pinned here as the current contract).
 */
class EnterpriseDnsAliasFailureTest extends EnterpriseTestCase
{
    public function test_dns_alias_failure_raises_pending_alert_and_logs(): void
    {
        $this->dnsState->succeeds = false;

        $kit = $this->buildReadyKit();

        $this->assertTrue(
            EnterpriseInventoryAlert::where('kit_id', $kit->id)
                ->where('alert_type', EnterpriseInventoryAlert::TYPE_DNS_ALIAS_PENDING)
                ->exists(),
            'a failed ensureAlias must raise the pending-DNS alert'
        );
        $this->assertTrue(
            EnterpriseInventoryLog::where('kit_id', $kit->id)->where('event', 'kit.dns_pending')->exists(),
            'a failed ensureAlias must leave the kit.dns_pending log trace'
        );
    }

    public function test_dns_alias_success_leaves_no_pending_alert(): void
    {
        $kit = $this->buildReadyKit();

        $this->assertFalse(
            EnterpriseInventoryAlert::where('kit_id', $kit->id)
                ->where('alert_type', EnterpriseInventoryAlert::TYPE_DNS_ALIAS_PENDING)
                ->exists()
        );
    }
}

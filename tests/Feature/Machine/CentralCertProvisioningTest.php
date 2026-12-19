<?php

namespace Tests\Feature\Machine;

use App\Models\MachineFulfillment;
use App\Models\Server;

/**
 * BF-B at the real provisioning call site: with central issuance
 * enabled, a newly provisioned dedicated machine's TLS nodes are
 * created centrally managed and credential-free, and the delivery
 * gate (CertCredentialReference::isComplete) still passes them —
 * the agent self-issues the IP certificate via HTTP-01, a flow
 * that involves no DNS-01 credential at all. With the switch off,
 * provisioning keeps producing the legacy D-P1-03 minted shape.
 */
class CentralCertProvisioningTest extends MachineTestCase
{
    public function test_central_enabled_provisions_credential_free_nodes_and_delivers(): void
    {
        config()->set('suzu_endpoint.cloudflare.central_cert.enabled', true);

        $f = $this->deliverFor($this->makeUser());
        $this->assertSame(MachineFulfillment::STATUS_DELIVERED, $f->status);

        foreach (['ss1' => $f->ss1_server_id, 'sw1' => $f->sw1_server_id] as $role => $serverId) {
            $cert = Server::findOrFail($serverId)->cert_config;
            $this->assertSame('central', $cert['managed_by'] ?? null, $role);
            $this->assertSame('http', $cert['cert_mode'], $role . ': IP placeholder self-issues via HTTP-01');
            $this->assertArrayNotHasKey('dns_env', $cert, $role);
            $this->assertArrayNotHasKey('dns_provider', $cert, $role);
            $this->assertStringNotContainsString('dns_env', (string) json_encode($cert), $role);
        }
        // The Reality node never had a cert_config and still doesn't.
        $this->assertNull(Server::findOrFail($f->reality_server_id)->cert_config);
    }

    public function test_central_disabled_keeps_legacy_minted_shape(): void
    {
        config()->set('suzu_endpoint.cloudflare.central_cert.enabled', false);

        $f = $this->deliverFor($this->makeUser());
        $this->assertSame(MachineFulfillment::STATUS_DELIVERED, $f->status);

        $cert = Server::findOrFail($f->ss1_server_id)->cert_config;
        $this->assertSame('dns', $cert['cert_mode']);
        $this->assertNotEmpty($cert['dns_env']['CLOUDFLARE_DNS_API_TOKEN']);
        $this->assertArrayNotHasKey('managed_by', $cert);
    }
}

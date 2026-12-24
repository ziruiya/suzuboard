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
 * provisioning keeps producing the legacy D-P1-03 dns shape, but
 * an IP placeholder resolves to no zone (F-P-17-25: no fleet
 * fallback), so the node is issued WITHOUT dns_env and parks at
 * VERIFY_FAILED until ops seeds a per-node credential.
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

    public function test_central_disabled_ip_node_is_fail_closed_until_ops_seeds(): void
    {
        config()->set('suzu_endpoint.cloudflare.central_cert.enabled', false);

        // Provision WITHOUT the ops seeding deliverFor() performs:
        // the legacy shape is issued, but an IP placeholder resolves
        // to no zone, so no token can be minted for it (F-P-17-25).
        $f = $this->provisionFor($this->makeUser());

        $cert = Server::findOrFail($f->ss1_server_id)->cert_config;
        $this->assertSame('dns', $cert['cert_mode']);
        $this->assertArrayNotHasKey('dns_env', $cert);
        $this->assertArrayNotHasKey('managed_by', $cert);

        // The delivery gate parks the unseeded node, exactly as the
        // D-P1-03 file-head contract prescribes.
        $this->service()->tick();
        $this->assertSame(MachineFulfillment::STATUS_VERIFY_FAILED, $f->fresh()->status);

        // Once ops seeds a per-node credential, delivery completes
        // with the seeded credential in place.
        $this->seedOpsCredentialsFor($f->fresh());
        $this->service()->retryVerify($f->fresh());
        $f = $f->fresh();
        $this->assertSame(MachineFulfillment::STATUS_DELIVERED, $f->status);

        // F-TP-09-01/02: the disabled shape must hold for BOTH TLS
        // nodes, and each node's token must be its own ops-seeded token
        // (D-P1-03 seedOpsCredentialsFor), not any non-empty or
        // fleet-shared string.
        $tokens = [];
        foreach (['ss1' => $f->ss1_server_id, 'sw1' => $f->sw1_server_id] as $role => $serverId) {
            $cert = Server::findOrFail($serverId)->cert_config;
            $this->assertSame('dns', $cert['cert_mode'], $role);
            $token = $cert['dns_env']['CLOUDFLARE_DNS_API_TOKEN'] ?? null;
            $this->assertSame('seeded-for-' . $serverId, $token, $role . ': token must be the per-node seeded token');
            $this->assertArrayNotHasKey('managed_by', $cert, $role);
            $tokens[$role] = $token;
        }
        $this->assertNotSame($tokens['ss1'], $tokens['sw1'], 'each node carries its own seeded token');
    }
}

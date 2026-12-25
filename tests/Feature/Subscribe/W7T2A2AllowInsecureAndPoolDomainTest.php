<?php

namespace Tests\Feature\Subscribe;

use App\Models\AdminAuditLog;
use App\Models\PoolLabel;
use App\Models\PoolParentDomain;
use App\Protocols\Surge;
use App\Services\AllowInsecureAudit;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Relay\RelayTestCase;

/**
 * wave7-t2a2-008:
 *  - allow_insecure cluster (verdict A): builds shipping an enabled node
 *    are audit-logged (queryable + countable); clean builds are not.
 *  - F-F-03-20 semantic layer: the request Host is used for the DIRECT
 *    rule only when it is in the pool registry (ACTIVE) or the admin
 *    subscribe_url list; registry faults fail open with the legacy
 *    behaviour.
 */
class W7T2A2AllowInsecureAndPoolDomainTest extends RelayTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        admin_setting(['subscribe_url' => 'https://subs.example.test']);
    }

    private function user(): array
    {
        return [
            'id' => 4242,
            'uuid' => 'test-uuid',
            'token' => 'test-token',
            'u' => 0,
            'd' => 0,
            'transfer_enable' => 0,
            'expired_at' => null,
        ];
    }

    private function trojanServer(array $settings): array
    {
        return [
            'id' => 77,
            'type' => 'trojan',
            'name' => 'node-a',
            'host' => 'node.example.test',
            'port' => 443,
            'password' => 'pw',
            'protocol_settings' => $settings,
        ];
    }

    public function test_build_with_allow_insecure_node_writes_countable_audit_row(): void
    {
        $server = $this->trojanServer(['tls_settings' => ['allow_insecure' => true]]);
        (new Surge($this->user(), [$server]))->handle();

        $rows = AdminAuditLog::where('action', AllowInsecureAudit::ACTION)->get();
        $this->assertCount(1, $rows, 'exactly one audit row per insecure build');
        $data = json_decode($rows[0]->request_data, true);
        $this->assertSame(4242, $data['user_id']);
        $this->assertSame('surge', $data['protocol']);
        $this->assertSame(1, $data['insecure_node_count']);
        $this->assertSame([['server_id' => 77, 'paths' => ['tls_settings.allow_insecure']]], $data['nodes']);
    }

    public function test_build_without_allow_insecure_writes_no_audit_row(): void
    {
        $server = $this->trojanServer(['tls_settings' => ['allow_insecure' => false]]);
        (new Surge($this->user(), [$server]))->handle();
        $this->assertSame(0, AdminAuditLog::where('action', AllowInsecureAudit::ACTION)->count());

        (new Surge($this->user(), []))->handle();
        $this->assertSame(0, AdminAuditLog::where('action', AllowInsecureAudit::ACTION)->count());
    }

    public function test_enabled_paths_covers_all_field_variants(): void
    {
        $this->assertSame(['tls.allow_insecure'], AllowInsecureAudit::enabledPaths(['protocol_settings' => ['tls' => ['allow_insecure' => true]]]));
        $this->assertSame(['reality_settings.allow_insecure'], AllowInsecureAudit::enabledPaths(['protocol_settings' => ['reality_settings' => ['allow_insecure' => 1]]]));
        $this->assertSame(['allow_insecure'], AllowInsecureAudit::enabledPaths(['protocol_settings' => ['allow_insecure' => true]]));
        $this->assertSame([], AllowInsecureAudit::enabledPaths(['protocol_settings' => ['tls_settings' => ['allow_insecure' => false]]]));
        $this->assertSame([], AllowInsecureAudit::enabledPaths([]));
    }

    private function makeActiveLabel(string $fqdn): PoolLabel
    {
        $domain = PoolParentDomain::where('domain', 'example.test')->first() ?? PoolParentDomain::create([
            'domain' => 'example.test',
            'tld' => 'test',
            'registrar' => 'RegistrarA',
            'dns_provider' => 'DnsHostA',
            'role' => PoolParentDomain::ROLE_IN_USE,
            'enabled' => true,
        ]);
        return PoolLabel::create([
            'label' => explode('.', $fqdn)[0],
            'parent_domain_id' => $domain->id,
            'fqdn' => $fqdn,
            'state' => PoolLabel::STATE_ACTIVE,
            'minted_at' => now(),
        ]);
    }

    private function generateSurge(): string
    {
        $response = (new Surge($this->user(), []))->handle();
        $this->assertSame(200, $response->getStatusCode());
        return $response->getContent();
    }

    public function test_host_in_pool_registry_is_used_for_direct_rule(): void
    {
        $this->makeActiveLabel('pool.example.test');
        request()->headers->set('Host', 'pool.example.test');
        $this->assertStringContainsString('DOMAIN,pool.example.test,DIRECT', $this->generateSurge());
    }

    public function test_host_in_admin_subscribe_list_is_used(): void
    {
        $this->makeActiveLabel('pool.example.test');
        request()->headers->set('Host', 'subs.example.test');
        $this->assertStringContainsString('DOMAIN,subs.example.test,DIRECT', $this->generateSurge());
    }

    public function test_untrusted_host_falls_back_to_trusted_subscribe_host(): void
    {
        $this->makeActiveLabel('pool.example.test');
        request()->headers->set('Host', 'evil.example.test');
        $content = $this->generateSurge();
        $this->assertStringNotContainsString('DOMAIN,evil.example.test,DIRECT', $content);
        $this->assertStringContainsString('DOMAIN,subs.example.test,DIRECT', $content);
    }

    public function test_retired_pool_label_is_not_trusted(): void
    {
        $label = $this->makeActiveLabel('pool.example.test');
        $label->update(['state' => PoolLabel::STATE_RETIRED]);
        $this->makeActiveLabel('other.example.test');
        request()->headers->set('Host', 'pool.example.test');
        $content = $this->generateSurge();
        $this->assertStringNotContainsString('DOMAIN,pool.example.test,DIRECT', $content);
        $this->assertStringContainsString('DOMAIN,subs.example.test,DIRECT', $content);
    }

    public function test_empty_registry_fails_open_to_legacy_behaviour(): void
    {
        request()->headers->set('Host', 'anything.example.test:8443');
        $this->assertStringContainsString('DOMAIN,anything.example.test:8443,DIRECT', $this->generateSurge());
    }

    public function test_unreadable_registry_fails_open_to_legacy_behaviour(): void
    {
        Schema::drop('pool_labels');
        request()->headers->set('Host', 'anything.example.test');
        $this->assertStringContainsString('DOMAIN,anything.example.test,DIRECT', $this->generateSurge());
    }
}

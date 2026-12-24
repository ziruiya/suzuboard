<?php

namespace Tests\Feature\Enterprise;

use App\Models\EnterpriseEntryBinding;
use App\Models\EnterpriseInventoryKit;
use App\Models\EnterpriseInventoryNode;
use App\Models\EnterpriseInventoryRule;
use App\Models\EnterpriseKitContractSnapshot;
use App\Models\EnterpriseLegacyEntryRule;
use App\Models\EnterpriseMigrationStep;
use App\Models\EnterprisePurpose;
use App\Models\EnterpriseRecoveryAttempt;
use App\Models\RelayRule;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\ServerMachine;
use App\Services\Enterprise\EnterpriseRelayDnsService;
use App\Services\Enterprise\EnterpriseRelayMigrationService;
use App\Services\Relay\RelayMachineService;
use App\Services\Relay\RelayRuleService;
use App\Services\Relay\RelayValidationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * ENT-R2 acceptance: capacity provisioning via the sanctioned tier path,
 * frozen node-level bindings, NODE-form relay rules (incl. the enterprise
 * stock-node target eligibility fix), APPLIED gating, legacy void ledger,
 * inventory/server/node sync with the expected-exit target untouched,
 * versioned contract snapshots, per-role A records + legacy CNAME
 * retirement, executor re-entrancy, dry-run purity, and the R3 red lines
 * (kit status / quarantine_source / recovery episodes untouched).
 */
/**
 * FIX2-F2b: missing deployment injection fails closed.
 *
 * The enterprise relay values (relay IPs, entry zone, frozen legacy
 * record-id map) are deployment-injected via env (config
 * enterprise_relay, FIX2-F2). When an injection is missing the code
 * must refuse with a clear RuntimeException instead of falling back
 * to a hard-coded operational value:
 *  - ENTERPRISE_RELAY_PRIMARY_IP missing -> primaryIp() throws;
 *  - ENTERPRISE_RELAY_ZONE missing -> zoneId() throws;
 *  - LEGACY_RECORD_IDS missing (empty map) -> the migration DNS phase
 *    refuses to delete any legacy CNAME (M-06-R1 guard behaviour).
 *
 * Fixture style mirrors EnterpriseRelayMigrationR2Test (same kit /
 * fake-Cloudflare builders); only the legacy map injection differs:
 * this suite injects an empty map.
 */
class EnterpriseMissingInjectionTest extends TestCase
{
    use RefreshDatabase;

    private const BATCH = 'ent-r2-test';
    private const LANDING_IP = '203.0.113.10';

    private ServerMachine $landing;
    private ServerMachine $primaryRelay; // fixture primary relay
    private ServerMachine $backupRelay;  // fixture backup relay
    private array $cfRecords = [];       // fake Cloudflare store, id => record
    private int $cfSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // FIX2-F2b: relay IPs and the entry zone ARE injected (the other
        // phases need them), but the legacy record-id map is deliberately
        // NOT injected: config carries an empty map, exactly as a
        // deployment that forgot ENTERPRISE_RELAY_LEGACY_RECORD_IDS_JSON.
        config(['enterprise_relay.primary_ip' => '192.0.2.21', 'enterprise_relay.backup_ip' => '192.0.2.22', 'enterprise_relay.zone_name' => 'example.com', 'enterprise_relay.legacy_record_ids' => [], 'enterprise_relay.legacy_cname_target' => 'entry.example.test']);

        $this->landing = ServerMachine::create([
            'name' => 'JP-LANDING-1', 'token' => Str::random(40), 'is_active' => true,
            'role' => ServerMachine::ROLE_LANDING,
        ]);
        $this->landing->forceFill(['public_address' => self::LANDING_IP])->save();

        $this->primaryRelay = $this->makeRelayMachine(EnterpriseRelayMigrationService::PRIMARY_MACHINE_ID, 'RelayVendorA HK relay');
        $this->backupRelay = $this->makeRelayMachine(EnterpriseRelayMigrationService::BACKUP_MACHINE_ID, 'RelayVendorB HK relay');

        $this->makeEntKit(1, 'JP_TIKTOK', 'ent-jp-tiktok-001.example.com', 8501, 10101);
        $this->makeEntKit(19, 'JP_TRADE', 'ent-jp-trade-001.example.com', 8507, 10113);

        $this->fakeCloudflare();
        $this->app->instance(EnterpriseRelayDnsService::class, new EnterpriseRelayDnsService('test-token', 'example.com'));
    }

    private function makeRelayMachine(int $id, string $name): ServerMachine
    {
        $machine = new ServerMachine();
        $machine->forceFill([
            'id' => $id, 'name' => $name, 'token' => Str::random(40), 'is_active' => true,
            'role' => ServerMachine::ROLE_RELAY, 'relay_tier' => 'small',
        ])->save();
        return app(RelayMachineService::class)->enable($machine->fresh());
    }

    private function realitySettings(): array
    {
        return [
            'tls' => 2, 'flow' => 'xtls-rprx-vision', 'network' => 'tcp', 'network_settings' => null,
            'tls_settings' => ['server_name' => null, 'allow_insecure' => false],
            'reality_settings' => [
                'server_name' => 'www.icloud.com', 'server_port' => '443',
                'public_key' => 'DUMMY-REALITY-PUBLIC-KEY-FOR-TESTS-ONLY-000',
                'private_key' => 'DUMMY-PRIVATE-KEY-FOR-TESTS-ONLY-0000000000', 'short_id' => '00000000',
                'allow_insecure' => false,
            ],
            'utls' => ['enabled' => true, 'fingerprint' => 'chrome'],
            'multiplex' => ['enabled' => false], 'encryption' => null,
        ];
    }

    private function sw1Settings(string $alias): array
    {
        return [
            'tls' => 1, 'flow' => null, 'network' => 'ws',
            'network_settings' => ['path' => '/SuzuWebSocket', 'headers' => ['Host' => $alias]],
            'tls_settings' => ['server_name' => $alias, 'allow_insecure' => false],
            'utls' => ['enabled' => true, 'fingerprint' => 'chrome'],
            'multiplex' => ['enabled' => false], 'encryption' => null,
        ];
    }

    /** One quarantined kit in exact production shape (shared base alias, csmzzmb rules IN_USE, v1 snapshots). */
    private function makeEntKit(int $kitId, string $purposeCode, string $baseAlias, int $landingBase, int $entryBase): EnterpriseInventoryKit
    {
        $purpose = EnterprisePurpose::where('code', $purposeCode)->firstOrFail();
        $purpose->forceFill([
            'machine_id' => $this->landing->id,
            'entry_provider' => EnterprisePurpose::PROVIDER_CSMZZMB,
            'entry_host' => 'entry.example.test',
            'dns_alias_suffix' => 'example.com',
        ])->save();

        $group = new ServerGroup();
        $group->name = '企业库存组-' . $kitId;
        $group->save();

        $kit = new EnterpriseInventoryKit();
        $kit->forceFill([
            'id' => $kitId, 'purpose_id' => $purpose->id, 'stock_group_id' => $group->id,
            'sequence' => 1, 'status' => EnterpriseInventoryKit::STATUS_QUARANTINED,
            'current_contract_version' => 1,
        ])->save();

        $isSw1 = $purpose->protocol === EnterprisePurpose::PROTOCOL_SW1;
        foreach ([EnterpriseInventoryNode::ROLE_PRIMARY, EnterpriseInventoryNode::ROLE_BACKUP] as $i => $role) {
            $server = Server::create([
                'name' => '[STOCK] kit' . $kitId . ' ' . $role,
                'type' => Server::TYPE_VLESS,
                'host' => $baseAlias,
                'port' => (string) ($entryBase + $i),
                'server_port' => $landingBase + $i,
                'group_ids' => [(string) $group->id],
                'show' => false, 'enabled' => true,
                'machine_id' => $this->landing->id,
                'rate' => 1, 'sort' => 300 + $kitId,
                'protocol_settings' => $isSw1 ? $this->sw1Settings($baseAlias) : $this->realitySettings(),
                'cert_config' => $isSw1 ? ['cert_mode' => 'dns', 'domain' => $baseAlias, 'dns_provider' => 'cloudflare'] : null,
            ]);
            EnterpriseInventoryNode::create([
                'kit_id' => $kitId, 'server_id' => $server->id, 'node_role' => $role,
                'port' => $entryBase + $i, 'landing_port' => $landingBase + $i, 'dns_alias' => $baseAlias,
            ]);
            EnterpriseInventoryRule::create([
                'purpose_id' => $purpose->id, 'kit_id' => $kitId, 'node_role' => $role,
                'provider' => EnterprisePurpose::PROVIDER_CSMZZMB,
                'public_entry_port' => $entryBase + $i,
                'target_ip' => self::LANDING_IP, 'target_port' => $landingBase + $i,
                'provider_rule_ref' => '579' . (38 + $kitId + $i),
                'status' => EnterpriseInventoryRule::STATUS_IN_USE,
            ]);
            EnterpriseKitContractSnapshot::create([
                'kit_id' => $kitId, 'server_id' => $server->id, 'contract_version' => 1,
                'entry_address' => $baseAlias, 'entry_port' => $entryBase + $i,
                'protocol' => $purpose->protocol, 'uuid' => '',
                'short_id' => $isSw1 ? null : '00000000',
                'sni' => $isSw1 ? $baseAlias : 'www.icloud.com',
                'public_key' => $isSw1 ? null : 'DUMMY-REALITY-PUBLIC-KEY-FOR-TESTS-ONLY-000',
                'ws_path' => $isSw1 ? '/SuzuWebSocket' : null, 'service_name' => null,
                'target_ip' => self::LANDING_IP, 'target_port' => $landingBase + $i,
                'dns_alias' => $baseAlias, 'revision' => 1, 'captured_at' => now(),
            ]);
        }
        // Legacy shared CNAME in the fake zone. Its record id is NOT in
        // any injected legacy map (this suite injects an empty map):
        // M-06-R1 requires the migration to refuse its deletion.
        $frozenId = 'legacy-uninjected-' . $kitId;
        $this->cfRecords[$frozenId] = [
            'id' => $frozenId, 'type' => 'CNAME', 'name' => $baseAlias,
            'content' => 'entry.example.test', 'ttl' => 120, 'proxied' => false,
        ];
        return $kit->fresh();
    }

    private function fakeCloudflare(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();
            $path = (string) parse_url($url, PHP_URL_PATH);
            $query = [];
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            if (str_ends_with($path, '/zones')) {
                return Http::response(['success' => true, 'result' => [['id' => 'zone-test', 'name' => 'example.com']]]);
            }
            if (preg_match('#/dns_records/([^/]+)$#', $path, $m)) {
                $id = $m[1];
                if ($request->method() === 'GET') {
                    $rec = $this->cfRecords[$id] ?? null;
                    return $rec
                        ? Http::response(['success' => true, 'result' => $rec])
                        : Http::response(['success' => false, 'errors' => [['message' => 'not found']]], 404);
                }
                if ($request->method() === 'DELETE') {
                    unset($this->cfRecords[$id]);
                    return Http::response(['success' => true, 'result' => ['id' => $id]]);
                }
                if ($request->method() === 'PUT') {
                    $data = $request->data();
                    $this->cfRecords[$id] = array_merge($this->cfRecords[$id] ?? ['id' => $id], $data);
                    return Http::response(['success' => true, 'result' => $this->cfRecords[$id]]);
                }
            }
            if (str_ends_with($path, '/dns_records')) {
                if ($request->method() === 'POST') {
                    $data = $request->data();
                    $id = 'rec-' . (++$this->cfSeq);
                    $this->cfRecords[$id] = array_merge($data, ['id' => $id]);
                    return Http::response(['success' => true, 'result' => $this->cfRecords[$id]]);
                }
                $name = $query['name'] ?? null;
                $type = $query['type'] ?? null;
                $found = array_values(array_filter($this->cfRecords, function ($r) use ($name, $type) {
                    return ($name === null || $r['name'] === $name) && ($type === null || $r['type'] === $type);
                }));
                return Http::response(['success' => true, 'result' => $found]);
            }
            return Http::response(['success' => false, 'errors' => [['message' => 'unmatched: ' . $url]]], 404);
        });
    }

    private function migration(): EnterpriseRelayMigrationService
    {
        // Service-level kit-set injection (tests only; the production
        // CLI cannot widen or narrow the frozen 1-24 set, M-01).
        // F-P-20-02: the service refuses external writes without an
        // installed guard, so tests install an explicit permissive
        // one (guard-specific tests override it afterwards).
        return app(EnterpriseRelayMigrationService::class)->useKitSet([1, 19])
            ->setExternalWriteGuard(function (string $what): void {
            });
    }

    private function testBaseline(): array
    {
        return ['users' => 0, 'orders' => 0, 'servers' => 4, 'machines' => 3, 'plan6_hidden' => false];
    }

    /** Simulate the relay agents applying the published config documents. */
    private function simulateAgentAck(): void
    {
        RelayRule::query()->update(['status' => RelayRule::STATUS_APPLIED]);
        foreach (ServerMachine::whereIn('id', [$this->primaryRelay->id, $this->backupRelay->id])->get() as $machine) {
            $machine->forceFill(['relay_applied_version' => $machine->relay_config_version])->save();
        }
    }

    private function runThroughSync(): void
    {
        $m = $this->migration();
        $m->phaseCapacity(self::BATCH);
        $m->phaseBindings(self::BATCH);
        $m->phaseRules(self::BATCH);
        $this->simulateAgentAck();
        $m->phaseAck(self::BATCH, 0);
        $m->phaseSync(self::BATCH);
    }

    // ----------------------------------------------------------------
    // FIX2-F2b: missing deployment injection must fail closed.
    // ----------------------------------------------------------------

    public function test_primary_ip_throws_when_enterprise_relay_primary_ip_not_injected(): void
    {
        config(['enterprise_relay.primary_ip' => null]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ENTERPRISE_RELAY_PRIMARY_IP is not configured');

        EnterpriseRelayMigrationService::primaryIp();
    }

    public function test_legacy_cname_target_throws_when_not_injected(): void
    {
        config(['enterprise_relay.legacy_cname_target' => null]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ENTERPRISE_RELAY_LEGACY_CNAME_TARGET is not configured');

        EnterpriseRelayMigrationService::legacyCnameTarget();
    }

    public function test_zone_id_throws_when_enterprise_relay_zone_not_injected(): void
    {
        config(['enterprise_relay.zone_name' => null]);

        // No zone argument: the service falls back to the (missing)
        // injected config value, exactly as in production.
        $dns = new EnterpriseRelayDnsService('test-token');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ENTERPRISE_RELAY_ZONE is not configured');

        $dns->zoneId();
    }

    public function test_legacy_deletion_refused_when_legacy_record_ids_not_injected(): void
    {
        // Precondition: nothing was injected for this deployment.
        $this->assertSame([], EnterpriseRelayMigrationService::legacyRecordIds());

        $m = $this->migration();
        $this->runThroughSync();
        $m->phaseSnapshots(self::BATCH);

        // M-06-R1 fail-closed guard: a legacy name absent from the
        // (empty) frozen map is refused, never waved through, and the
        // legacy CNAME records stay untouched in the zone.
        try {
            $m->phaseDns(self::BATCH);
            $this->fail('legacy deletion must be refused when LEGACY_RECORD_IDS is not injected');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('not in the frozen legacy set; refusing to delete', $e->getMessage());
        }
        $this->assertArrayHasKey('legacy-uninjected-1', $this->cfRecords);
        $this->assertArrayHasKey('legacy-uninjected-19', $this->cfRecords);
        $this->assertSame('CNAME', $this->cfRecords['legacy-uninjected-1']['type']);
    }
}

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
use Illuminate\Support\Facades\DB;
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
class EnterpriseRelayMigrationR2Test extends TestCase
{
    use RefreshDatabase;

    private const BATCH = 'ent-r2-test';
    private const LANDING_IP = '203.0.113.10';

    private ServerMachine $landing;
    private ServerMachine $primaryRelay; // fixture primary relay
    private ServerMachine $backupRelay;  // fixture backup relay
    private array $cfRecords = [];       // fake Cloudflare store, id => record
    private array $frozenBaseline = [];  // DB-06: measured at end of setUp
    private int $cfSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // FIX2-F2 fixture injection: relay IPs + frozen legacy record ids
        // are deployment-injected in production; tests inject fixtures.
        $fixtureLegacy = [];
        foreach (['hk', 'jp'] as $region) {
            foreach (['general', 'shopping', 'tiktok', 'trade'] as $purpose) {
                foreach (['001', '002', '003'] as $seq) {
                    $fixtureLegacy["ent-{$region}-{$purpose}-{$seq}.example.com"] = "fixture-ent-{$region}-{$purpose}-{$seq}";
                }
            }
        }
        config(['enterprise_relay.primary_ip' => '192.0.2.21', 'enterprise_relay.backup_ip' => '192.0.2.22', 'enterprise_relay.zone_name' => 'example.com', 'enterprise_relay.legacy_record_ids' => $fixtureLegacy, 'enterprise_relay.legacy_cname_target' => 'entry.example.test']);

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
        // DB-06: freeze the verify baseline by measuring the fixture DB
        // NOW (end of setUp, before any migration phase runs).
        $plan6 = \App\Models\Plan::find(6);
        $this->frozenBaseline = [
            'users' => \App\Models\User::count(),
            'orders' => \App\Models\Order::count(),
            'servers' => Server::count(),
            'machines' => ServerMachine::count(),
            'plan6_hidden' => $plan6 ? !(bool) $plan6->show : false,
        ];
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
        // Legacy shared CNAME in the fake zone, carrying the FROZEN
        // production record id (M-06: deletion requires this identity).
        $frozenId = EnterpriseRelayMigrationService::legacyRecordIds()[$baseAlias];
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
                    $this->cfRecords[$id] = array_merge(['id' => $id], $data); // F-TP-05-04: real Cloudflare PUT replaces the whole record; no merge with the old record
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
        // DB-06: returns the baseline measured and frozen at the end of
        // setUp (see there), instead of the old hand-copied constants
        // (users 0 / orders 0 / servers 4 / machines 3) that restated the
        // fixture recipe. phaseVerify compares post-migration counts
        // against this pre-migration measurement.
        return $this->frozenBaseline;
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

    public function test_fake_cloudflare_put_replaces_the_whole_record(): void
    {
        // F-TP-05-04: real Cloudflare PUT is full replacement — a field
        // absent from the PUT body (here: a stale comment) must NOT
        // survive on the stored record.
        $this->cfRecords['upd-1'] = [
            'id' => 'upd-1', 'type' => 'A', 'name' => 'ent-jp-tiktok-001a.example.com',
            'content' => '192.0.2.1', 'ttl' => 120, 'proxied' => false, 'comment' => 'stale-field',
        ];
        $dns = app(EnterpriseRelayDnsService::class);
        $dns->updateA('upd-1', 'ent-jp-tiktok-001a.example.com', '192.0.2.9');
        $record = $dns->getRecord('upd-1');
        $this->assertSame('192.0.2.9', $record['content']);
        $this->assertArrayNotHasKey('comment', $record, 'PUT must replace, not merge (F-TP-05-04)');
    }

    public function test_role_alias_derivation(): void
    {
        $this->assertSame('ent-jp-tiktok-001a.example.com',
            EnterpriseRelayMigrationService::roleAlias('ent-jp-tiktok-001.example.com', 'example.com', 'primary'));
        $this->assertSame('ent-jp-tiktok-001b.example.com',
            EnterpriseRelayMigrationService::roleAlias('ent-jp-tiktok-001.example.com', 'example.com', 'backup'));
        $this->assertSame(21101, EnterpriseRelayMigrationService::ingressPort(1));
        $this->assertSame(21124, EnterpriseRelayMigrationService::ingressPort(24));
    }

    public function test_capacity_phase_uses_tier_override_path_only(): void
    {
        $summary = $this->migration()->phaseCapacity(self::BATCH);
        $this->assertSame('ok', $summary[22]);
        $this->assertSame('ok', $summary[20]);
        $primary = $this->primaryRelay->fresh();
        $backup = $this->backupRelay->fresh();
        $this->assertSame('small', $primary->relay_tier);
        $this->assertSame(33, (int) $primary->relay_rules_limit);
        $this->assertSame(32, (int) $backup->relay_rules_limit);
        $this->assertSame(500, $primary->relayTcpLimit());
        $this->assertSame(512, $primary->relayUdpLimit());
        // Re-run: skipped, no drift.
        $again = $this->migration()->phaseCapacity(self::BATCH);
        $this->assertSame('skipped', $again[22]);
        // M-05 append-only ledger: the re-run ADDS skipped attempts; the
        // attempt-1 rows (with the original old values) are untouched.
        $steps = EnterpriseMigrationStep::where('phase', 'capacity')->orderBy('attempt_no')->get();
        $this->assertSame(4, $steps->count());
        $first = $steps->first(fn($s) => (int) $s->subject_id === 22 && (int) $s->attempt_no === 1);
        $old = json_decode($first->old_value, true);
        $this->assertNull($old['relay_rules_limit']);
        $this->assertSame(EnterpriseMigrationStep::RESULT_OK, $first->result);
    }

    public function test_bindings_freeze_node_level_facts(): void
    {
        $this->migration()->phaseBindings(self::BATCH);
        $bindings = EnterpriseEntryBinding::orderBy('kit_id')->orderBy('node_role')->get();
        $this->assertCount(4, $bindings);
        $p1 = $bindings->first(fn($b) => (int) $b->kit_id === 1 && $b->node_role === 'primary');
        $b1 = $bindings->first(fn($b) => (int) $b->kit_id === 1 && $b->node_role === 'backup');
        $this->assertSame(22, (int) $p1->relay_machine_id);
        $this->assertSame(20, (int) $b1->relay_machine_id);
        $this->assertSame(21101, (int) $p1->ingress_port);
        $this->assertSame(21101, (int) $b1->ingress_port); // same number, different machine
        $this->assertSame('ent-jp-tiktok-001a.example.com', $p1->dns_alias);
        $this->assertSame('ent-jp-tiktok-001b.example.com', $b1->dns_alias);
        $this->assertSame('ent-jp-tiktok-001.example.com', $p1->legacy_dns_alias);
        $p19 = $bindings->first(fn($b) => (int) $b->kit_id === 19 && $b->node_role === 'primary');
        $this->assertSame(21119, (int) $p19->ingress_port);
        $this->assertSame('ent-jp-trade-001a.example.com', $p19->dns_alias);
    }

    public function test_rules_phase_creates_node_rules_targeting_landing_endpoints(): void
    {
        $m = $this->migration();
        $m->phaseCapacity(self::BATCH);
        $m->phaseBindings(self::BATCH);
        $summary = $m->phaseRules(self::BATCH);
        $this->assertSame(4, $summary['created']);
        $rules = RelayRule::orderBy('machine_id')->orderBy('listen_port')->get();
        $this->assertCount(4, $rules);
        foreach ($rules as $rule) {
            $this->assertSame(RelayRule::TARGET_NODE, $rule->target_type);
            $this->assertSame(self::LANDING_IP, $rule->target_host);
            $this->assertContains((int) $rule->target_port, [8501, 8502, 8507, 8508]);
            $this->assertSame('tcp', $rule->transport);
        }
        $this->assertSame(2, RelayRule::where('machine_id', 22)->count());
        $this->assertSame(2, RelayRule::where('machine_id', 20)->count());
        $this->assertSame(21101, (int) RelayRule::where('machine_id', 22)->where('target_port', 8501)->first()->listen_port);
        $this->assertSame(4, EnterpriseEntryBinding::whereNotNull('relay_rule_id')->count());
        // Re-run is a no-op.
        $again = $m->phaseRules(self::BATCH);
        $this->assertSame(0, $again['created']);
        $this->assertSame(4, $again['existing']);
    }

    public function test_enterprise_stock_node_target_eligibility(): void
    {
        $rules = app(RelayRuleService::class);
        $node = EnterpriseInventoryNode::where('kit_id', 1)->where('node_role', 'primary')->first();
        $server = Server::find($node->server_id);
        // Enabled hidden stock node: now eligible (machine口径 liveness).
        $rule = $rules->create($this->primaryRelay->fresh(), [
            'name' => 'ENT-TEST', 'transport' => 'tcp', 'listen_ip' => '0.0.0.0', 'listen_port' => 21250,
            'target_type' => 'NODE', 'target_node_id' => $server->id,
        ]);
        $this->assertSame(self::LANDING_IP, $rule->target_host);
        // Disabled stock node: still rejected.
        $server->forceFill(['enabled' => false])->save();
        try {
            $rules->create($this->primaryRelay->fresh(), [
                'name' => 'ENT-TEST-2', 'transport' => 'tcp', 'listen_ip' => '0.0.0.0', 'listen_port' => 21251,
                'target_type' => 'NODE', 'target_node_id' => $server->id,
            ]);
            $this->fail('disabled stock node should be rejected');
        } catch (RelayValidationException $e) {
            $this->assertStringContainsString('not agent-deliverable', $e->getMessage());
        }
    }

    public function test_config_document_includes_enterprise_rules_without_breaking_them(): void
    {
        $m = $this->migration();
        $m->phaseCapacity(self::BATCH);
        $m->phaseBindings(self::BATCH);
        $m->phaseRules(self::BATCH);
        $config = app(\App\Services\Relay\RelayConfigService::class);
        foreach ([$this->primaryRelay, $this->backupRelay] as $machine) {
            $doc = $config->buildDocument($machine->fresh());
            $codes = collect($doc['rules'])->pluck('rule_code')->all();
            $this->assertCount(2, $codes, 'both ENT rules must be inside the published document');
            foreach ($codes as $code) {
                $rule = RelayRule::where('rule_code', $code)->first();
                $this->assertNotSame(RelayRule::STATUS_BROKEN, $rule->status);
                $this->assertSame(self::LANDING_IP, $rule->target_host);
            }
        }
        // And the preserved guard: disabling the node breaks the rule at
        // the next document build, exactly as before ENT-R2.
        $node = EnterpriseInventoryNode::where('kit_id', 1)->where('node_role', 'primary')->first();
        Server::find($node->server_id)->forceFill(['enabled' => false])->save();
        $doc = $config->buildDocument($this->primaryRelay->fresh());
        $codes = collect($doc['rules'])->pluck('rule_code')->all();
        $this->assertCount(1, $codes);
        $broken = RelayRule::where('machine_id', $this->primaryRelay->id)
            ->where('status', RelayRule::STATUS_BROKEN)->count();
        $this->assertSame(1, $broken);
    }

    public function test_sync_refuses_before_applied(): void
    {
        $m = $this->migration();
        $m->phaseCapacity(self::BATCH);
        $m->phaseBindings(self::BATCH);
        $m->phaseRules(self::BATCH);
        $this->expectException(\RuntimeException::class); // F-TP-05-11: type, not message wording
        $m->phaseSync(self::BATCH);
    }

    public function test_full_flow_sync_snapshots_dns_verify(): void
    {
        $m = $this->migration();
        $this->runThroughSync();

        // Legacy ledger: verbatim + VOID.
        $legacy = EnterpriseLegacyEntryRule::orderBy('inventory_rule_id')->get();
        $this->assertCount(4, $legacy);
        foreach ($legacy as $row) {
            $this->assertSame(EnterprisePurpose::PROVIDER_CSMZZMB, $row->provider);
            $this->assertSame(EnterpriseLegacyEntryRule::STATUS_VOID, $row->status);
            $this->assertSame(self::LANDING_IP, $row->target_ip);
            $this->assertNotNull($row->voided_at);
        }

        // Inventory rules synced; target (expected exit) unchanged.
        $invRules = EnterpriseInventoryRule::orderBy('id')->get();
        foreach ($invRules as $rule) {
            $this->assertSame(EnterprisePurpose::PROVIDER_RELAY, $rule->provider);
            $this->assertNotNull($rule->relay_rule_id);
            $this->assertMatchesRegularExpression('/^RL\d{6}$/', (string) $rule->provider_rule_ref);
            $this->assertSame(self::LANDING_IP, $rule->target_ip);
        }

        // Servers + nodes re-pointed; SW1 SNI/Host/cert domain follow the alias.
        $sw1Primary = EnterpriseEntryBinding::where('kit_id', 19)->where('node_role', 'primary')->first();
        $sw1Server = Server::find($sw1Primary->server_id);
        $this->assertSame('ent-jp-trade-001a.example.com', $sw1Server->host);
        $this->assertSame('21119', (string) $sw1Server->port);
        $this->assertSame('ent-jp-trade-001a.example.com', $sw1Server->protocol_settings['tls_settings']['server_name']);
        $this->assertSame('ent-jp-trade-001a.example.com', $sw1Server->protocol_settings['network_settings']['headers']['Host']);
        $this->assertSame('ent-jp-trade-001a.example.com', $sw1Server->cert_config['domain']);
        $node = EnterpriseInventoryNode::find($sw1Primary->inventory_node_id);
        $this->assertSame('ent-jp-trade-001a.example.com', $node->dns_alias);
        $this->assertSame(21119, (int) $node->port);
        $this->assertSame(8507, (int) $node->landing_port);

        // Snapshots: new version per kit, old version untouched.
        $m->phaseSnapshots(self::BATCH);
        foreach ([1, 19] as $kitId) {
            $kit = EnterpriseInventoryKit::find($kitId);
            $this->assertSame(2, (int) $kit->current_contract_version);
            $this->assertSame(EnterpriseInventoryKit::STATUS_QUARANTINED, $kit->status);
            $this->assertNull($kit->quarantine_source);
            $v1 = EnterpriseKitContractSnapshot::where('kit_id', $kitId)->where('contract_version', 1)->get();
            $v2 = EnterpriseKitContractSnapshot::where('kit_id', $kitId)->where('contract_version', 2)->get();
            $this->assertCount(2, $v1);
            $this->assertCount(2, $v2);
            foreach ($v2 as $snap) {
                $this->assertStringEndsWith('.example.com', $snap->dns_alias);
                $this->assertMatchesRegularExpression('/[ab]\.example\.com$/', $snap->dns_alias);
                $this->assertSame(21100 + $kitId, (int) $snap->entry_port);
                $this->assertSame(self::LANDING_IP, $snap->target_ip);
            }
        }

        // DNS: A records per role, legacy CNAMEs retired, bindings complete.
        $m->phaseDns(self::BATCH);
        $aRecords = array_values(array_filter($this->cfRecords, fn($r) => $r['type'] === 'A'));
        $this->assertCount(4, $aRecords);
        $byName = collect($aRecords)->keyBy('name');
        $this->assertSame(EnterpriseRelayMigrationService::primaryIp(), $byName['ent-jp-tiktok-001a.example.com']['content']);
        $this->assertSame(EnterpriseRelayMigrationService::backupIp(), $byName['ent-jp-tiktok-001b.example.com']['content']);
        $this->assertSame(EnterpriseRelayMigrationService::primaryIp(), $byName['ent-jp-trade-001a.example.com']['content']);
        $cnames = array_filter($this->cfRecords, fn($r) => $r['type'] === 'CNAME');
        $this->assertCount(0, $cnames);
        $this->assertSame(4, EnterpriseEntryBinding::where('status', EnterpriseEntryBinding::STATUS_COMPLETE)->count());
        $this->assertSame(4, EnterpriseEntryBinding::whereNotNull('dns_record_id')->count());

        // Verify: no problems; red lines intact.
        $verify = $m->phaseVerify($this->testBaseline());
        $this->assertSame([], $verify['problems']);
        $this->assertTrue($verify['ok']);
        $this->assertSame(0, EnterpriseRecoveryAttempt::count());
    }

    public function test_reentrant_second_run_keeps_end_state(): void
    {
        $m = $this->migration();
        $this->runThroughSync();
        $m->phaseSnapshots(self::BATCH);
        $m->phaseDns(self::BATCH);
        $counts = [
            'bindings' => EnterpriseEntryBinding::count(),
            'rules' => RelayRule::count(),
            'legacy' => EnterpriseLegacyEntryRule::count(),
            'snapshots' => EnterpriseKitContractSnapshot::count(),
            'cf' => count($this->cfRecords),
        ];
        // F-TP-05-07: content fingerprints, not just counts — a second
        // pass that rewrites content under identical counts must fail.
        $contentBefore = [
            'bindings' => EnterpriseEntryBinding::orderBy('id')->get()
                ->map(fn($b) => [$b->kit_id, $b->node_role, $b->dns_alias, $b->dns_record_id, $b->relay_machine_id, $b->relay_rule_id, $b->ingress_port, $b->status])->all(),
            'rules' => RelayRule::orderBy('id')->get()
                ->map(fn($r) => [$r->machine_id, $r->listen_port, $r->target_host, $r->target_port, $r->status])->all(),
            'snapshots' => EnterpriseKitContractSnapshot::orderBy('id')->get()
                ->map(fn($s) => [$s->kit_id, $s->server_id, $s->contract_version, $s->dns_alias, $s->entry_address, $s->entry_port, $s->public_key, $s->short_id])->all(),
            'cf' => collect($this->cfRecords)->sortKeys()
                ->map(fn($r) => [$r['type'] ?? null, $r['name'] ?? null, $r['content'] ?? null])->all(),
            'machines' => ServerMachine::orderBy('id')->get()
                ->map(fn($mc) => [$mc->id, $mc->relay_rules_limit, $mc->relay_tier])->all(),
        ];
        // Second full pass.
        $m->phaseCapacity(self::BATCH);
        $m->phaseBindings(self::BATCH);
        $m->phaseRules(self::BATCH);
        $m->phaseAck(self::BATCH, 0);
        $m->phaseSync(self::BATCH);
        $m->phaseSnapshots(self::BATCH);
        $m->phaseDns(self::BATCH);
        $this->assertSame($counts['bindings'], EnterpriseEntryBinding::count());
        $this->assertSame($counts['rules'], RelayRule::count());
        $this->assertSame($counts['legacy'], EnterpriseLegacyEntryRule::count());
        $this->assertSame($counts['snapshots'], EnterpriseKitContractSnapshot::count());
        $this->assertSame($counts['cf'], count($this->cfRecords));
        $contentAfter = [
            'bindings' => EnterpriseEntryBinding::orderBy('id')->get()
                ->map(fn($b) => [$b->kit_id, $b->node_role, $b->dns_alias, $b->dns_record_id, $b->relay_machine_id, $b->relay_rule_id, $b->ingress_port, $b->status])->all(),
            'rules' => RelayRule::orderBy('id')->get()
                ->map(fn($r) => [$r->machine_id, $r->listen_port, $r->target_host, $r->target_port, $r->status])->all(),
            'snapshots' => EnterpriseKitContractSnapshot::orderBy('id')->get()
                ->map(fn($s) => [$s->kit_id, $s->server_id, $s->contract_version, $s->dns_alias, $s->entry_address, $s->entry_port, $s->public_key, $s->short_id])->all(),
            'cf' => collect($this->cfRecords)->sortKeys()
                ->map(fn($r) => [$r['type'] ?? null, $r['name'] ?? null, $r['content'] ?? null])->all(),
            'machines' => ServerMachine::orderBy('id')->get()
                ->map(fn($mc) => [$mc->id, $mc->relay_rules_limit, $mc->relay_tier])->all(),
        ];
        $this->assertSame($contentBefore, $contentAfter, 're-entrant second run must keep end-state content, not only counts (F-TP-05-07)');
        $verify = $m->phaseVerify($this->testBaseline());
        $this->assertSame([], $verify['problems']);
    }

    public function test_dry_run_writes_nothing(): void
    {
        $m = $this->migration();
        $m->phaseCapacity(self::BATCH, true);
        $m->phaseBindings(self::BATCH, true);
        $m->phaseRules(self::BATCH, true);
        $ack = $m->phaseAck(self::BATCH, 0, 10, true);
        $this->assertSame(4, $ack['awaiting']);
        $m->phaseSync(self::BATCH, true);
        $m->phaseSnapshots(self::BATCH, true);
        $m->phaseDns(self::BATCH, true);
        $this->assertSame(0, EnterpriseEntryBinding::count());
        $this->assertSame(0, RelayRule::count());
        $this->assertSame(0, EnterpriseMigrationStep::count());
        $this->assertSame(0, EnterpriseLegacyEntryRule::count());
        $this->assertNull($this->primaryRelay->fresh()->relay_rules_limit);
        $this->assertNull($this->backupRelay->fresh()->relay_rules_limit, 'dry-run must not write the backup relay either (F-TP-05-06)');
        $this->assertCount(2, $this->cfRecords); // only the seeded legacy CNAMEs
        $rule = EnterpriseInventoryRule::first();
        $this->assertSame(EnterprisePurpose::PROVIDER_CSMZZMB, $rule->provider);
    }

    // ----------------------------------------------------------------
    // GPT R1 rework tests (M-01..M-08)
    // ----------------------------------------------------------------

    public function test_frozen_set_audit_blocks_assigned_kit_and_writes_nothing(): void
    {
        EnterpriseInventoryKit::find(1)->forceFill(['current_user_id' => 42])->save();
        try {
            $this->migration()->phaseBindings(self::BATCH);
            $this->fail('assigned kit must block the bindings phase');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('frozen set audit failed', $e->getMessage());
        }
        $this->assertSame(0, EnterpriseEntryBinding::count());
    }

    public function test_frozen_set_audit_blocks_registered_quarantine_source(): void
    {
        // R3 territory: if anyone registered a source meanwhile, the
        // frozen baseline changed and R2 must stop, not proceed.
        EnterpriseInventoryKit::find(19)->forceFill(['quarantine_source' => 'entry_connectivity'])->save();
        try {
            $this->migration()->phaseBindings(self::BATCH);
            $this->fail('registered quarantine_source must block the bindings phase');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('quarantine_source', $e->getMessage());
        }
        $this->assertSame(0, EnterpriseEntryBinding::count());
    }

    public function test_phase_gates_enforce_order_at_service_level(): void
    {
        $m = $this->migration();
        // rules before bindings
        try {
            $m->phaseRules(self::BATCH);
            $this->fail('rules gate must fire');
        } catch (\RuntimeException $e) {
            // F-TP-05-11: pin exception type + zero writes, not message wording.
            $this->assertSame(0, RelayRule::count());
            $this->assertSame(0, EnterpriseEntryBinding::count());
        }
        $m->phaseCapacity(self::BATCH);
        $m->phaseBindings(self::BATCH);
        $m->phaseRules(self::BATCH);
        // snapshots before sync
        try {
            $m->phaseSnapshots(self::BATCH);
            $this->fail('snapshots gate must fire');
        } catch (\RuntimeException $e) {
            $this->assertSame(4, EnterpriseKitContractSnapshot::count(), 'gate must fire before any snapshot is written (F-TP-05-11)');
        }
        // dns before snapshots
        try {
            $m->phaseDns(self::BATCH);
            $this->fail('dns gate must fire');
        } catch (\RuntimeException $e) {
            $this->assertCount(2, $this->cfRecords, 'gate must fire before any Cloudflare write (F-TP-05-11)');
        }
    }

    public function test_ack_gate_blocks_when_one_binding_has_no_rule(): void
    {
        $m = $this->migration();
        $m->phaseCapacity(self::BATCH);
        $m->phaseBindings(self::BATCH);
        $m->phaseRules(self::BATCH);
        $binding = EnterpriseEntryBinding::first();
        $binding->forceFill(['relay_rule_id' => null])->save();
        try {
            $m->phaseAck(self::BATCH, 0);
            $this->fail('ack gate must fire when a binding has no rule');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('ack gate', $e->getMessage());
        }
    }

    public function test_ack_requires_applied_version_coverage(): void
    {
        $m = $this->migration();
        $m->phaseCapacity(self::BATCH);
        $m->phaseBindings(self::BATCH);
        $m->phaseRules(self::BATCH);
        // Rules read APPLIED, but the machines' applied config versions
        // lag the versions that published the rules: NOT an ACK.
        RelayRule::query()->update(['status' => RelayRule::STATUS_APPLIED]);
        try {
            $m->phaseAck(self::BATCH, 0);
            $this->fail('ack must not accept APPLIED flags from stale config versions');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('ACK wait timed out', $e->getMessage());
        }
        // Agents catch up: applied versions cover the publish versions.
        $this->simulateAgentAck();
        $result = $m->phaseAck(self::BATCH, 0);
        $this->assertSame(4, $result['applied']);
    }

    public function test_sync_gate_writes_nothing_when_one_rule_unapplied(): void
    {
        $m = $this->migration();
        $m->phaseCapacity(self::BATCH);
        $m->phaseBindings(self::BATCH);
        $m->phaseRules(self::BATCH);
        $this->simulateAgentAck();
        // One rule drops out of APPLIED after the ack wait.
        $one = RelayRule::first();
        $one->forceFill(['status' => RelayRule::STATUS_APPLYING])->save();
        try {
            $m->phaseSync(self::BATCH);
            $this->fail('sync gate must fire');
        } catch (\RuntimeException $e) {
            // F-TP-05-11: exception type + zero writes below pin the gate; wording is not asserted.
        }
        // Nothing was written for ANY binding (no 47/48 half-sync).
        $this->assertSame(0, EnterpriseLegacyEntryRule::count());
        foreach (EnterpriseInventoryRule::all() as $rule) {
            $this->assertSame(EnterprisePurpose::PROVIDER_CSMZZMB, $rule->provider);
        }
    }

    public function test_bindings_refuse_to_refreeze_onto_drifted_objects(): void
    {
        $m = $this->migration();
        $m->phaseBindings(self::BATCH);
        // Simulate drift after the freeze: the node is re-pointed at a
        // different server behind the executor's back.
        $node = EnterpriseInventoryNode::where('kit_id', 1)->where('node_role', 'primary')->first();
        $other = Server::create([
            'name' => 'drift-target', 'type' => Server::TYPE_VLESS, 'host' => '203.0.113.99',
            'port' => '10101', 'server_port' => 8501, 'group_ids' => [], 'show' => false,
            'enabled' => true, 'machine_id' => $this->landing->id, 'rate' => 1, 'sort' => 1,
            'protocol_settings' => $this->realitySettings(),
        ]);
        $node->forceFill(['server_id' => $other->id])->save();
        try {
            $m->phaseBindings(self::BATCH);
            $this->fail('drifted binding must refuse re-freeze');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('drifted', $e->getMessage());
        }
    }

    public function test_legacy_ledger_stores_the_complete_original_row(): void
    {
        $this->runThroughSync();
        $legacy = EnterpriseLegacyEntryRule::first();
        $this->assertSame(EnterpriseInventoryRule::STATUS_IN_USE, $legacy->original_status);
        $this->assertIsArray($legacy->row_snapshot);
        $this->assertSame(EnterprisePurpose::PROVIDER_CSMZZMB, $legacy->row_snapshot['provider']);
        $this->assertNotEmpty($legacy->row_snapshot['provider_rule_ref']);
        $this->assertArrayHasKey('created_at', $legacy->row_snapshot);
    }

    public function test_dns_conflicting_a_record_is_never_overwritten(): void
    {
        $m = $this->migration();
        $this->runThroughSync();
        $m->phaseSnapshots(self::BATCH);
        // Someone else already owns the primary alias name with a
        // different address: the executor must stop, not overwrite.
        $this->cfRecords['foreign-1'] = [
            'id' => 'foreign-1', 'type' => 'A', 'name' => 'ent-jp-tiktok-001a.example.com',
            'content' => '198.51.100.77', 'ttl' => 120, 'proxied' => false,
        ];
        try {
            $m->phaseDns(self::BATCH);
            $this->fail('dns conflict must stop the phase');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing to overwrite', $e->getMessage());
        }
        $this->assertSame('198.51.100.77', $this->cfRecords['foreign-1']['content']);
        // Legacy CNAMEs untouched.
        $this->assertCount(2, array_filter($this->cfRecords, fn($r) => $r['type'] === 'CNAME'));
    }

    public function test_dns_legacy_identity_mismatch_blocks_deletion(): void
    {
        $m = $this->migration();
        $this->runThroughSync();
        $m->phaseSnapshots(self::BATCH);
        // The legacy name now points somewhere else entirely (not the
        // frozen dead target): deletion must be refused.
        $id = EnterpriseRelayMigrationService::legacyRecordIds()['ent-jp-tiktok-001.example.com'];
        $this->cfRecords[$id]['content'] = 'someone-else.example.com';
        try {
            $m->phaseDns(self::BATCH);
            $this->fail('legacy identity mismatch must stop the phase');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('frozen identity', $e->getMessage());
        }
        $this->assertArrayHasKey($id, $this->cfRecords);
    }

    public function test_verify_fails_when_dns_phase_never_ran(): void
    {
        $m = $this->migration();
        $this->runThroughSync();
        $m->phaseSnapshots(self::BATCH);
        $verify = $m->phaseVerify($this->testBaseline());
        $this->assertFalse($verify['ok']);
        $this->assertNotSame([], $verify['problems']);
        $joined = implode(' ', $verify['problems']);
        $this->assertStringContainsString('COMPLETE', $joined);
        $this->assertStringContainsString('live A record', $joined);
    }

    public function test_verify_fails_when_a_binding_is_missing(): void
    {
        $m = $this->migration();
        $this->runThroughSync();
        $m->phaseSnapshots(self::BATCH);
        $m->phaseDns(self::BATCH);
        $this->assertTrue($m->phaseVerify($this->testBaseline())['ok']);
        EnterpriseEntryBinding::first()->delete();
        $verify = $m->phaseVerify($this->testBaseline());
        $this->assertFalse($verify['ok']);
        // F-TP-05-09: the failure must be about the missing binding, not any unrelated problem.
        $this->assertStringContainsString('bindings', implode(' ', $verify['problems']));
        $this->assertStringContainsString('binding role set', implode(' ', $verify['problems']));
    }

    public function test_builder_and_replenishment_gates_protect_migrated_stock(): void
    {
        $this->migration()->phaseBindings(self::BATCH);
        $kit = EnterpriseInventoryKit::find(1);
        try {
            app(\App\Services\Enterprise\EnterpriseKitBuilderService::class)->rebuildKit($kit);
            $this->fail('legacy builder must refuse a migrated kit');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('own-relay entries', $e->getMessage());
        }
        $purpose = EnterprisePurpose::where('code', 'JP_TIKTOK')->first();
        $before = EnterpriseInventoryKit::where('purpose_id', $purpose->id)->count();
        $result = app(\App\Services\Enterprise\EnterpriseReplenishmentService::class)->replenishIfNeeded($purpose);
        $this->assertNull($result);
        $this->assertSame($before, EnterpriseInventoryKit::where('purpose_id', $purpose->id)->count());
    }

    public function test_unique_index_role_key_semantics(): void
    {
        $purpose = EnterprisePurpose::where('code', 'JP_TIKTOK')->first();
        $mk = function (?string $role, string $provider, int $port) use ($purpose) {
            return EnterpriseInventoryRule::create([
                'purpose_id' => $purpose->id, 'kit_id' => null, 'node_role' => $role,
                'provider' => $provider, 'public_entry_port' => $port,
                'target_ip' => self::LANDING_IP, 'target_port' => 8501,
                'provider_rule_ref' => null, 'status' => EnterpriseInventoryRule::STATUS_READY,
            ]);
        };
        $mk(null, EnterprisePurpose::PROVIDER_CSMZZMB, 10999);
        // NULL-role duplicate for a legacy provider: still unique.
        try {
            $mk(null, EnterprisePurpose::PROVIDER_CSMZZMB, 10999);
            $this->fail('NULL-role duplicate must violate the unique index');
        } catch (\Illuminate\Database\QueryException $e) {
            // F-TP-05-08: pin the failure to a UNIQUE violation, not any QueryException.
            $this->assertStringContainsString('UNIQUE constraint failed', $e->getMessage());
        }
        // Legacy provider, same port, DIFFERENT role: original
        // (provider, port) semantics preserved — still a violation.
        try {
            $mk('primary', EnterprisePurpose::PROVIDER_CSMZZMB, 10999);
            $this->fail('legacy provider must keep (provider, port) uniqueness across roles');
        } catch (\Illuminate\Database\QueryException $e) {
            // F-TP-05-08: pin the failure to a UNIQUE violation, not any QueryException.
            $this->assertStringContainsString('UNIQUE constraint failed', $e->getMessage());
        }
        // Relay provider: primary + backup may share the port number…
        $mk('primary', EnterprisePurpose::PROVIDER_RELAY, 10999);
        $mk('backup', EnterprisePurpose::PROVIDER_RELAY, 10999);
        // …but not the same role twice.
        try {
            $mk('primary', EnterprisePurpose::PROVIDER_RELAY, 10999);
            $this->fail('relay duplicate role must violate the unique index');
        } catch (\Illuminate\Database\QueryException $e) {
            // F-TP-05-08: pin the failure to a UNIQUE violation, not any QueryException.
            $this->assertStringContainsString('UNIQUE constraint failed', $e->getMessage());
        }
    }

    public function test_cli_cannot_inject_a_custom_kit_set_or_escape_the_frozen_set(): void
    {
        // F-TP-05-10: the CLI signature exposes no kit-set option at all.
        $command = app(\Illuminate\Contracts\Console\Kernel::class)->all()['enterprise:relay-migrate'];
        $this->assertStringNotContainsString('kit', $command->getSynopsis());
        try {
            \Illuminate\Support\Facades\Artisan::call('enterprise:relay-migrate', ['--kit-set' => '1,19']);
            $this->fail('an unknown --kit-set option must be rejected');
        } catch (\Symfony\Component\Console\Exception\InvalidOptionException $e) {
            $this->assertStringContainsString('kit-set', $e->getMessage());
        }
        // A non-dry-run CLI invocation runs against the frozen 1-24 set:
        // this fixture only contains kits 1 and 19, so the frozen-set
        // guard must stop it (failure exit) and write nothing.
        $code = \Illuminate\Support\Facades\Artisan::call('enterprise:relay-migrate', [
            '--phase' => 'capacity', '--batch' => self::BATCH,
        ]);
        $this->assertSame(1, $code);
        $this->assertSame(0, EnterpriseMigrationStep::count());
        $this->assertNull($this->primaryRelay->fresh()->relay_rules_limit);
        $this->assertNull($this->backupRelay->fresh()->relay_rules_limit);
    }

    public function test_cli_full_dry_run_forms_a_complete_plan_and_writes_nothing(): void
    {
        $this->app->instance(EnterpriseRelayMigrationService::class, $this->migration());
        $code = \Illuminate\Support\Facades\Artisan::call('enterprise:relay-migrate', [
            '--phase' => 'all', '--dry-run' => true, '--batch' => self::BATCH,
        ]);
        $this->assertSame(0, $code);
        $this->assertSame(0, EnterpriseEntryBinding::count());
        $this->assertSame(0, RelayRule::count());
        $this->assertSame(0, EnterpriseMigrationStep::count());
        $this->assertSame(0, EnterpriseLegacyEntryRule::count());
    }

    // ---- M-03 eligibility boundary coverage -------------------------

    public function test_hidden_non_stock_node_keeps_its_original_eligibility(): void
    {
        // A hidden node that is NOT enterprise stock was eligible
        // before ENT-R2 and must remain eligible (口径 unchanged).
        $server = Server::create([
            'name' => 'ordinary-hidden', 'type' => Server::TYPE_VLESS, 'host' => self::LANDING_IP,
            'port' => '443', 'server_port' => 443, 'group_ids' => [], 'show' => false,
            'enabled' => true, 'machine_id' => $this->landing->id, 'rate' => 1, 'sort' => 1,
            'protocol_settings' => $this->realitySettings(),
        ]);
        $rule = app(RelayRuleService::class)->create($this->primaryRelay->fresh(), [
            'name' => 'ORD-1', 'transport' => 'tcp', 'listen_ip' => '0.0.0.0', 'listen_port' => 21252,
            'target_type' => 'NODE', 'target_node_id' => $server->id,
        ]);
        $this->assertSame(self::LANDING_IP, $rule->target_host);
    }

    public function test_non_production_profile_stock_node_is_rejected(): void
    {
        $node = EnterpriseInventoryNode::where('kit_id', 1)->where('node_role', 'primary')->first();
        \App\Models\SuzuNodeProfile::create([
            'server_id' => $node->server_id, 'profile_code' => 'SW1', 'rollout_stage' => 'canary',
        ]);
        try {
            app(RelayRuleService::class)->create($this->primaryRelay->fresh(), [
                'name' => 'ENT-CANARY', 'transport' => 'tcp', 'listen_ip' => '0.0.0.0', 'listen_port' => 21253,
                'target_type' => 'NODE', 'target_node_id' => $node->server_id,
            ]);
            $this->fail('non-production profile node must be rejected');
        } catch (RelayValidationException $e) {
            $this->assertStringContainsString('not agent-deliverable', $e->getMessage());
        }
    }

    public function test_user_channel_still_hides_stock_nodes(): void
    {
        $node = EnterpriseInventoryNode::where('kit_id', 1)->where('node_role', 'primary')->first();
        $server = Server::find($node->server_id);
        // The strict user/agent口径 is untouched by the relay口径.
        $this->assertFalse(\App\Services\ServerService::isAgentDeliverable($server));
        $this->assertTrue(\App\Services\ServerService::isRelayTargetEligible($server));
    }

    // ---- GPT R2 residual tests (M-01-R1..M-08-R1) -------------------

    public function test_write_phases_recheck_redlines_after_bindings(): void
    {
        $m = $this->migration();
        $m->phaseCapacity(self::BATCH);
        $m->phaseBindings(self::BATCH);
        // After the freeze, someone registers a quarantine source
        // (R3 territory): the next write phase must stop, not proceed.
        EnterpriseInventoryKit::find(19)->forceFill(['quarantine_source' => 'entry_connectivity'])->save();
        try {
            $m->phaseRules(self::BATCH);
            $this->fail('frozen set guard must fire in later phases');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('frozen set guard', $e->getMessage());
        }
        $this->assertSame(0, RelayRule::count());
    }

    public function test_audit_rejects_duplicate_role_rows(): void
    {
        // Nodes are protected by a (kit_id, node_role) unique index,
        // but inventory RULES are not: a second primary rule for the
        // same kit is exactly the keyBy-overwrite hazard GPT flagged.
        $purpose = EnterprisePurpose::where('code', 'JP_TIKTOK')->first();
        EnterpriseInventoryRule::create([
            'purpose_id' => $purpose->id, 'kit_id' => 1, 'node_role' => 'primary',
            'provider' => EnterprisePurpose::PROVIDER_CSMZZMB, 'public_entry_port' => 10109,
            'target_ip' => self::LANDING_IP, 'target_port' => 8509,
            'provider_rule_ref' => '57999', 'status' => EnterpriseInventoryRule::STATUS_IN_USE,
        ]);
        try {
            $this->migration()->phaseBindings(self::BATCH);
            $this->fail('duplicate role rows must fail the frozen audit');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('role set is not exactly', $e->getMessage());
        }
        $this->assertSame(0, EnterpriseEntryBinding::count());
    }

    public function test_sync_gate_revalidates_already_synced_bindings(): void
    {
        $m = $this->migration();
        $this->runThroughSync();
        // A rule goes BROKEN after its binding was synced: a re-run of
        // the sync phase must surface it, not skip by status.
        RelayRule::first()->forceFill(['status' => RelayRule::STATUS_BROKEN])->save();
        try {
            $m->phaseSync(self::BATCH);
            $this->fail('sync gate must revalidate synced bindings too');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('sync gate', $e->getMessage());
        }
    }

    public function test_dns_gate_rechecks_snapshot_facts(): void
    {
        $m = $this->migration();
        $this->runThroughSync();
        $m->phaseSnapshots(self::BATCH);
        // Corrupt one current snapshot row: the DNS phase must refuse
        // even though every historical phase marker looks complete.
        $snap = EnterpriseKitContractSnapshot::where('kit_id', 1)->where('contract_version', 2)->first();
        // R5 (056 combination): the corruption is written below the model
        // layer - snapshot rows are immutable through the model, and a
        // tampered row is precisely a write the model never legitimately
        // makes (the 056 guard leaves query-builder writes to tooling).
        DB::table('suzu_enterprise_kit_contract_snapshots')
            ->where('id', $snap->id)
            ->update(['dns_alias' => 'tampered.example.com']);
        try {
            $m->phaseDns(self::BATCH);
            $this->fail('dns gate must recheck snapshot facts');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('dns gate', $e->getMessage());
        }
        $this->assertCount(2, $this->cfRecords); // nothing was written
    }

    public function test_sync_step_ledgers_complete_sw1_server_config(): void
    {
        $this->runThroughSync();
        $binding = EnterpriseEntryBinding::where('kit_id', 19)->where('node_role', 'primary')->first();
        $step = EnterpriseMigrationStep::where('phase', 'sync')->where('subject_id', $binding->id)->first();
        $old = json_decode($step->old_value, true);
        $this->assertSame('ent-jp-trade-001.example.com', $old['server']['protocol_settings']['tls_settings']['server_name']);
        $this->assertSame('ent-jp-trade-001.example.com', $old['server']['protocol_settings']['network_settings']['headers']['Host']);
        $this->assertSame('ent-jp-trade-001.example.com', $old['server']['cert_config']['domain']);
        $new = json_decode($step->new_value, true);
        $this->assertSame('ent-jp-trade-001a.example.com', $new['server']['protocol_settings']['tls_settings']['server_name']);
        $this->assertSame('ent-jp-trade-001a.example.com', $new['server']['cert_config']['domain']);
    }

    public function test_dns_ownership_classification(): void
    {
        $m = $this->migration();
        $this->runThroughSync();
        $m->phaseSnapshots(self::BATCH);
        // A record that pre-dates the migration but happens to match:
        // adopted, classified pre-existing, never rollback-deletable.
        $this->cfRecords['pre-1'] = [
            'id' => 'pre-1', 'type' => 'A', 'name' => 'ent-jp-tiktok-001a.example.com',
            'content' => EnterpriseRelayMigrationService::primaryIp(), 'ttl' => 120, 'proxied' => false,
        ];
        $m->phaseDns(self::BATCH);
        $binding = EnterpriseEntryBinding::where('kit_id', 1)->where('node_role', 'primary')->first();
        $step = EnterpriseMigrationStep::where('phase', 'dns')->where('subject_type', 'entry_binding')->where('subject_id', $binding->id)
            ->where('result', EnterpriseMigrationStep::RESULT_OK)->latest('id')->first();
        $new = json_decode($step->new_value, true);
        $this->assertSame('pre_existing', $new['ownership']);
        $this->assertStringContainsString('do NOT delete', (string) $step->recovery_action);
        $backup = EnterpriseEntryBinding::where('kit_id', 1)->where('node_role', 'backup')->first();
        $step2 = EnterpriseMigrationStep::where('phase', 'dns')->where('subject_type', 'entry_binding')->where('subject_id', $backup->id)
            ->where('result', EnterpriseMigrationStep::RESULT_OK)->latest('id')->first();
        $this->assertSame('created', json_decode($step2->new_value, true)['ownership']);
    }

    public function test_dns_pre_existing_ownership_survives_reentry(): void
    {
        // GPT R3 M-06-R2 counterexample: a pre-existing record must
        // stay pre_existing on the second run — the first run saving
        // dns_record_id must NOT flip it to deletable.
        $m = $this->migration();
        $this->runThroughSync();
        $m->phaseSnapshots(self::BATCH);
        $this->cfRecords['pre-1'] = [
            'id' => 'pre-1', 'type' => 'A', 'name' => 'ent-jp-tiktok-001a.example.com',
            'content' => EnterpriseRelayMigrationService::primaryIp(), 'ttl' => 120, 'proxied' => false,
        ];
        $binding = EnterpriseEntryBinding::where('kit_id', 1)->where('node_role', 'primary')->first();
        $ownerships = function () use ($binding) {
            return EnterpriseMigrationStep::where('phase', 'dns')->where('subject_type', 'entry_binding')
                ->where('subject_id', $binding->id)->where('result', EnterpriseMigrationStep::RESULT_OK)
                ->orderBy('id')->get()
                ->map(fn($s) => json_decode($s->new_value, true)['ownership'] ?? null)->all();
        };
        $m->phaseDns(self::BATCH);
        $this->assertSame(['pre_existing'], $ownerships());
        $m->phaseDns(self::BATCH);
        $this->assertSame(['pre_existing', 'pre_existing'], $ownerships());
    }

    public function test_dns_created_ownership_survives_reentry(): void
    {
        $m = $this->migration();
        $this->runThroughSync();
        $m->phaseSnapshots(self::BATCH);
        $binding = EnterpriseEntryBinding::where('kit_id', 1)->where('node_role', 'backup')->first();
        $ownerships = function () use ($binding) {
            return EnterpriseMigrationStep::where('phase', 'dns')->where('subject_type', 'entry_binding')
                ->where('subject_id', $binding->id)->where('result', EnterpriseMigrationStep::RESULT_OK)
                ->orderBy('id')->get()
                ->map(fn($s) => json_decode($s->new_value, true)['ownership'] ?? null)->all();
        };
        $m->phaseDns(self::BATCH);
        $this->assertSame(['created'], $ownerships());
        $m->phaseDns(self::BATCH);
        $this->assertSame(['created', 'created'], $ownerships());
    }

    public function test_dns_interrupted_create_yields_uncertain_ownership(): void
    {
        $m = $this->migration();
        $this->runThroughSync();
        $m->phaseSnapshots(self::BATCH);
        $binding = EnterpriseEntryBinding::where('kit_id', 1)->where('node_role', 'primary')->first();
        // Simulate a crash after the API create but before the
        // outcome/binding save: only the intent (old = null) persisted,
        // and the record exists in the zone.
        EnterpriseMigrationStep::create([
            'batch' => self::BATCH, 'phase' => 'dns', 'subject_type' => 'entry_binding',
            'subject_id' => $binding->id, 'attempt_no' => 1,
            'old_value' => null,
            'new_value' => json_encode(['intent' => 'ensure A record', 'name' => $binding->dns_alias]),
            'result' => EnterpriseMigrationStep::RESULT_INTENT,
        ]);
        $this->cfRecords['crash-1'] = [
            'id' => 'crash-1', 'type' => 'A', 'name' => $binding->dns_alias,
            'content' => EnterpriseRelayMigrationService::primaryIp(), 'ttl' => 120, 'proxied' => false,
        ];
        $m->phaseDns(self::BATCH);
        $step = EnterpriseMigrationStep::where('phase', 'dns')->where('subject_type', 'entry_binding')
            ->where('subject_id', $binding->id)->where('result', EnterpriseMigrationStep::RESULT_OK)
            ->latest('id')->first();
        $this->assertSame('uncertain', json_decode($step->new_value, true)['ownership']);
        $this->assertStringContainsString('do NOT delete automatically', (string) $step->recovery_action);
    }

    public function test_dns_record_id_change_after_outcome_stops_the_run(): void
    {
        $m = $this->migration();
        $this->runThroughSync();
        $m->phaseSnapshots(self::BATCH);
        $m->phaseDns(self::BATCH);
        // Someone replaced a created record with a different id
        // (same content): the first ownership evidence no longer
        // matches reality — stop for manual review.
        $binding = EnterpriseEntryBinding::where('kit_id', 1)->where('node_role', 'backup')->first();
        unset($this->cfRecords[$binding->dns_record_id]);
        $this->cfRecords['replaced-1'] = [
            'id' => 'replaced-1', 'type' => 'A', 'name' => $binding->dns_alias,
            'content' => EnterpriseRelayMigrationService::backupIp(), 'ttl' => 120, 'proxied' => false,
        ];
        try {
            $m->phaseDns(self::BATCH);
            $this->fail('a changed record id must stop the dns phase');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('first ownership evidence', $e->getMessage());
        }
    }

    public function test_dns_other_record_type_on_alias_blocks(): void
    {
        $m = $this->migration();
        $this->runThroughSync();
        $m->phaseSnapshots(self::BATCH);
        $this->cfRecords['txt-1'] = [
            'id' => 'txt-1', 'type' => 'TXT', 'name' => 'ent-jp-tiktok-001b.example.com',
            'content' => 'v=spf1 -all', 'ttl' => 120, 'proxied' => false,
        ];
        try {
            $m->phaseDns(self::BATCH);
            $this->fail('a non-A record on the alias name must block the phase');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('non-A records', $e->getMessage());
        }
        $this->assertArrayHasKey('txt-1', $this->cfRecords);
    }

    public function test_verify_detects_sw1_host_header_drift(): void
    {
        $m = $this->migration();
        $this->runThroughSync();
        $m->phaseSnapshots(self::BATCH);
        $m->phaseDns(self::BATCH);
        $this->assertTrue($m->phaseVerify($this->testBaseline())['ok']);
        $binding = EnterpriseEntryBinding::where('kit_id', 19)->where('node_role', 'primary')->first();
        $server = Server::find($binding->server_id);
        $settings = $server->protocol_settings;
        $settings['network_settings']['headers']['Host'] = 'wrong.example.com';
        $server->protocol_settings = $settings;
        $server->save();
        $verify = $m->phaseVerify($this->testBaseline());
        $this->assertFalse($verify['ok']);
        $this->assertStringContainsString('SW1', implode(' ', $verify['problems']));
    }

    public function test_verify_detects_missing_previous_snapshot(): void
    {
        $m = $this->migration();
        $this->runThroughSync();
        $m->phaseSnapshots(self::BATCH);
        $m->phaseDns(self::BATCH);
        EnterpriseKitContractSnapshot::where('kit_id', 1)->where('contract_version', 1)->delete();
        $verify = $m->phaseVerify($this->testBaseline());
        $this->assertFalse($verify['ok']);
        $this->assertStringContainsString('previous contract version', implode(' ', $verify['problems']));
    }

    public function test_verify_detects_entry_address_drift(): void
    {
        $m = $this->migration();
        $this->runThroughSync();
        $m->phaseSnapshots(self::BATCH);
        $m->phaseDns(self::BATCH);
        $snap = EnterpriseKitContractSnapshot::where('kit_id', 1)->where('contract_version', 2)->first();
        // R5: DB-native drift write, see test_dns_gate_rechecks_snapshot_facts.
        DB::table('suzu_enterprise_kit_contract_snapshots')
            ->where('id', $snap->id)
            ->update(['entry_address' => 'drifted.example.com']);
        $verify = $m->phaseVerify($this->testBaseline());
        $this->assertFalse($verify['ok']);
        $this->assertStringContainsString('entry facts', implode(' ', $verify['problems']));
    }

    public function test_builder_rejects_partial_migration_and_attachrules_still_rejects_migrated_kits(): void
    {
        $this->migration()->phaseBindings(self::BATCH);
        $purpose = EnterprisePurpose::where('code', 'JP_TIKTOK')->first();
        $builder = app(\App\Services\Enterprise\EnterpriseKitBuilderService::class);
        try {
            $builder->buildKit($purpose);
            $this->fail('buildKit must refuse stock while the migration is structurally incomplete');
        } catch (\RuntimeException $e) {
            $this->assertSame("Blueprint incomplete for purpose {$purpose->code}", $e->getMessage());
        }
        try {
            $builder->attachRules(EnterpriseInventoryKit::find(1), []);
            $this->fail('attachRules must refuse a migrated kit');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('own-relay entries', $e->getMessage());
        }
    }

    public function test_config_rollback_uses_the_same_relay_eligibility(): void
    {
        $rules = app(RelayRuleService::class);
        $config = app(\App\Services\Relay\RelayConfigService::class);
        $machine = $this->primaryRelay->fresh();
        $nodeA = EnterpriseInventoryNode::where('kit_id', 1)->where('node_role', 'primary')->first();
        $nodeB = EnterpriseInventoryNode::where('kit_id', 1)->where('node_role', 'backup')->first();
        $rules->create($machine, [
            'name' => 'RB-A', 'transport' => 'tcp', 'listen_ip' => '0.0.0.0', 'listen_port' => 21260,
            'target_type' => 'NODE', 'target_node_id' => $nodeA->server_id,
        ]);
        $vA = (int) $machine->fresh()->relay_config_version;
        $rules->create($machine->fresh(), [
            'name' => 'RB-B', 'transport' => 'tcp', 'listen_ip' => '0.0.0.0', 'listen_port' => 21261,
            'target_type' => 'NODE', 'target_node_id' => $nodeB->server_id,
        ]);
        // Rollback to the document containing only the ENT rule works
        // because rollback validation shares the relay口径.
        $config->rollback($machine->fresh(), $vA);
        // Disable the target node: the same rollback must now refuse.
        Server::find($nodeA->server_id)->forceFill(['enabled' => false])->save();
        try {
            $config->rollback($machine->fresh(), $vA);
            $this->fail('rollback must refuse when the ENT target became ineligible');
        } catch (\App\Services\Relay\RelayValidationException $e) {
            $this->assertStringContainsString('rollback refused', $e->getMessage());
        }
    }

    // ----------------------------------------------------------------
    // GPT R4 residuals: M-05-R3 (intra-phase lock loss) + M-06-R3
    // (pre-write DNS identity guard)
    // ----------------------------------------------------------------

    public function test_dns_evidence_record_vanished_stops_before_any_write(): void
    {
        $m = $this->migration();
        $this->runThroughSync();
        $m->phaseSnapshots(self::BATCH);
        $m->phaseDns(self::BATCH);
        // The first-processed binding's A record is deleted externally
        // after the successful run. On re-run, the first ownership
        // evidence names a record that no longer exists: the executor
        // must stop BEFORE any Cloudflare write (M-06-R3) — above all
        // it must not create a replacement first.
        $binding = EnterpriseEntryBinding::where('kit_id', 1)->where('node_role', 'backup')->first();
        unset($this->cfRecords[$binding->dns_record_id]);
        $recordsBefore = $this->cfRecords;
        $seqBefore = $this->cfSeq;
        try {
            $m->phaseDns(self::BATCH);
            $this->fail('a vanished evidence record must stop the dns phase');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('first ownership evidence', $e->getMessage());
            $this->assertStringContainsString('ABSENT', $e->getMessage());
        }
        // Zero Cloudflare writes during the stopped re-run: no creates
        // (sequence untouched) and no deletes (store byte-identical).
        $this->assertSame($seqBefore, $this->cfSeq);
        $this->assertSame($recordsBefore, $this->cfRecords);
    }

    public function test_lock_loss_mid_dns_phase_blocks_further_writes(): void
    {
        $this->runThroughSync();
        $m = $this->migration();
        $m->phaseSnapshots(self::BATCH);
        // Inject a lock loss after the first external write of the
        // phase (M-05-R3): ownership is re-verified before EVERY
        // external write, so the second create must never happen.
        $calls = 0;
        $m->setExternalWriteGuard(function (string $what) use (&$calls) {
            $calls++;
            if ($calls >= 2) {
                throw new \RuntimeException('migration lock lost (injected) before ' . $what);
            }
        });
        try {
            $m->phaseDns(self::BATCH);
            $this->fail('lock loss mid-phase must abort the dns phase');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('migration lock lost', $e->getMessage());
        }
        // Exactly one external write escaped (the first A record); the
        // second binding's create was blocked, and the guarded legacy
        // deletes were never reached.
        $aRecords = array_filter($this->cfRecords, fn($r) => $r['type'] === 'A');
        $this->assertCount(1, $aRecords);
        $cnames = array_filter($this->cfRecords, fn($r) => $r['type'] === 'CNAME');
        $this->assertCount(2, $cnames);
    }

    public function test_external_writes_refused_without_an_installed_guard(): void
    {
        // F-P-20-02: a bare service instance (no guard installed) must
        // refuse the first external write instead of silently
        // proceeding unguarded. Capacity/bindings run under an
        // explicitly installed permissive guard; the rules phase is
        // then attempted on a fresh, guard-less instance.
        $m = $this->migration();
        $m->phaseCapacity(self::BATCH);
        $m->phaseBindings(self::BATCH);

        $bare = app(EnterpriseRelayMigrationService::class)->useKitSet([1, 19]);
        try {
            $bare->phaseRules(self::BATCH);
            $this->fail('phaseRules without an installed guard must be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('external write guard is not installed', $e->getMessage());
        }
        $this->assertSame(0, RelayRule::count());
    }

    public function test_capacity_write_refused_without_an_installed_guard(): void
    {
        // F-P-20-03 (wave7-t2c, ex R2-P2-058 escalation): the capacity
        // phase's setTier is a guarded external write — a guard-less
        // instance must refuse it exactly like the rules/dns writes,
        // and no machine limit may move.
        $bare = app(EnterpriseRelayMigrationService::class)->useKitSet([1, 19]);
        try {
            $bare->phaseCapacity(self::BATCH);
            $this->fail('phaseCapacity without an installed guard must be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('external write guard is not installed', $e->getMessage());
            $this->assertStringContainsString('tier/capacity write', $e->getMessage());
        }
        $this->assertNotSame(33, (int) $this->primaryRelay->fresh()->relay_rules_limit);
        $this->assertNotSame(32, (int) $this->backupRelay->fresh()->relay_rules_limit);
    }

    public function test_capacity_write_blocked_when_lock_guard_throws(): void
    {
        // F-P-20-03: a lock-losing executor's guard fires BEFORE the
        // capacity setTier, so the tier limits stay untouched.
        $m = $this->migration();
        $seen = [];
        $m->setExternalWriteGuard(function (string $what) use (&$seen) {
            $seen[] = $what;
            throw new \RuntimeException('migration lock lost (injected) before ' . $what);
        });
        try {
            $m->phaseCapacity(self::BATCH);
            $this->fail('a lost lock must block the capacity write');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('migration lock lost', $e->getMessage());
        }
        $this->assertNotEmpty($seen);
        $this->assertStringContainsString('tier/capacity write', $seen[0]);
        $this->assertNotSame(33, (int) $this->primaryRelay->fresh()->relay_rules_limit);
    }

    public function test_external_write_guard_cannot_be_uninstalled_with_null(): void
    {
        $m = $this->migration();
        $this->expectException(\TypeError::class);
        $m->setExternalWriteGuard(null);
    }

    public function test_lock_guard_blocks_rule_creation(): void
    {
        $m = $this->migration();
        $m->phaseCapacity(self::BATCH);
        $m->phaseBindings(self::BATCH);
        // Lock already lost before the rules phase: the guard fires
        // before the first rule create, so zero rules are written.
        $m->setExternalWriteGuard(function (string $what) {
            throw new \RuntimeException('migration lock lost (injected) before ' . $what);
        });
        try {
            $m->phaseRules(self::BATCH);
            $this->fail('a lost lock must block rule creation');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('migration lock lost', $e->getMessage());
        }
        $this->assertSame(0, RelayRule::count());
    }
}

<?php

namespace Tests\Feature\Audit;

use App\Models\EnterpriseEntryBinding;
use App\Models\EnterpriseInventoryKit;
use App\Models\EnterpriseInventoryNode;
use App\Models\EnterpriseInventoryRule;
use App\Models\EnterpriseKitContractSnapshot;
use App\Models\EnterpriseMigrationStep;
use App\Models\EnterprisePurpose;
use App\Models\GiftCardCode;
use App\Models\GiftCardTemplate;
use App\Models\Plan;
use App\Models\RelayRule;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\Enterprise\EnterpriseRelayDnsService;
use App\Services\Enterprise\EnterpriseRelayMigrationService;
use App\Services\Enterprise\EnterpriseRelayTemplateResolver;
use App\Services\Enterprise\SingBoxKitProbe;
use App\Services\GiftCardService;
use App\Services\Relay\RelayMachineService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * R2-P3-064 (P-20 singles) regression coverage.
 * Items without a test here are structural-only and are named in the
 * build note (F-P-20-13/14/15/16/19/20/24-concurrency leg).
 */
class R2P3064P20Test extends TestCase
{
    use RefreshDatabase;

    private const BATCH = 'r2p3064-test';


    private function makeBareKit(int $purposeId): EnterpriseInventoryKit
    {
        $group = new ServerGroup();
        $group->name = 'r2p3064-bare-' . Str::random(6);
        $group->save();
        $kit = new EnterpriseInventoryKit();
        $kit->forceFill(['purpose_id' => $purposeId, 'stock_group_id' => $group->id, 'status' => EnterpriseInventoryKit::STATUS_QUARANTINED, 'current_contract_version' => 1])->save();
        return $kit;
    }

    // ---------- F-P-20-06: unknown roles are rejected, never mapped to backup ----------

    public function test_unknown_role_is_rejected_everywhere(): void
    {
        config(['enterprise_relay.primary_ip' => '192.0.2.21', 'enterprise_relay.backup_ip' => '192.0.2.22']);
        $m = app(EnterpriseRelayMigrationService::class);
        foreach (['primari', 'standby', ''] as $bogus) {
            foreach (['machineIdForRole', 'ipForRole'] as $method) {
                try {
                    $m->{$method}($bogus);
                    $this->fail("{$method}('{$bogus}') should have thrown");
                } catch (RuntimeException $e) {
                    $this->assertStringContainsString('unknown relay role', $e->getMessage());
                }
            }
            try {
                EnterpriseRelayMigrationService::roleAlias('ent-jp-x-001.example.com', 'example.com', $bogus);
                $this->fail("roleAlias('{$bogus}') should have thrown");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('unknown relay role', $e->getMessage());
            }
        }
        // Known roles keep their exact legacy mapping.
        $this->assertSame(EnterpriseRelayMigrationService::PRIMARY_MACHINE_ID, $m->machineIdForRole(EnterpriseInventoryNode::ROLE_PRIMARY));
        $this->assertSame(EnterpriseRelayMigrationService::BACKUP_MACHINE_ID, $m->machineIdForRole(EnterpriseInventoryNode::ROLE_BACKUP));
    }

    // ---------- F-P-20-04 / F-P-20-05: ledger attempt allocation + encode guard ----------

    public function test_step_allocates_sequential_attempts_and_rejects_unencodable_values(): void
    {
        $m = app(EnterpriseRelayMigrationService::class);
        $step = new \ReflectionMethod($m, 'step');
        $step->setAccessible(true);

        $step->invoke($m, self::BATCH, 'capacity', 'server_machine', 22, ['a' => 1], ['a' => 2], 'ok');
        $step->invoke($m, self::BATCH, 'capacity', 'server_machine', 22, ['a' => 2], ['a' => 3], 'ok');
        $attempts = EnterpriseMigrationStep::where('batch', self::BATCH)->orderBy('id')->pluck('attempt_no')->all();
        $this->assertSame([1, 2], $attempts);

        try {
            $step->invoke($m, self::BATCH, 'capacity', 'server_machine', 22, ['blob' => "\xB1\x31"], null, 'ok');
            $this->fail('unencodable old_value should have thrown');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not JSON-encodable', $e->getMessage());
        }
        $this->assertSame(2, EnterpriseMigrationStep::where('batch', self::BATCH)->count(), 'failed encode must not write a row');
    }

    // ---------- F-P-20-07: deriveBindings fails closed ----------

    public function test_derive_bindings_fails_closed_on_missing_purpose(): void
    {
        $kit = $this->makeBareKit(999999);
        $m = app(EnterpriseRelayMigrationService::class);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('has no purpose');
        $m->deriveBindings([$kit->fresh()]);
    }

    // ---------- F-P-20-10: default verify baseline ----------

    public function test_verify_default_baseline_skips_volatile_counters(): void
    {
        $this->assertNull(EnterpriseRelayMigrationService::VERIFY_DEFAULT_BASELINE['users']);
        $this->assertNull(EnterpriseRelayMigrationService::VERIFY_DEFAULT_BASELINE['orders']);
        $this->assertTrue(EnterpriseRelayMigrationService::VERIFY_DEFAULT_BASELINE['plan6_hidden']);
        $this->assertSame(188, EnterpriseRelayMigrationService::PROD_BASELINE['users'], 'frozen baseline stays available for explicit callers');
        $param = (new \ReflectionMethod(EnterpriseRelayMigrationService::class, 'phaseVerify'))->getParameters()[0];
        $this->assertSame(EnterpriseRelayMigrationService::VERIFY_DEFAULT_BASELINE, $param->getDefaultValue());
    }

    // ---------- migration fixtures (trimmed copy of the R2 suite shape) ----------

    private ServerMachine $landing;

    private function setUpMigrationFixtures(): void
    {
        config(['enterprise_relay.primary_ip' => '192.0.2.21', 'enterprise_relay.backup_ip' => '192.0.2.22', 'enterprise_relay.zone_name' => 'example.com',
            'enterprise_relay.legacy_record_ids' => ['ent-jp-tiktok-001.example.com' => 'fixture-ent-jp-tiktok-001']]);
        $this->landing = ServerMachine::create(['name' => 'JP-LANDING-1', 'token' => Str::random(40), 'is_active' => true, 'role' => ServerMachine::ROLE_LANDING]);
        $this->landing->forceFill(['public_address' => '203.0.113.10'])->save();
        foreach ([[EnterpriseRelayMigrationService::PRIMARY_MACHINE_ID, 'primary'], [EnterpriseRelayMigrationService::BACKUP_MACHINE_ID, 'backup']] as [$id, $name]) {
            $machine = new ServerMachine();
            $machine->forceFill(['id' => $id, 'name' => $name, 'token' => Str::random(40), 'is_active' => true, 'role' => ServerMachine::ROLE_RELAY, 'relay_tier' => 'small'])->save();
            app(RelayMachineService::class)->enable($machine->fresh());
        }
        $this->app->instance(EnterpriseRelayDnsService::class, new EnterpriseRelayDnsService('test-token', 'example.com'));
    }

    private function makeKit1(): EnterpriseInventoryKit
    {
        $purpose = EnterprisePurpose::where('code', 'JP_TIKTOK')->firstOrFail();
        $purpose->forceFill(['machine_id' => $this->landing->id, 'entry_provider' => EnterprisePurpose::PROVIDER_CSMZZMB, 'entry_host' => 'aws353.xdfzfzf.xin', 'dns_alias_suffix' => 'example.com'])->save();
        $group = new ServerGroup();
        $group->name = 'r2p3064-group';
        $group->save();
        $kit = new EnterpriseInventoryKit();
        $kit->forceFill(['id' => 1, 'purpose_id' => $purpose->id, 'stock_group_id' => $group->id, 'sequence' => 1, 'status' => EnterpriseInventoryKit::STATUS_QUARANTINED, 'current_contract_version' => 1])->save();
        $settings = [
            'tls' => 2, 'flow' => 'xtls-rprx-vision', 'network' => 'tcp', 'network_settings' => null,
            'tls_settings' => ['server_name' => null, 'allow_insecure' => false],
            'reality_settings' => ['server_name' => 'www.icloud.com', 'server_port' => '443', 'public_key' => 'NiaYMCJi0BmseArZXhHUNo8jp0HX4bmE7KtNYcMwy2w', 'private_key' => 'DUMMY', 'short_id' => 'ab12cd34', 'allow_insecure' => false],
            'utls' => ['enabled' => true, 'fingerprint' => 'chrome'], 'multiplex' => ['enabled' => false], 'encryption' => null,
        ];
        foreach ([EnterpriseInventoryNode::ROLE_PRIMARY, EnterpriseInventoryNode::ROLE_BACKUP] as $i => $role) {
            $server = Server::create([
                'name' => '[STOCK] kit1 ' . $role, 'type' => Server::TYPE_VLESS, 'host' => 'ent-jp-tiktok-001.example.com',
                'port' => (string) (10101 + $i), 'server_port' => 8501 + $i, 'group_ids' => [(string) $group->id],
                'show' => false, 'enabled' => true, 'machine_id' => $this->landing->id, 'rate' => 1, 'sort' => 301,
                'protocol_settings' => $settings, 'cert_config' => null,
            ]);
            EnterpriseInventoryNode::create(['kit_id' => 1, 'server_id' => $server->id, 'node_role' => $role, 'port' => 10101 + $i, 'landing_port' => 8501 + $i, 'dns_alias' => 'ent-jp-tiktok-001.example.com']);
            EnterpriseInventoryRule::create(['purpose_id' => $purpose->id, 'kit_id' => 1, 'node_role' => $role, 'provider' => EnterprisePurpose::PROVIDER_CSMZZMB, 'public_entry_port' => 10101 + $i, 'target_ip' => '203.0.113.10', 'target_port' => 8501 + $i, 'provider_rule_ref' => '57939', 'status' => EnterpriseInventoryRule::STATUS_IN_USE]);
            EnterpriseKitContractSnapshot::create(['kit_id' => 1, 'server_id' => $server->id, 'contract_version' => 1, 'entry_address' => 'ent-jp-tiktok-001.example.com', 'entry_port' => 10101 + $i, 'protocol' => $purpose->protocol, 'uuid' => '', 'short_id' => 'ab12cd34', 'sni' => 'www.icloud.com', 'public_key' => 'NiaYMCJi0BmseArZXhHUNo8jp0HX4bmE7KtNYcMwy2w', 'ws_path' => null, 'service_name' => null, 'target_ip' => '203.0.113.10', 'target_port' => 8501 + $i, 'dns_alias' => 'ent-jp-tiktok-001.example.com', 'revision' => 1, 'captured_at' => now()]);
        }
        return $kit->fresh();
    }

    // ---------- F-P-20-03 / F-P-20-08: capacity guard + readback ----------

    public function test_capacity_phase_consults_guard_and_ledgers_the_effective_limit(): void
    {
        $this->setUpMigrationFixtures();
        $this->makeKit1();
        $m = app(EnterpriseRelayMigrationService::class)->useKitSet([1]);
        $guardCalls = [];
        $m->setExternalWriteGuard(function (string $what) use (&$guardCalls) {
            $guardCalls[] = $what;
        });
        $summary = $m->phaseCapacity(self::BATCH);
        $this->assertNotEmpty($guardCalls, 'capacity write must re-verify lock ownership first (F-P-20-03)');
        $this->assertSame([22 => 'ok', 20 => 'ok'], $summary);
        foreach ([22, 20] as $machineId) {
            $row = EnterpriseMigrationStep::where('batch', self::BATCH)->where('phase', 'capacity')->where('subject_id', $machineId)->firstOrFail();
            $new = json_decode((string) $row->new_value, true);
            $this->assertSame(ServerMachine::find($machineId)->relayRulesLimit(), $new['effective_rules_limit'], 'ledger must record the read-back effective limit (F-P-20-08)');
        }
    }

    public function test_capacity_phase_refuses_when_guard_throws(): void
    {
        $this->setUpMigrationFixtures();
        $this->makeKit1();
        $before = ServerMachine::find(22)->relayRulesLimit();
        $m = app(EnterpriseRelayMigrationService::class)->useKitSet([1]);
        $m->setExternalWriteGuard(fn(string $what) => throw new RuntimeException('lock lost'));
        try {
            $m->phaseCapacity(self::BATCH);
            $this->fail('phaseCapacity should have aborted when the guard throws');
        } catch (RuntimeException $e) {
            $this->assertSame('lock lost', $e->getMessage());
        }
        $this->assertSame($before, ServerMachine::find(22)->relayRulesLimit());
    }

    // ---------- F-P-20-09: orphan adoption scans all candidates ----------

    public function test_rules_phase_adopts_the_matching_orphan_not_the_first_candidate(): void
    {
        $this->setUpMigrationFixtures();
        $this->makeKit1();
        $m = app(EnterpriseRelayMigrationService::class)->useKitSet([1]);
        // F-P-20-02: external writes refuse to run without an
        // installed guard; install the permissive test guard (the
        // sibling capacity test installs a throwing one on purpose).
        $m->setExternalWriteGuard(function (string $what): void {
        });
        $m->phaseCapacity(self::BATCH);
        $m->phaseBindings(self::BATCH);
        $binding = EnterpriseEntryBinding::where('kit_id', 1)->where('node_role', EnterpriseInventoryNode::ROLE_PRIMARY)->firstOrFail();
        $invRule = EnterpriseInventoryRule::find($binding->inventory_rule_id);
        $kit = EnterpriseInventoryKit::find(1);
        // First-created candidate: right machine/port/target, WRONG name.
        $decoy = new RelayRule();
        $decoy->forceFill(['machine_id' => $binding->relay_machine_id, 'name' => 'ENT-WRONG-NAME', 'transport' => 'tcp', 'listen_ip' => '0.0.0.0', 'listen_port' => $binding->ingress_port, 'target_type' => RelayRule::TARGET_NODE, 'target_node_id' => $binding->server_id, 'target_host' => (string) $invRule->target_ip, 'target_port' => (int) $invRule->target_port, 'rule_code' => 'RLDECOY1'])->save();
        // Second candidate: the true orphan.
        $orphan = new RelayRule();
        $orphan->forceFill(['machine_id' => $binding->relay_machine_id, 'name' => $m->ruleName($kit, EnterpriseInventoryNode::ROLE_PRIMARY), 'transport' => 'tcp', 'listen_ip' => '0.0.0.0', 'listen_port' => $binding->ingress_port, 'target_type' => RelayRule::TARGET_NODE, 'target_node_id' => $binding->server_id, 'target_host' => (string) $invRule->target_ip, 'target_port' => (int) $invRule->target_port, 'rule_code' => 'RLORPHAN1'])->save();

        $summary = $m->phaseRules(self::BATCH);
        $this->assertSame(1, $summary['adopted']);
        $this->assertSame($orphan->id, (int) $binding->fresh()->relay_rule_id);
    }

    // ---------- F-P-20-11 / F-P-20-12: template resolver ----------

    private function makeResolverFixture(string $backupStatus, ?string $backupAlias = 'ent-jp-tiktok-001.example.com'): ?array
    {
        $purpose = EnterprisePurpose::where('code', 'JP_TIKTOK')->firstOrFail();
        $kit = $this->makeBareKit($purpose->id);
        $rows = [
            [EnterpriseInventoryNode::ROLE_PRIMARY, EnterpriseEntryBinding::STATUS_COMPLETE, 'ent-jp-tiktok-001.example.com', 'ent-jp-tiktok-001a.example.com', 22],
            [EnterpriseInventoryNode::ROLE_BACKUP, $backupStatus, $backupAlias, 'ent-jp-tiktok-001b.example.com', 20],
        ];
        foreach ($rows as [$role, $status, $legacy, $alias, $machineId]) {
            $b = new EnterpriseEntryBinding();
            $b->forceFill(['kit_id' => $kit->id, 'node_role' => $role, 'status' => $status, 'legacy_dns_alias' => $legacy, 'dns_alias' => $alias, 'relay_machine_id' => $machineId, 'inventory_node_id' => 1, 'inventory_rule_id' => 1, 'server_id' => 1, 'ingress_port' => 21100 + $kit->id])->save();
        }
        return app(EnterpriseRelayTemplateResolver::class)->forPurpose($purpose->fresh());
    }

    public function test_template_resolver_uses_only_complete_bindings(): void
    {
        $this->assertNotNull($this->makeResolverFixture(EnterpriseEntryBinding::STATUS_COMPLETE));
    }

    public function test_template_resolver_ignores_failed_bindings(): void
    {
        // F-P-20-11 conflict-adjusted: FAILED bindings are excluded;
        // in-flight bindings still participate per the pinned
        // F-P-19-35 bootstrap contract (see build note §conflicts).
        $this->assertNull($this->makeResolverFixture(EnterpriseEntryBinding::STATUS_FAILED), 'a FAILED backup binding must not define the template (F-P-20-11)');
        $this->assertNotNull($this->makeResolverFixture(EnterpriseEntryBinding::STATUS_RULE_CREATED), 'in-flight template bindings must still bootstrap (F-P-19-35 pinned contract)');
    }

    public function test_template_resolver_rejects_missing_or_leading_dot_alias(): void
    {
        $this->assertNull($this->makeResolverFixture(EnterpriseEntryBinding::STATUS_COMPLETE, ''));
        $this->assertNull($this->makeResolverFixture(EnterpriseEntryBinding::STATUS_COMPLETE, '.example.com'));
    }

    // ---------- F-P-20-21 / F-P-20-22: sing-box probe ----------

    public function test_reality_probe_without_server_name_fails_with_the_real_cause(): void
    {
        $user = User::forceCreate(['email' => 'probe-' . Str::random(8) . '@example.test', 'password' => bcrypt('x'), 'uuid' => (string) Str::uuid(), 'token' => bin2hex(random_bytes(8))]);
        $server = Server::create(['name' => 'probe-node', 'type' => Server::TYPE_VLESS, 'host' => 'node.example.com', 'port' => '443', 'server_port' => 443, 'show' => false, 'enabled' => true, 'rate' => 1, 'protocol_settings' => [
            'network' => 'tcp', 'reality_settings' => ['public_key' => 'abc', 'short_id' => 'ab12'], 'utls' => ['fingerprint' => 'chrome'],
        ]]);
        $kit = $this->makeBareKit(EnterprisePurpose::where('code', 'JP_TIKTOK')->firstOrFail()->id);
        $node = EnterpriseInventoryNode::create(['kit_id' => $kit->id, 'server_id' => $server->id, 'node_role' => EnterpriseInventoryNode::ROLE_PRIMARY, 'port' => 443, 'dns_alias' => 'node.example.com']);
        $probe = new SingBoxKitProbe();
        $build = new \ReflectionMethod($probe, 'buildOutbound');
        $build->setAccessible(true);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('reality server_name is missing');
        $build->invoke($probe, $server, $node, $user);
    }

    public function test_ws_fallback_path_comes_from_config(): void
    {
        config(['suzu_endpoint.probe.ws_fallback_path' => '/CfgProbePath']);
        $user = User::forceCreate(['email' => 'probe2-' . Str::random(8) . '@example.test', 'password' => bcrypt('x'), 'uuid' => (string) Str::uuid(), 'token' => bin2hex(random_bytes(8))]);
        $server = Server::create(['name' => 'probe-ws', 'type' => Server::TYPE_VLESS, 'host' => 'ws.example.com', 'port' => '443', 'server_port' => 443, 'show' => false, 'enabled' => true, 'rate' => 1, 'protocol_settings' => [
            'network' => 'ws', 'tls_settings' => ['server_name' => 'ws.example.com'], 'network_settings' => ['headers' => ['Host' => 'ws.example.com']],
        ]]);
        $kit = $this->makeBareKit(EnterprisePurpose::where('code', 'JP_TIKTOK')->firstOrFail()->id);
        $node = EnterpriseInventoryNode::create(['kit_id' => $kit->id, 'server_id' => $server->id, 'node_role' => EnterpriseInventoryNode::ROLE_PRIMARY, 'port' => 443, 'dns_alias' => 'ws.example.com']);
        $probe = new SingBoxKitProbe();
        $build = new \ReflectionMethod($probe, 'buildOutbound');
        $build->setAccessible(true);
        $outbound = $build->invoke($probe, $server, $node, $user);
        $this->assertSame('/CfgProbePath', $outbound['transport']['path']);
    }

    // ---------- GiftCard fixtures ----------

    private function makeUser(array $overrides = []): User
    {
        return User::forceCreate(array_merge([
            'email' => 'p20-' . Str::random(10) . '@example.test', 'password' => bcrypt('password'),
            'uuid' => (string) Str::uuid(), 'token' => bin2hex(random_bytes(16)), 'balance' => 0,
            'commission_balance' => 0, 'transfer_enable' => 0, 'u' => 0, 'd' => 0, 'banned' => 0,
            'is_admin' => 0, 'is_staff' => 0, 'expired_at' => 0, 'remind_expire' => 1, 'remind_traffic' => 1,
            'created_at' => time(), 'updated_at' => time(),
        ], $overrides));
    }

    private function makePlan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'group_id' => null, 'transfer_enable' => 10, 'name' => 'P20 Plan ' . Str::random(6),
            'speed_limit' => null, 'show' => 1, 'sort' => 1, 'renew' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 10], 'reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY,
            'capacity_limit' => null, 'sell' => 1, 'device_limit' => 3,
            'enterprise_purpose_required' => false, 'machine_region_required' => false,
            'created_at' => time(), 'updated_at' => time(),
        ], $overrides));
    }

    private function makeCard(int $type, array $rewards, array $templateOverrides = []): array
    {
        $now = time();
        $template = GiftCardTemplate::create(array_merge([
            'name' => 'P20 Template ' . Str::random(6), 'description' => 'test', 'type' => $type, 'status' => 1,
            'conditions' => null, 'rewards' => $rewards, 'limits' => null, 'special_config' => null, 'admin_id' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ], $templateOverrides));
        $code = GiftCardCode::create([
            'template_id' => $template->id, 'code' => 'P20' . strtoupper(Str::random(10)),
            'status' => GiftCardCode::STATUS_UNUSED, 'usage_count' => 0, 'max_usage' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        return [$template, $code];
    }

    // ---------- F-P-20-23: eligibility judges the actual rewards ----------

    public function test_eligibility_uses_actual_rewards_plan_not_template_declaration(): void
    {
        $open = $this->makePlan();
        $restricted = $this->makePlan(['enterprise_purpose_required' => true]);
        [, $code] = $this->makeCard(GiftCardTemplate::TYPE_MYSTERY, [
            'plan_id' => $open->id,
            'random_rewards' => [['weight' => 1, 'plan_id' => $restricted->id]],
        ]);
        $service = (new GiftCardService($code->code))->setUser($this->makeUser());
        $eligibility = $service->checkUserEligibility();
        $this->assertFalse($eligibility['can_redeem'], 'mystery actual plan is restricted, so eligibility must refuse');
    }

    // ---------- F-P-20-25: festival bonus validation / clamping ----------

    public function test_festival_bonus_validates_and_clamps_dirty_config(): void
    {
        $user = $this->makeUser();
        $bonus = new \ReflectionMethod(GiftCardService::class, 'getFestivalBonus');
        $bonus->setAccessible(true);

        [, $codeA] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, ['balance' => 100], ['special_config' => ['start_time' => 'not-a-time', 'end_time' => 'also-bad', 'festival_bonus' => 5]]);
        $this->assertSame(1.0, $bonus->invoke((new GiftCardService($codeA->code))->setUser($user)));

        [, $codeB] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, ['balance' => 100], ['special_config' => ['start_time' => time() - 60, 'end_time' => time() + 60, 'festival_bonus' => 'abc']]);
        $this->assertSame(1.0, $bonus->invoke((new GiftCardService($codeB->code))->setUser($user)));

        [, $codeC] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, ['balance' => 100], ['special_config' => ['start_time' => time() - 60, 'end_time' => time() + 60, 'festival_bonus' => 999]]);
        $this->assertSame(10.0, $bonus->invoke((new GiftCardService($codeC->code))->setUser($user)));

        [, $codeD] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, ['balance' => 100], ['special_config' => ['start_time' => (string) (time() - 60), 'end_time' => (string) (time() + 60), 'festival_bonus' => '2.5']]);
        $this->assertSame(2.5, $bonus->invoke((new GiftCardService($codeD->code))->setUser($user)));
    }

    // ---------- F-P-20-26: getCodeInfo tolerates a missing plan_id ----------

    public function test_get_code_info_tolerates_missing_plan_id(): void
    {
        [, $code] = $this->makeCard(GiftCardTemplate::TYPE_PLAN, ['expire_days' => 30]);
        $info = (new GiftCardService($code->code))->getCodeInfo();
        $this->assertArrayNotHasKey('plan_info', $info);
        $this->assertSame($code->code, $info['code']);
    }

    // ---------- F-P-20-24: redeem with an inviter still completes (serial pairing) ----------

    public function test_redeem_with_inviter_completes_and_pays_both_sides(): void
    {
        $inviter = $this->makeUser();
        $user = $this->makeUser(['invite_user_id' => $inviter->id]);
        [, $code] = $this->makeCard(GiftCardTemplate::TYPE_GENERAL, ['balance' => 1000, 'invite_reward_rate' => 0.2]);
        $result = (new GiftCardService($code->code))->setUser($user)->redeem();
        $this->assertSame(1000, (int) $result['rewards']['balance']);
        $this->assertSame(1000, (int) $user->fresh()->balance);
        $this->assertSame(200, (int) $inviter->fresh()->balance);
    }
}

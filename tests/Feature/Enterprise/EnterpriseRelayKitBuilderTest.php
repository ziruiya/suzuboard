<?php

namespace Tests\Feature\Enterprise;

use App\Models\EnterpriseEntryBinding as Binding;
use App\Models\EnterpriseInventoryConfig;
use App\Models\EnterpriseInventoryKit as Kit;
use App\Models\EnterpriseInventoryLog;
use App\Models\EnterpriseInventoryNode as Node;
use App\Models\EnterpriseInventoryRule as InventoryRule;
use App\Models\EnterpriseKitContractSnapshot as Snapshot;
use App\Models\EnterpriseOrderIntent;
use App\Models\EnterprisePurpose;
use App\Models\Order;
use App\Models\Plan;
use App\Models\RelayConfigOutbox;
use App\Models\RelayRule;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\ServerMachine;
use App\Services\Enterprise\EnterpriseAssignmentService;
use App\Services\Enterprise\EnterpriseBlueprintEvaluator;
use App\Services\Enterprise\EnterpriseInventoryService;
use App\Services\Enterprise\EnterpriseKitBuildException;
use App\Services\Enterprise\EnterpriseKitBuilderService;
use App\Services\Enterprise\EnterpriseRelayDnsService;
use App\Services\Enterprise\EnterpriseRelayKitBuilderService;
use App\Services\Enterprise\EnterpriseRelayMigrationService;
use App\Services\Enterprise\EnterpriseReplenishmentService;
use App\Services\OrderService;
use App\Services\Relay\RelayMachineService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

class EnterpriseRelayKitBuilderTest extends EnterpriseTestCase
{
    private const LANDING_IP = '203.0.113.10';
    // RFC 5737 documentation addresses only (TEST-NET-3, 203.0.113.0/24):
    // relay fixture IPs must never be real/public addresses (F-TP-04-16).
    private const RELAY_IPS = ['primary' => '203.0.113.20', 'backup' => '203.0.113.21'];

    private Kit $template;
    private array $relays;
    private EnterpriseRelayKitBuilderService $builder;

    protected function setUp(): void
    {
        parent::setUp();
        config(['suzu_enterprise.build_verify_backoff_seconds' => [0, 0]]);
        Http::preventStrayRequests();
        $this->app->instance(EnterpriseRelayDnsService::class, new EnterpriseRelayDnsService('test-token', 'example.com'));
        $this->machine->update(['public_address' => self::LANDING_IP]);
        $this->landingPortSeq = 8500;
        $this->template = $this->buildReadyKit();
        foreach (self::RELAY_IPS as $role => $ip) {
            $relay = ServerMachine::create([
                'name' => "Relay {$role}", 'token' => Str::random(40), 'is_active' => true,
                'role' => ServerMachine::ROLE_RELAY, 'relay_tier' => 'small', 'relay_rules_limit' => 10,
                'public_address' => $role === 'primary' ? null : $ip,
            ]);
            $this->relays[$role] = app(RelayMachineService::class)->enable($relay);
        }
        $this->convertToTemplate($this->template);
        $this->builder = app(EnterpriseRelayKitBuilderService::class);
    }

    private function convertToTemplate(Kit $kit): void
    {
        foreach ($kit->nodes()->get() as $node) {
            $role = $node->node_role;
            $primary = $role === 'primary';
            $machine = $this->relays[$role];
            $legacyAlias = $node->dns_alias;
            $dot = strpos($legacyAlias, '.');
            $alias = substr_replace($legacyAlias, $primary ? 'b' : 'a', $dot, 0);
            $port = 21100 + $kit->id;
            $landing = $node->landing_port + ($primary ? 1 : -1);
            $node->update(['port' => $port, 'dns_alias' => $alias, 'landing_port' => $landing]);
            $node->server->update(['host' => $alias, 'port' => $port, 'server_port' => $landing]);
            $rule = $kit->rules()->where('node_role', $role)->sole();
            $relay = RelayRule::forceCreate([
                'machine_id' => $machine->id, 'rule_code' => Str::random(24),
                'name' => app(EnterpriseRelayMigrationService::class)->ruleName($kit, $role),
                'listen_port' => $port, 'listen_ip' => '0.0.0.0', 'transport' => 'tcp',
                'target_type' => RelayRule::TARGET_NODE, 'target_node_id' => $node->server_id,
                'target_host' => $rule->target_ip, 'target_port' => $landing,
                'enabled' => false, 'status' => RelayRule::STATUS_DOWN,
            ]);
            $rule->update(['provider' => 'relay', 'public_entry_port' => $port, 'target_port' => $landing,
                'relay_rule_id' => $relay->id, 'provider_rule_ref' => $relay->rule_code]);
            Binding::create([
                'kit_id' => $kit->id, 'node_role' => $role, 'inventory_node_id' => $node->id,
                'inventory_rule_id' => $rule->id, 'server_id' => $node->server_id,
                'relay_machine_id' => $machine->id, 'relay_rule_id' => $relay->id, 'ingress_port' => $port,
                'dns_alias' => $alias, 'legacy_dns_alias' => $legacyAlias, 'dns_record_id' => "template-{$role}",
                'status' => Binding::STATUS_COMPLETE,
            ]);
            Snapshot::where('kit_id', $kit->id)->where('server_id', $node->server_id)
                ->update(['entry_address' => $alias, 'entry_port' => $port, 'dns_alias' => $alias, 'target_port' => $landing]);
        }
    }

    private function bindings(Kit $kit): Collection
    {
        return Binding::where('kit_id', $kit->id)->get()->keyBy('node_role');
    }

    private function ack(Kit $kit): void
    {
        foreach ($this->bindings($kit) as $binding) {
            $rule = $binding->relayRule;
            $this->assertGreaterThan(0, $rule->config_version);
            $rule->forceFill(['status' => RelayRule::STATUS_APPLIED])->save();
            $binding->relayMachine->update(['relay_applied_version' => $rule->config_version]);
        }
    }

    private function fakeDns(array $extraRecords = [], bool $failFirstReadback = false): void
    {
        $records = [];
        foreach ($this->bindings($this->template) as $role => $binding) {
            $records[$binding->dns_alias] = [
                'id' => "template-{$role}", 'type' => 'A', 'name' => $binding->dns_alias, 'content' => self::RELAY_IPS[$role],
            ];
        }
        $records = array_replace($records, $extraRecords);
        Http::fake(function (Request $request) use (&$records, &$failFirstReadback) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if (str_ends_with($path, '/zones')) {
                return Http::response(['result' => [['id' => 'test-zone']]]);
            }
            if ($request->method() === 'POST') {
                $record = [...$request->data(), 'id' => 'new-' . $request['name']];
                $records[$record['name']] = $record;
                return Http::response(['result' => $record]);
            }
            if ($request->method() !== 'GET') {
                $this->fail('Unexpected DNS mutation: ' . $request->method());
            }
            if (str_ends_with($path, '/dns_records')) {
                parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
                $record = $records[$query['name']] ?? null;
                return Http::response(['result' => $record ? [$record] : []]);
            }
            if ($failFirstReadback) {
                $failFirstReadback = false;
                return Http::response([], 500);
            }
            foreach ($records as $record) {
                if (($record['id'] ?? null) === basename($path)) {
                    return Http::response(['result' => $record]);
                }
            }
            return Http::response([], 404);
        });
    }

    private function rowCounts(): array
    {
        return array_map(fn ($model) => $model::count(), [
            Kit::class, ServerGroup::class, Server::class, Node::class, InventoryRule::class,
            Binding::class, RelayRule::class, RelayConfigOutbox::class, Snapshot::class,
        ]);
    }

    public function test_relay_fixture_ips_are_documentation_addresses_only(): void
    {
        // F-TP-04-16: fixture relay IPs double as machine public_address and
        // DNS A-record targets, so a real address here would publish a live
        // relay endpoint. Only RFC 5737 documentation ranges are allowed.
        $documentation = ['192.0.2.', '198.51.100.', '203.0.113.'];
        foreach (self::RELAY_IPS as $role => $ip) {
            $this->assertTrue(
                collect($documentation)->contains(fn (string $prefix) => str_starts_with($ip, $prefix)),
                "RELAY_IPS[{$role}]={$ip} is not an RFC 5737 documentation address"
            );
        }
        $this->assertSame(count(self::RELAY_IPS), count(array_unique(self::RELAY_IPS)), 'RELAY_IPS roles must not share an address');
        $this->assertNotContains(self::LANDING_IP, self::RELAY_IPS);
    }

    public function test_reality_kit_builds_and_advances_to_assignable_ready_stock(): void
    {
        $kit = $this->builder->buildRelayKit($this->purpose);
        $this->assertSame(Kit::STATUS_BUILDING, $kit->status);
        $this->assertSame(2, $kit->sequence);
        $this->assertSame(1, $kit->current_contract_version);
        // R2-P3-063 (F-P-19-30): relay group names use the same zero-padded #%03d format as the legacy builder.
        $this->assertSame('[STOCK] ENT-JP_TIKTOK-#002', $kit->group->name);
        $this->assertDatabaseHas((new EnterpriseInventoryLog())->getTable(), ['kit_id' => $kit->id, 'event' => 'kit.built']);
        $this->assertCount(2, $this->bindings($kit));
        $this->assertCount(2, $kit->nodes);
        $this->assertCount(2, $kit->rules);
        $this->assertSame(2, Snapshot::where('kit_id', $kit->id)->count());
        foreach ($this->bindings($kit) as $role => $binding) {
            $primary = $role === 'primary';
            $entry = 21100 + $kit->id;
            $landing = $primary ? 8504 : 8503;
            $alias = 'ent-jp-tiktok-002' . ($primary ? 'b' : 'a') . '.ent.example.com';
            $this->assertSame('ent-jp-tiktok-002.ent.example.com', $binding->legacy_dns_alias);
            $this->assertSame($alias, $binding->dns_alias);
            $this->assertSame($entry, $binding->ingress_port);
            $this->assertSame($this->relays[$role]->id, $binding->relay_machine_id);
            $this->assertSame(Binding::STATUS_RULE_CREATED, $binding->status);
            $this->assertNull($binding->dns_record_id);

            $node = $kit->nodes->firstWhere('node_role', $role);
            $server = $node->server;
            $this->assertSame([$node->id, $server->id], [$binding->inventory_node_id, $binding->server_id]);
            $this->assertSame([$alias, $entry, $landing], [$node->dns_alias, $node->port, $node->landing_port]);
            $this->assertSame([$alias, $entry, $landing], [$server->host, (int) $server->port, (int) $server->server_port]);
            $this->assertSame($this->machine->id, $server->machine_id);
            $this->assertSame([(string) $kit->stock_group_id], $server->group_ids);
            $this->assertSame($primary ? 321 : 322, $server->sort);

            $rule = $kit->rules->firstWhere('node_role', $role);
            $relay = $binding->relayRule;
            $this->assertSame($rule->id, $binding->inventory_rule_id);
            $this->assertSame(['relay', 1, $entry, self::LANDING_IP, $landing, InventoryRule::STATUS_IN_USE, $relay->rule_code, $relay->id],
                [$rule->provider, $rule->rule_slot, $rule->public_entry_port, $rule->target_ip, $rule->target_port, $rule->status,
                    $rule->provider_rule_ref, $rule->relay_rule_id]);
            $this->assertSame('ENT-JP-TIKTOK-K' . $kit->id . ($primary ? '-P' : '-B'), $relay->name);
            $this->assertSame([$binding->relay_machine_id, 'tcp', '0.0.0.0', $entry, RelayRule::TARGET_NODE, $server->id, self::LANDING_IP, $landing],
                [$relay->machine_id, $relay->transport, $relay->listen_ip, $relay->listen_port, $relay->target_type,
                    $relay->target_node_id, $relay->target_host, $relay->target_port]);

            $snapshot = Snapshot::where('kit_id', $kit->id)->where('server_id', $server->id)->sole();
            $settings = $server->protocol_settings['reality_settings'];
            $this->assertSame([1, $alias, $entry, $alias, self::LANDING_IP, $landing, 'www.icloud.com', $settings['public_key'], $settings['short_id']],
                [$snapshot->contract_version, $snapshot->entry_address, $snapshot->entry_port, $snapshot->dns_alias,
                    $snapshot->target_ip, $snapshot->target_port, $snapshot->sni, $snapshot->public_key, $snapshot->short_id]);
        }
        $this->fakeDns();
        $this->assertSame('waiting_ack', $this->builder->advanceKit($kit)['state']);
        Http::assertNothingSent();
        $this->ack($kit);
        $this->assertSame('ready', $this->builder->advanceKit($kit)['state']);
        $this->assertSame(Kit::STATUS_READY, $kit->refresh()->status);
        foreach ($this->bindings($kit) as $binding) {
            $this->assertSame(Binding::STATUS_COMPLETE, $binding->status);
            $this->assertSame('new-' . $binding->dns_alias, $binding->dns_record_id);
        }
        $result = app(EnterpriseBlueprintEvaluator::class)->evaluate($this->purpose);
        $this->assertSame('COMPLETE', $result['structure']['verdict']);
        $this->assertSame('COMPLETE', $result['structure']['kits'][$kit->id]['verdict']);
        $this->assertSame(2, $result['stock']['ready']);
        $this->assertSame(2, $this->purpose->config()->sole()->current_level);
        $counts = $this->rowCounts();
        $this->assertSame('ready', $this->builder->advanceKit($kit)['state']);
        $this->assertSame('ready', $this->builder->advanceKit($kit)['state']);
        $this->assertSame($counts, $this->rowCounts());
        $posts = Http::recorded(fn (Request $request) => $request->method() === 'POST')->pluck('0')->mapWithKeys(
            fn (Request $request) => [$request['name'] => $request['content']]
        );
        $this->assertCount(2, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
        foreach ($this->bindings($kit) as $role => $binding) {
            $this->assertSame(self::RELAY_IPS[$role], $posts[$binding->dns_alias]);
        }

        // F-TP-04-17: exercise the assignment snapshot gate through the
        // FULL public path — createFromRequest (which holds a READY kit
        // via holdForOrder) then OrderService::open(), the paid()-chain
        // entry that internally runs assignWithinOpen -> claimKit ->
        // captureAssignmentSnapshot with every precondition in force.
        // Never reflect into the private capture method again.
        // The setUp template kit is retired first so pickReadyKit
        // (orderBy id) deterministically holds THIS kit.
        Kit::withoutStatusGuard(function () {
            $this->template->forceFill(['status' => Kit::STATUS_RETIRED])->save();
        });
        $user = $this->makeUser();
        $order = OrderService::createFromRequest($user, $this->enterprisePlan, Plan::PERIOD_MONTHLY, null, 'JP_TIKTOK');
        $intent = EnterpriseOrderIntent::where('order_id', $order->id)->first();
        $this->assertSame($kit->id, (int) $intent->kit_id);
        $order->status = Order::STATUS_PROCESSING;
        $order->paid_at = time();
        $order->save();
        (new OrderService($order->fresh()))->open();
        $this->assertSame(Kit::STATUS_ASSIGNED, $kit->fresh()->status);
        $this->assertSame(2, (int) $kit->fresh()->current_contract_version);
        $v2 = Snapshot::where('kit_id', $kit->id)->where('contract_version', 2)->get();
        $this->assertCount(2, $v2);
        foreach ($v2 as $row) {
            // R5: F-D-02-53 (R2-P2-003) - the assignment snapshot binds the
            // buyer credential by its SHA-256 hash, never the plaintext
            // uuid (the pin EntR4SnapshotTest holds for the same write).
            $this->assertSame(hash('sha256', $user->uuid), $row->uuid);
            $this->assertNotSame($user->uuid, $row->uuid);
        }
        $this->assertSame($kit->id, (int) $user->fresh()->enterprise_kit_id);
    }

    public function test_sw1_alias_is_used_for_host_sni_and_certificate(): void
    {
        $this->purpose->update(['protocol' => EnterprisePurpose::PROTOCOL_SW1]);
        $kit = app(EnterpriseKitBuilderService::class)->buildKit($this->purpose);
        foreach ($kit->nodes as $node) {
            $settings = $node->server->protocol_settings;
            $this->assertSame($node->dns_alias, $node->server->host);
            $this->assertSame($node->dns_alias, $settings['network_settings']['headers']['Host']);
            $this->assertSame($node->dns_alias, $settings['tls_settings']['server_name']);
            $this->assertSame($node->dns_alias, $node->server->cert_config['domain']);
            $snapshot = Snapshot::where('kit_id', $kit->id)->where('server_id', $node->server_id)->sole();
            $this->assertSame($node->dns_alias, $snapshot->sni);
            $this->assertNull($snapshot->public_key);
            $this->assertNull($snapshot->short_id);
        }
    }

    public function test_replenishment_counts_in_flight_stock_and_sweep_advances_it(): void
    {
        EnterpriseInventoryConfig::where('purpose_id', $this->purpose->id)->update(['target_level' => 2]);
        $replenishment = app(EnterpriseReplenishmentService::class);
        $kit = $replenishment->replenishIfNeeded($this->purpose);
        $this->assertInstanceOf(Kit::class, $kit);
        $counts = $this->rowCounts();
        $this->assertNull($replenishment->replenishIfNeeded($this->purpose));
        $this->assertSame($counts, $this->rowCounts());
        $this->assertSame(2, $this->purpose->kits()->count());
        $this->assertSame(1, $this->builder->advanceInFlightKits()['waiting_ack']);
        $this->ack($kit);
        $this->fakeDns();
        $this->assertSame(1, $this->builder->advanceInFlightKits()['ready']);
        $this->assertSame(0, array_sum($this->builder->advanceInFlightKits()));
    }

    public function test_sweep_verifies_a_kit_with_already_completed_bindings(): void
    {
        $kit = $this->builder->buildRelayKit($this->purpose);
        $this->ack($kit);
        $bindings = $this->bindings($kit);
        $this->assertCount(2, $bindings);
        foreach ($bindings as $binding) {
            $binding->update(['status' => Binding::STATUS_COMPLETE, 'dns_record_id' => "completed-{$binding->node_role}"]);
        }
        app(EnterpriseInventoryService::class)->transition($kit, Kit::STATUS_VERIFYING, 'kit.verifying');

        $this->assertSame(1, $this->builder->advanceInFlightKits()['ready']);
        $this->assertSame(Kit::STATUS_READY, $kit->refresh()->status);
        $this->assertSame(0, array_sum($this->builder->advanceInFlightKits()));
    }

    public function test_zero_gap_creates_no_stock(): void
    {
        EnterpriseInventoryConfig::where('purpose_id', $this->purpose->id)->update(['target_level' => 1]);
        $counts = $this->rowCounts();
        $this->assertNull(app(EnterpriseReplenishmentService::class)->replenishIfNeeded($this->purpose));
        $this->assertSame($counts, $this->rowCounts());
    }

    public function test_full_backup_relay_blocks_replenishment_without_writes(): void
    {
        $this->relays['backup']->update(['relay_rules_limit' => 1]);
        $counts = $this->rowCounts();
        $eligibility = app(EnterpriseBlueprintEvaluator::class)->evaluate($this->purpose)['eligibility'];
        $this->assertTrue($eligibility['factors']['R']);
        $this->assertFalse($eligibility['factors']['C']);
        $this->assertNull(app(EnterpriseReplenishmentService::class)->replenishIfNeeded($this->purpose));
        $this->assertSame($counts, $this->rowCounts());
        $this->assertSame(1, $this->relays['backup']->fresh()->relay_rules_limit);
    }

    public function test_ingress_collision_rolls_back_group_and_kit(): void
    {
        $rule = $this->bindings($this->template)['backup']->relayRule->replicate();
        $rule->rule_code = Str::random(24);
        $rule->listen_port = 21100 + $this->template->id + 1;
        $rule->save();
        $counts = $this->rowCounts();
        $this->expectException(EnterpriseKitBuildException::class);
        $this->expectExceptionMessage('Ingress port');
        try {
            $this->builder->buildRelayKit($this->purpose);
        } finally {
            $this->assertSame($counts, $this->rowCounts());
        }
    }

    public function test_failed_second_rule_rolls_back_first_rule_and_publish(): void
    {
        $this->relays['backup']->update(['relay_enabled' => false]);
        $counts = $this->rowCounts();
        $version = $this->relays['primary']->fresh()->relay_config_version;
        $this->expectException(EnterpriseKitBuildException::class);
        $this->expectExceptionMessage('machine is not an active relay machine');
        try {
            $this->builder->buildRelayKit($this->purpose);
        } finally {
            $this->assertSame($counts, $this->rowCounts());
            $this->assertSame($version, $this->relays['primary']->fresh()->relay_config_version);
        }
    }

    public function test_broken_ack_fails_closed_and_blocks_the_next_build(): void
    {
        $kit = $this->builder->buildRelayKit($this->purpose);
        $this->ack($kit);
        $bindings = $this->bindings($kit);
        $binding = $bindings['primary'];
        $backup = $bindings['backup'];
        $backupRule = $backup->relayRule;
        $backup->relayMachine->update(['relay_applied_version' => 0]);
        $binding->relayRule->forceFill(['status' => RelayRule::STATUS_BROKEN])->save();
        $this->fakeDns();
        $this->assertSame('failed', $this->builder->advanceKit($kit)['state']);
        $this->assertSame(Binding::STATUS_FAILED, $binding->refresh()->status);
        $this->assertNotEmpty($binding->last_error);
        $this->assertSame(Kit::STATUS_BUILDING, $kit->refresh()->status);
        $evaluator = app(EnterpriseBlueprintEvaluator::class);
        $result = $evaluator->evaluate($this->purpose)['structure']['kits'][$kit->id];
        $this->assertSame('INCOMPLETE', $result['verdict']);
        $this->assertContains('KIT_BINDING_FAILED', $result['reasons']);
        $this->assertFalse($evaluator->buildGate($this->purpose)['passes']);
        $backupStatus = $backup->refresh()->status;
        $this->assertSame(Binding::STATUS_RULE_CREATED, $backupStatus);
        $backup->relayMachine->update(['relay_applied_version' => $backupRule->config_version]);
        $this->assertSame('failed', $this->builder->advanceKit($kit)['state']);
        $this->assertSame($backupStatus, $backup->refresh()->status);
        $this->assertSame(1, $this->builder->advanceInFlightKits()['failed']);
        $this->assertSame($backupStatus, $backup->refresh()->status);
        $this->assertSame(Kit::STATUS_BUILDING, $kit->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_inconsistent_primary_machine_has_no_legal_template(): void
    {
        $other = $this->relays['primary']->replicate();
        $other->token = Str::random(40);
        $other->save();
        $second = $this->builder->buildRelayKit($this->purpose);
        $primary = $this->bindings($second)['primary'];
        $primary->update(['relay_machine_id' => $other->id]);
        $primary->relayRule->update(['machine_id' => $other->id]);
        $this->assertTrue(app(EnterpriseBlueprintEvaluator::class)->buildGate($this->purpose)['passes']);
        $result = app(EnterpriseBlueprintEvaluator::class)->evaluate($this->purpose);
        $this->assertFalse($result['eligibility']['factors']['R']);
        $this->assertContains('NO_LEGAL_PATH', $result['eligibility']['reasons']);
        $counts = $this->rowCounts();
        try {
            app(EnterpriseKitBuilderService::class)->buildKit($this->purpose);
            $this->fail('Inconsistent relay template was accepted');
        } catch (EnterpriseKitBuildException) {
            $this->assertSame($counts, $this->rowCounts());
        }
    }

    public function test_cross_role_alias_letter_collision_blocks_build_without_writes(): void
    {
        $bindings = $this->bindings($this->template);
        $backup = $bindings['backup'];
        $alias = $bindings['primary']->dns_alias;
        $backup->update(['dns_alias' => $alias]);
        Node::findOrFail($backup->inventory_node_id)->update(['dns_alias' => $alias]);
        Server::findOrFail($backup->server_id)->update(['host' => $alias]);
        Snapshot::where('kit_id', $this->template->id)->where('server_id', $backup->server_id)
            ->update(['entry_address' => $alias, 'dns_alias' => $alias]);

        $evaluator = app(EnterpriseBlueprintEvaluator::class);
        $this->assertTrue($evaluator->buildGate($this->purpose)['passes']);
        $this->assertFalse($evaluator->evaluate($this->purpose)['eligibility']['factors']['R']);
        $counts = $this->rowCounts();
        try {
            app(EnterpriseKitBuilderService::class)->buildKit($this->purpose);
            $this->fail('Cross-role alias letter collision was accepted');
        } catch (EnterpriseKitBuildException $e) {
            $this->assertStringContainsString('No consistent relay template', $e->getMessage());
            $this->assertSame($counts, $this->rowCounts());
        }
    }

    public function test_missing_reference_record_fails_even_with_configured_relay_address(): void
    {
        $reference = $this->bindings($this->template)['primary'];
        $reference->relayMachine->update(['public_address' => self::RELAY_IPS['primary']]);
        $this->fakeDns([$reference->dns_alias => null]);

        $this->assertPrimaryDnsTargetFails();
    }

    public function test_conflicting_reference_records_fail(): void
    {
        $other = $this->builder->buildRelayKit($this->purpose);
        $reference = $this->bindings($other)['primary'];
        $reference->update(['status' => Binding::STATUS_COMPLETE, 'dns_record_id' => 'other-primary']);
        $alias = $reference->dns_alias;
        $this->fakeDns([$alias => [
            'id' => 'other-primary', 'name' => $alias, 'type' => 'A', 'content' => '192.0.2.90',
        ]]);

        $this->assertPrimaryDnsTargetFails();
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'name=' . $alias));
    }

    public function test_configured_relay_address_conflicting_with_reference_fails(): void
    {
        $this->relays['primary']->update(['public_address' => '192.0.2.90']);
        $this->fakeDns();

        $this->assertPrimaryDnsTargetFails();
    }

    public static function malformedReferenceRecords(): array
    {
        return [
            'wrong name' => ['name', 'wrong.example.com'],
            'wrong type' => ['type', 'AAAA'],
            'non-IPv4 content' => ['content', '2001:db8::1'],
        ];
    }

    #[DataProvider('malformedReferenceRecords')]
    public function test_malformed_reference_record_fails(string $field, string $value): void
    {
        $alias = $this->bindings($this->template)['primary']->dns_alias;
        $this->relays['primary']->update(['public_address' => self::RELAY_IPS['primary']]);
        $record = ['id' => 'primary', 'name' => $alias, 'type' => 'A', 'content' => self::RELAY_IPS['primary']];
        $record[$field] = $value;
        $this->fakeDns([$alias => $record]);

        $this->assertPrimaryDnsTargetFails();
    }

    public function test_first_kit_without_any_complete_reference_bootstraps_from_configured_relay_address(): void
    {
        // F-P-19-35: no COMPLETE reference binding exists for either
        // machine+role (the template bindings are not COMPLETE), so
        // dnsTarget must bootstrap from each relay machine's own
        // configured public_address instead of returning null.
        Binding::where('kit_id', $this->template->id)->update(['status' => Binding::STATUS_RULE_CREATED]);
        $this->relays['primary']->update(['public_address' => self::RELAY_IPS['primary']]);

        $kit = $this->builder->buildRelayKit($this->purpose);
        $this->ack($kit);
        $this->fakeDns();

        $this->assertSame('ready', $this->builder->advanceKit($kit)['state']);
        $this->assertSame(Kit::STATUS_READY, $kit->refresh()->status);
        foreach ($this->bindings($kit) as $binding) {
            $this->assertSame(Binding::STATUS_COMPLETE, $binding->status);
            $this->assertSame('new-' . $binding->dns_alias, $binding->dns_record_id);
        }
        $posts = Http::recorded(fn (Request $request) => $request->method() === 'POST')->pluck('0')->mapWithKeys(
            fn (Request $request) => [$request['name'] => $request['content']]
        );
        foreach ($this->bindings($kit) as $role => $binding) {
            $this->assertSame(self::RELAY_IPS[$role], $posts[$binding->dns_alias]);
        }
    }

    public function test_reference_binding_still_supplies_target_when_configured_address_missing(): void
    {
        // With a COMPLETE reference binding present, behaviour is
        // unchanged: the target comes from the reference DNS record even
        // when the relay machine has no configured public_address
        // (primary is created with a null public_address in setUp).
        $this->assertNull($this->relays['primary']->fresh()->public_address);

        $kit = $this->builder->buildRelayKit($this->purpose);
        $this->ack($kit);
        $this->fakeDns();

        $this->assertSame('ready', $this->builder->advanceKit($kit)['state']);
        $posts = Http::recorded(fn (Request $request) => $request->method() === 'POST')->pluck('0')->mapWithKeys(
            fn (Request $request) => [$request['name'] => $request['content']]
        );
        foreach ($this->bindings($kit) as $role => $binding) {
            $this->assertSame(Binding::STATUS_COMPLETE, $binding->status);
            $this->assertSame(self::RELAY_IPS[$role], $posts[$binding->dns_alias]);
        }
    }

    public function test_first_kit_without_reference_and_without_configured_address_fails_with_identifiable_error(): void
    {
        // Bootstrap has nothing to draw on: no COMPLETE reference and no
        // configured public_address for the primary relay machine. The
        // binding must still fail explicitly, not silently succeed.
        Binding::where('kit_id', $this->template->id)->update(['status' => Binding::STATUS_RULE_CREATED]);
        $this->relays['primary']->update(['public_address' => null]);

        $kit = $this->builder->buildRelayKit($this->purpose);
        $this->ack($kit);
        $this->fakeDns();

        $this->assertSame('failed', $this->builder->advanceKit($kit)['state']);
        $binding = $this->bindings($kit)['primary'];
        $this->assertSame(Binding::STATUS_FAILED, $binding->status);
        $this->assertStringContainsString('No consistent relay A record target', $binding->last_error);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    private function assertPrimaryDnsTargetFails(): void
    {
        $kit = $this->builder->buildRelayKit($this->purpose);
        $this->ack($kit);
        $this->assertSame('failed', $this->builder->advanceKit($kit)['state']);
        $binding = $this->bindings($kit)['primary'];
        $this->assertSame(Binding::STATUS_FAILED, $binding->status);
        $this->assertStringContainsString('No consistent relay A record target', $binding->last_error);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    public function test_failed_reference_lookups_wait_and_retry_to_completion(): void
    {
        $kit = $this->builder->buildRelayKit($this->purpose);
        $this->ack($kit);
        $unavailable = true;
        $this->fakeUnavailableDnsLookups($unavailable);
        $this->fakeDns();

        $this->assertSame('waiting_dns', $this->builder->advanceKit($kit)['state']);
        foreach ($this->bindings($kit) as $binding) {
            $this->assertSame(Binding::STATUS_SNAPSHOT_DONE, $binding->status);
            $this->assertStringContainsString('Cloudflare record lookup failed', $binding->last_error);
        }
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');

        $unavailable = false;
        $this->assertSame('ready', $this->builder->advanceKit($kit)['state']);
        foreach ($this->bindings($kit) as $binding) {
            $this->assertSame(Binding::STATUS_COMPLETE, $binding->status);
        }
    }

    private function fakeUnavailableDnsLookups(bool &$unavailable): void
    {
        Http::fake(function (Request $request) use (&$unavailable) {
            if ($unavailable && str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/dns_records')
                && str_contains($request->url(), 'type=A')) {
                return Http::response([], 500);
            }

            return null;
        });
    }

    public static function bindingFactDrifts(): array
    {
        return [
            'inventory rule target port' => [InventoryRule::class, 'target_port', 9999, 'Inventory rule'],
            'inventory rule provider' => [InventoryRule::class, 'provider', 'csmzzmb', 'Inventory rule'],
            'server landing port' => [Server::class, 'server_port', 9999, 'Server'],
            'node landing port' => [Node::class, 'landing_port', 9999, 'Inventory rule'],
            'relay rule target node' => [RelayRule::class, 'target_node_id', 0, 'Relay rule'],
            'relay rule target host' => [RelayRule::class, 'target_host', '192.0.2.99', 'Relay rule'],
            'relay rule target port' => [RelayRule::class, 'target_port', 9999, 'Relay rule'],
            'snapshot entry port' => [Snapshot::class, 'entry_port', 9999, 'Current contract snapshot'],
        ];
    }

    #[DataProvider('bindingFactDrifts')]
    public function test_applied_binding_fact_drift_blocks_dns(string $model, string $field, mixed $value, string $detail): void
    {
        $kit = $this->builder->buildRelayKit($this->purpose);
        $this->ack($kit);
        $binding = $this->bindings($kit)['backup'];
        $binding->update(['status' => Binding::STATUS_APPLIED]);
        $row = match ($model) {
            InventoryRule::class => InventoryRule::whereKey($binding->inventory_rule_id),
            Server::class => Server::whereKey($binding->server_id),
            Node::class => Node::whereKey($binding->inventory_node_id),
            RelayRule::class => RelayRule::whereKey($binding->relay_rule_id),
            Snapshot::class => Snapshot::where('kit_id', $kit->id)->where('server_id', $binding->server_id),
        };
        $this->assertSame(1, $row->update([$field => $value]));
        $this->fakeDns();

        $this->assertSame('failed', $this->builder->advanceKit($kit)['state']);
        $this->assertSame(Binding::STATUS_FAILED, $binding->refresh()->status);
        $this->assertStringContainsString($detail, $binding->last_error);
        Http::assertNothingSent();
    }

    public function test_dns_retry_revalidates_snapshot_done_binding_facts_before_dns(): void
    {
        $kit = $this->builder->buildRelayKit($this->purpose);
        $this->ack($kit);
        $unavailable = true;
        $this->fakeUnavailableDnsLookups($unavailable);
        $this->fakeDns();

        $this->assertSame('waiting_dns', $this->builder->advanceKit($kit)['state']);
        $binding = $this->bindings($kit)['backup'];
        $this->assertSame(Binding::STATUS_SNAPSHOT_DONE, $binding->status);
        InventoryRule::findOrFail($binding->inventory_rule_id)->update(['target_ip' => '192.0.2.90']);
        $unavailable = false;

        $this->assertSame('failed', $this->builder->advanceKit($kit)['state']);
        $this->assertSame(Binding::STATUS_FAILED, $binding->refresh()->status);
        $this->assertStringContainsString('Inventory rule', $binding->last_error);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    public function test_existing_conflicting_dns_record_is_never_modified(): void
    {
        $kit = $this->builder->buildRelayKit($this->purpose);
        $this->ack($kit);
        $binding = $this->bindings($kit)['primary'];
        $this->fakeDns([$binding->dns_alias => [
            'id' => 'conflict', 'name' => $binding->dns_alias, 'type' => 'A', 'content' => '192.0.2.90',
        ]]);
        $this->assertSame('failed', $this->builder->advanceKit($kit)['state']);
        $this->assertSame(Binding::STATUS_FAILED, $binding->refresh()->status);
        $this->assertStringContainsString('conflict', $binding->last_error);
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    public function test_landing_ports_continue_across_purposes_and_skip_occupied_pairs(): void
    {
        $other = EnterprisePurpose::where('code', 'HK_TRADE')->sole();
        $other->update(['machine_id' => $this->machine->id, 'entry_provider' => $this->purpose->entry_provider,
            'entry_host' => $this->purpose->entry_host, 'dns_alias_suffix' => $this->purpose->dns_alias_suffix]);
        for ($i = 0; $i < 5; $i++) {
            $this->buildReadyKit($other);
        }
        $kit = $this->builder->buildRelayKit($this->purpose);
        $this->assertEquals(['primary' => 8514, 'backup' => 8513], $kit->nodes->pluck('landing_port', 'node_role')->all());
        $this->makePlainServer([], ['machine_id' => $this->machine->id, 'server_port' => 8516]);
        $next = $this->builder->buildRelayKit($this->purpose);
        $this->assertEquals(['primary' => 8518, 'backup' => 8517], $next->nodes->pluck('landing_port', 'node_role')->all());
    }

    public function test_dns_readback_failure_waits_and_retry_adopts_without_duplicate_post(): void
    {
        $kit = $this->builder->buildRelayKit($this->purpose);
        $this->ack($kit);
        $this->fakeDns(failFirstReadback: true);
        $result = $this->builder->advanceKit($kit);
        $this->assertSame('waiting_dns', $result['state']);
        $this->assertSame('waiting_dns', $result['bindings']['primary']);
        $binding = $this->bindings($kit)['primary'];
        $this->assertSame(Binding::STATUS_SNAPSHOT_DONE, $binding->status);
        $this->assertNotEmpty($binding->last_error);
        $this->assertSame('ready', $this->builder->advanceKit($kit)['state']);
        $this->assertSame(Binding::STATUS_COMPLETE, $binding->refresh()->status);
        $this->assertNull($binding->last_error);
        $this->assertCount(2, Http::recorded(fn (Request $request) => $request->method() === 'POST'));
    }
}

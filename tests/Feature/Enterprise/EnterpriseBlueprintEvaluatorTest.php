<?php

namespace Tests\Feature\Enterprise;

use App\Models\EnterpriseEntryBinding as Binding;
use App\Models\EnterpriseInventoryAlert as Alert;
use App\Models\EnterpriseInventoryConfig;
use App\Models\EnterpriseInventoryKit as Kit;
use App\Models\EnterpriseInventoryLog as Log;
use App\Models\EnterpriseInventoryNode as Node;
use App\Models\EnterpriseInventoryRule as Rule;
use App\Models\EnterpriseKitContractSnapshot as Snapshot;
use App\Models\EnterpriseMigrationStep;
use App\Models\EnterprisePurpose;
use App\Models\RelayRule;
use App\Models\ServerMachine;
use App\Services\Enterprise\EnterpriseBlueprintAlertService;
use App\Services\Enterprise\EnterpriseBlueprintEvaluator;
use App\Services\Enterprise\EnterpriseKitBuilderService;
use App\Services\Enterprise\EnterpriseRelayMigrationService;
use App\Services\Enterprise\EnterpriseReplenishmentService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EnterpriseBlueprintEvaluatorTest extends EnterpriseTestCase
{

    private ServerMachine $relay;
    private ServerMachine $backupRelay;
    private int $port = 20000;

    protected function setUp(): void
    {
        parent::setUp();

        $makeRelay = fn (string $name) => ServerMachine::create([
            'name' => $name, 'token' => Str::random(40),
            'is_active' => true, 'role' => ServerMachine::ROLE_RELAY,
            'relay_rules_limit' => 100,
        ]);
        $this->relay = $makeRelay('Primary relay');
        $this->backupRelay = $makeRelay('Backup relay');
    }

    private function kit(
        string $status = Kit::STATUS_READY,
        ?EnterprisePurpose $purpose = null,
        array $roles = ['primary', 'backup'],
        bool $migrated = true,
    ): Kit {
        $purpose ??= $this->purpose;
        $group = $this->makeGroup('Blueprint stock');
        $kit = Kit::create([
            'purpose_id' => $purpose->id, 'sequence' => $purpose->kits()->count() + 1,
            'status' => $status, 'stock_group_id' => $group->id, 'current_contract_version' => 2,
        ]);
        foreach ($roles as $role) {
            $port = $this->port++;
            $letter = $role === 'primary' ? 'b' : 'a';
            $alias = "kit-{$kit->id}{$letter}.example.test";
            $legacyAlias = "kit-{$kit->id}.example.test";
            $machine = $role === 'primary' ? $this->relay : $this->backupRelay;
            $server = $this->makePlainServer([$group->id], ['host' => $alias]);
            $node = Node::create([
                'kit_id' => $kit->id, 'node_role' => $role, 'server_id' => $server->id,
                'port' => $port, 'landing_port' => $port + 10000, 'dns_alias' => $alias,
            ]);
            $rule = Rule::create([
                'purpose_id' => $purpose->id, 'kit_id' => $kit->id, 'node_role' => $role,
                'provider' => EnterprisePurpose::PROVIDER_CSMZZMB, 'public_entry_port' => $port,
                'target_ip' => '203.0.113.10', 'target_port' => $node->landing_port, 'status' => Rule::STATUS_IN_USE,
            ]);
            if (!$migrated) {
                continue;
            }
            $relayRule = RelayRule::forceCreate([
                'machine_id' => $machine->id, 'rule_code' => Str::random(24),
                'name' => app(EnterpriseRelayMigrationService::class)->ruleName($kit, $role),
                'listen_port' => $port, 'listen_ip' => '0.0.0.0', 'transport' => 'tcp',
                'target_type' => RelayRule::TARGET_NODE, 'target_node_id' => $server->id,
                'target_host' => $rule->target_ip, 'target_port' => $rule->target_port,
                'enabled' => false, 'status' => RelayRule::STATUS_DOWN,
            ]);
            $binding = Binding::create([
                'kit_id' => $kit->id, 'node_role' => $role, 'inventory_node_id' => $node->id,
                'inventory_rule_id' => $rule->id, 'server_id' => $server->id,
                'relay_machine_id' => $machine->id, 'relay_rule_id' => $relayRule->id,
                'ingress_port' => $port, 'dns_alias' => $alias, 'legacy_dns_alias' => $legacyAlias,
                'status' => Binding::STATUS_COMPLETE,
            ]);
            // DB-06: snapshot entry facts are taken FROM the binding row,
            // exactly as the real ENT-R2 phaseSnapshots() builds them
            // (entry_address = binding.dns_alias, entry_port =
            // binding.ingress_port), instead of re-typing the same local
            // variables in parallel — a hand-mirrored shape.
            Snapshot::create([
                'kit_id' => $kit->id, 'server_id' => $server->id, 'contract_version' => 2,
                'entry_address' => $binding->dns_alias, 'entry_port' => $binding->ingress_port, 'dns_alias' => $binding->dns_alias,
                'protocol' => $purpose->protocol, 'uuid' => '', 'target_ip' => $rule->target_ip,
                'target_port' => $rule->target_port, 'captured_at' => now(),
            ]);
        }
        return $kit;
    }

    private function evaluate(?EnterprisePurpose $purpose = null): array
    {
        return app(EnterpriseBlueprintEvaluator::class)->evaluate($purpose ?? $this->purpose);
    }

    private function evaluateAlerts(bool $dryRun = false): array
    {
        return app(EnterpriseBlueprintAlertService::class)->evaluateAlerts($dryRun, $this->purpose->id);
    }

    private function alert(?EnterprisePurpose $purpose = null): Alert
    {
        $purpose ??= $this->purpose;
        // F-TP-03-18: the pre-existing alert's message is a STALE summary
        // from an earlier evaluation era. It is composed through the
        // production summary composer (with a synthetic legacy reason
        // code) instead of copying any production message text verbatim,
        // so the fixture cannot drift from the real summary format.
        $staleSummary = EnterpriseBlueprintEvaluator::summary($purpose, [
            'verdict' => 'INCOMPLETE',
            'reasons' => ['LEGACY_STOCK_MIGRATED'],
        ]);
        return Alert::raise($purpose->id, null, Alert::TYPE_BLUEPRINT_INCOMPLETE, $staleSummary);
    }

    private function binding(Kit $kit, string $role = 'backup'): Binding
    {
        return Binding::where('kit_id', $kit->id)->where('node_role', $role)->firstOrFail();
    }

    private function assertIncomplete(string $reason): void
    {
        $structure = $this->evaluate()['structure'];
        $this->assertSame('INCOMPLETE', $structure['verdict']);
        $this->assertContains($reason, $structure['reasons']);
    }

    public function test_t01_complete_migrated_kit_passes_all_checks(): void
    {
        $kit = $this->kit();
        $result = $this->evaluate();
        $this->assertSame('COMPLETE', $result['structure']['verdict']);
        $this->assertSame([], $result['structure']['reasons']);
        $this->assertSame(array_fill_keys(['C-01', 'C-02', 'C-03', 'C-04', 'C-05', 'C-06', 'C-07', 'C-08', 'C-09', 'C-10', 'C-11'], true),
            $result['structure']['kits'][$kit->id]['checks']);
        $this->assertTrue($this->purpose->blueprintComplete());
        $this->assertTrue($result['eligibility']['factors']['R']);
        $this->assertNotContains('NO_LEGAL_PATH', $result['eligibility']['reasons']);
    }

    public function test_t02_missing_backup_binding_keeps_alert_open_and_audits_reason(): void
    {
        $this->binding($this->kit())->delete();
        $this->assertIncomplete('KIT_BINDING_MISSING');
        $alert = $this->alert();
        $oldMessage = $alert->message;
        $this->assertSame('KEPT_OPEN', $this->evaluateAlerts()[$this->purpose->id]['action']);
        $this->assertSame(Alert::STATUS_OPEN, $alert->refresh()->status);
        $this->assertStringContainsString('KIT_BINDING_MISSING', $alert->message);
        // F-TP-03-23: scope to this alert's audit row (sole() over the
        // whole event class would break the day the path legitimately
        // writes another alert's reason-changed row first).
        $audits = Log::where('event', 'blueprint.alert_reason_changed')->get()
            ->filter(fn($log) => (json_decode($log->detail, true)['alert_id'] ?? null) === $alert->id)
            ->values();
        $this->assertCount(1, $audits);
        $this->assertSame($oldMessage, json_decode($audits[0]->detail, true)['old_message']);
    }

    public function test_t03_applied_binding_is_in_progress_and_keeps_alert_open(): void
    {
        $this->binding($this->kit())->update(['status' => Binding::STATUS_APPLIED]);
        $alert = $this->alert();
        $result = $this->evaluateAlerts()[$this->purpose->id];
        $this->assertSame('IN_PROGRESS', $result['verdict']);
        $this->assertContains('KIT_BINDING_IN_PROGRESS', $result['reasons']);
        $this->assertSame(Alert::STATUS_OPEN, $alert->refresh()->status);
    }

    public function test_t04_missing_relay_rule_is_incomplete(): void
    {
        $this->binding($this->kit())->relayRule()->delete();
        $this->assertIncomplete('KIT_RULE_MISSING');
    }

    public function test_t05_binding_server_drift_is_incomplete(): void
    {
        $kit = $this->kit();
        $this->binding($kit)->update(['server_id' => $this->binding($kit, 'primary')->server_id]);
        $this->assertIncomplete('KIT_BINDING_ATTRIBUTION');
    }

    public function test_t06_bindings_sharing_a_node_are_incomplete(): void
    {
        $kit = $this->kit();
        $this->binding($kit)->update(['inventory_node_id' => $this->binding($kit, 'primary')->inventory_node_id]);
        $this->assertIncomplete('KIT_BINDING_CONFLICT');
    }

    public function test_t07_snapshot_port_drift_is_incomplete(): void
    {
        $binding = $this->binding($this->kit());
        Snapshot::where('kit_id', $binding->kit_id)->where('server_id', $binding->server_id)
            ->update(['entry_port' => $binding->ingress_port + 1]);
        $this->assertIncomplete('KIT_SNAPSHOT_DRIFT');
    }

    public function test_t08_retired_shells_are_excluded(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->kit();
            $this->kit(Kit::STATUS_RETIRED, roles: []);
        }
        $result = $this->evaluate();
        $this->assertSame('COMPLETE', $result['structure']['verdict']);
        $this->assertCount(3, $result['structure']['kits']);
        $this->assertSame(3, $result['stock']['ready']);
        $this->assertSame(3, $result['stock']['retired_excluded']);
    }

    public function test_t09_partial_building_kit_is_in_progress(): void
    {
        $kit = $this->kit(Kit::STATUS_BUILDING, roles: ['primary']);
        $result = $this->evaluate();
        $this->assertSame('IN_PROGRESS', $result['structure']['verdict']);
        $this->assertSame(['KIT_IN_TRANSIT'], $result['structure']['kits'][$kit->id]['reasons']);
        $this->assertSame(0, $result['stock']['ready']);
        $this->assertSame(1, $result['stock']['in_transit']);
    }

    public function test_t10_missing_both_bindings_cannot_fall_back_to_legacy(): void
    {
        $this->kit();
        $kit = $this->kit();
        Binding::where('kit_id', $kit->id)->delete();
        $this->assertCount(2, $kit->nodes);
        $this->assertCount(2, $kit->rules);
        $this->assertIncomplete('KIT_BINDING_MISSING');
        $this->assertSame('migrated', $this->evaluate()['structure']['kits'][$kit->id]['track']);
    }

    public function test_t11_quarantined_and_verifying_kits_can_be_structurally_complete(): void
    {
        $quarantined = $this->kit(Kit::STATUS_QUARANTINED);
        $verifying = $this->kit(Kit::STATUS_VERIFYING);
        $result = $this->evaluate();
        $this->assertSame('COMPLETE', $result['structure']['kits'][$quarantined->id]['verdict']);
        $this->assertSame('COMPLETE', $result['structure']['kits'][$verifying->id]['verdict']);
        $this->assertSame(0, $result['stock']['ready']);
        $this->assertSame(1, $result['stock']['quarantined']);
        $this->assertSame(1, $result['stock']['in_transit']);
        $this->assertSame(Kit::STATUS_QUARANTINED, $quarantined->refresh()->status);
        $this->assertSame(Kit::STATUS_VERIFYING, $verifying->refresh()->status);
    }

    public function test_t12_assigned_kit_is_complete_but_excluded_from_ready(): void
    {
        $this->kit(Kit::STATUS_ASSIGNED);
        $result = $this->evaluate();
        $this->assertSame('COMPLETE', $result['structure']['verdict']);
        $this->assertSame(0, $result['stock']['ready']);
        $this->assertSame(1, $result['stock']['assigned']);
    }

    public function test_t13_fresh_in_flight_kit_consumes_gap(): void
    {
        EnterpriseInventoryConfig::updateOrCreate(['purpose_id' => $this->purpose->id], ['target_level' => 1]);
        $this->kit(Kit::STATUS_BUILDING, roles: ['primary']);
        $eligibility = $this->evaluate()['eligibility'];
        $this->assertFalse($eligibility['factors']['D']);
        $this->assertTrue($eligibility['factors']['L']);
        $this->assertFalse($eligibility['allowed']);
        $this->assertContains('NO_GAP', $eligibility['reasons']);
    }

    public function test_t14_full_relay_capacity_blocks_eligibility(): void
    {
        $this->kit();
        $this->relay->update(['relay_rules_limit' => 1]);
        $result = $this->evaluate();
        $this->assertSame('COMPLETE', $result['structure']['verdict']);
        $this->assertFalse($result['eligibility']['factors']['C']);
        $this->assertFalse($result['eligibility']['allowed']);
        $this->assertContains('CAPACITY_FULL', $result['eligibility']['reasons']);
    }

    public function test_t15_repeated_evaluation_leaves_alerts_and_audit_unchanged(): void
    {
        $this->kit();
        $resolved = $this->alert();
        $this->assertSame('RESOLVED', $this->evaluateAlerts()[$this->purpose->id]['action']);
        $before = $this->tableState([Alert::class, Log::class]);
        $this->travel(1)->second();
        $this->assertSame('NONE', $this->evaluateAlerts()[$this->purpose->id]['action']);
        $this->assertSame($before, $this->tableState([Alert::class, Log::class]));
        $this->assertSame(Alert::STATUS_RESOLVED, $resolved->refresh()->status);
        // F-TP-03-23: this alert's audit rows, not the global log table —
        // other purposes' audit rows must not break this test.
        $resolvedAudits = Log::where('event', 'blueprint.alert_auto_resolved')->get()
            ->filter(fn($log) => (json_decode($log->detail, true)['alert_id'] ?? null) === $resolved->id)
            ->values();
        $this->assertCount(1, $resolvedAudits);

        $this->purpose->kits()->delete();
        $this->assertSame('RAISED', $this->evaluateAlerts()[$this->purpose->id]['action']);
        $before = $this->tableState([Alert::class, Log::class]);
        $this->travel(1)->second();
        $this->assertSame('KEPT_OPEN', $this->evaluateAlerts()[$this->purpose->id]['action']);
        $this->assertSame($before, $this->tableState([Alert::class, Log::class]));
    }

    public function test_t16_purposes_with_shared_prefix_are_evaluated_independently(): void
    {
        $other = $this->purpose->replicate();
        $other->code = 'JP_TIKTOK_OTHER';
        $other->save();
        $this->kit();
        $badKit = $this->kit(purpose: $other);
        $this->binding($badKit)->delete();

        $good = $this->alert();
        $bad = $this->alert($other);
        $other->update(['is_active' => false]);
        $results = app(EnterpriseBlueprintAlertService::class)->evaluateAlerts();
        $this->assertSame('COMPLETE', $results[$this->purpose->id]['verdict']);
        $this->assertSame('INCOMPLETE', $results[$other->id]['verdict']);
        $this->assertSame(Alert::STATUS_RESOLVED, $good->refresh()->status);
        $this->assertSame(Alert::STATUS_OPEN, $bad->refresh()->status);
    }

    public function test_t17_purpose_without_kits_is_incomplete(): void
    {
        $this->assertIncomplete('NO_EFFECTIVE_KITS');
        $this->assertFalse($this->purpose->blueprintComplete());
    }

    public function test_t22_evaluator_query_error_leaves_the_purpose_alert_untouched(): void
    {
        $alert = $this->alert();
        $this->mock(EnterpriseBlueprintEvaluator::class, function ($mock) {
            $mock->shouldReceive('evaluate')->once()->andThrow(new \RuntimeException('Evidence query failed'));
        });
        $before = $alert->refresh()->getAttributes();
        $result = $this->evaluateAlerts()[$this->purpose->id];
        $this->assertSame('ERROR', $result['action']);
        $this->assertSame('Evidence query failed', $result['error']);
        $this->assertSame($before, $alert->refresh()->getAttributes());
        $this->assertSame(0, Log::count());
    }

    public function test_t18_dry_run_projects_resolution_with_zero_writes(): void
    {
        $this->kit();
        $this->alert();
        // F-TP-03-22: the zero-write evidence must cover every database
        // connection (a write on a non-default connection used to be
        // invisible to the default connection's query log) and the
        // config / migration-step tables as well as the seven models
        // originally watched.
        $models = [Alert::class, Log::class, Kit::class, Binding::class, RelayRule::class, Rule::class, Snapshot::class, EnterpriseInventoryConfig::class, EnterpriseMigrationStep::class];
        $before = $this->tableState($models);
        $connections = array_keys((array) config('database.connections'));
        foreach ($connections as $name) {
            DB::connection($name)->enableQueryLog();
            DB::connection($name)->flushQueryLog();
        }
        $this->artisan('enterprise:blueprint-evaluate', ['--purpose' => $this->purpose->id, '--dry-run' => true])
            ->expectsOutput("#{$this->purpose->id} {$this->purpose->code} COMPLETE WOULD_RESOLVE")
            ->assertSuccessful();
        $queries = [];
        foreach ($connections as $name) {
            $queries = array_merge($queries, DB::connection($name)->getQueryLog());
            DB::connection($name)->disableQueryLog();
        }
        $this->assertNotEmpty($queries, 'query-log evidence must actually have observed the dry run');
        foreach ($queries as $query) {
            $this->assertMatchesRegularExpression('/^select\\b/i', $query['query']);
        }
        $this->assertSame($before, $this->tableState($models));
    }

    public function test_production_shape_resolves_eight_alerts_without_replenishing(): void
    {
        $purposes = EnterprisePurpose::orderBy('id')->get();
        // DB-06: pin the seeded purpose set by identity (the catalog's
        // 2 regions x 4 usages), not by a count that merely restates how
        // many rows the seeder loop created.
        $this->assertSame(
            ['HK_GENERAL', 'HK_SHOPPING', 'HK_TIKTOK', 'HK_TRADE', 'JP_GENERAL', 'JP_SHOPPING', 'JP_TIKTOK', 'JP_TRADE'],
            $purposes->pluck('code')->sort()->values()->all()
        );
        $alerts = [];
        foreach ($purposes as $purpose) {
            $purpose->update([
                'machine_id' => $this->machine->id, 'entry_provider' => EnterprisePurpose::PROVIDER_CSMZZMB,
                'dns_alias_suffix' => 'example.test',
            ]);
            for ($i = 0; $i < 3; $i++) {
                $this->kit(purpose: $purpose);
                $this->kit(Kit::STATUS_RETIRED, $purpose, []);
            }
            $alerts[$purpose->id] = $this->alert($purpose);
        }
        // DB-06: 3 active kits x 2 roles per purpose, asserted per purpose
        // by kit identity instead of one global hand-derived total (48).
        foreach ($purposes as $purpose) {
            $kitIds = Kit::where('purpose_id', $purpose->id)->where('status', Kit::STATUS_READY)->pluck('id');
            $this->assertSame(
                $kitIds->count() * 2,
                Binding::whereIn('kit_id', $kitIds)->where('status', Binding::STATUS_COMPLETE)->count(),
                "purpose {$purpose->code}: every active kit must carry both role bindings COMPLETE"
            );
            $this->assertSame(3, $kitIds->count(), "purpose {$purpose->code} active kit count");
        }
        $models = [Kit::class, Binding::class, Rule::class, RelayRule::class, Node::class, Snapshot::class];
        $before = $this->tableState($models);
        $results = app(EnterpriseBlueprintAlertService::class)->evaluateAlerts();
        $this->assertCount(8, $results);

        foreach ($alerts as $purposeId => $alert) {
            $this->assertSame('COMPLETE', $results[$purposeId]['verdict']);
            $this->assertSame('RESOLVED', $results[$purposeId]['action']);
            $this->assertSame('NONE', $results[$purposeId]['replenishment_action']);
            $oldMessage = $alert->message;
            $createdAt = $alert->getRawOriginal('created_at');
            $alert->refresh();
            $this->assertSame(Alert::STATUS_RESOLVED, $alert->status);
            $this->assertNotNull($alert->resolved_at);
            $this->assertSame($oldMessage, $alert->message);
            $this->assertSame($createdAt, $alert->getRawOriginal('created_at'));
        }
        $logs = Log::where('event', 'blueprint.alert_auto_resolved')->get();
        // DB-06: the auto-resolved log set must cover exactly the alerted
        // purposes (identity), not just match the alert count numerically.
        $this->assertSame(
            collect($alerts)->keys()->sort()->values()->all(),
            $logs->map(fn ($l) => json_decode($l->detail, true)['purpose_id'])->sort()->values()->all()
        );
        $this->assertSame($logs->count(), Log::count());
        foreach ($logs as $log) {
            $detail = json_decode($log->detail, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($alerts[$detail['purpose_id']]->id, $detail['alert_id']);
            $this->assertSame('COMPLETE', $detail['verdict']);
            $this->assertSame([], $detail['reasons']);
            $this->assertSame(Log::ACTOR_SYSTEM, $log->actor_type);
            unset($alerts[$detail['purpose_id']]);
        }
        $this->assertSame([], $alerts);
        $this->assertSame($before, $this->tableState($models));
    }

    public function test_migrated_replenishment_is_eligible_only_while_a_gap_exists(): void
    {
        $this->kit();
        $this->assertSame('ELIGIBLE', $this->evaluateAlerts()[$this->purpose->id]['replenishment_action']);
        EnterpriseInventoryConfig::where('purpose_id', $this->purpose->id)->update(['target_level' => 1]);
        $this->assertSame('NONE', $this->evaluateAlerts()[$this->purpose->id]['replenishment_action']);
        $this->assertNull(app(EnterpriseReplenishmentService::class)->replenishIfNeeded($this->purpose));
        $this->assertSame(0, Alert::where('alert_type', Alert::TYPE_BLUEPRINT_INCOMPLETE)->count());
    }

    public function test_t19_empty_legacy_purpose_can_build_its_first_kit(): void
    {
        $this->assertSame([
            'passes' => true,
            'verdict' => EnterpriseBlueprintEvaluator::INCOMPLETE,
            'reasons' => ['NO_EFFECTIVE_KITS'],
        ], app(EnterpriseBlueprintEvaluator::class)->buildGate($this->purpose));

        $kit = app(EnterpriseKitBuilderService::class)->buildKit($this->purpose);
        $this->assertSame($kit->id, $this->purpose->kits()->sole()->id);
        $this->assertSame(Kit::STATUS_BUILDING, $kit->status);
    }

    public function test_t20_defective_legacy_stock_blocks_building_and_raises_an_alert(): void
    {
        $this->kit(roles: ['primary'], migrated: false);
        $this->assertSame([
            'passes' => false,
            'verdict' => EnterpriseBlueprintEvaluator::INCOMPLETE,
            'reasons' => ['LEGACY_STRUCTURE_INCOMPLETE'],
        ], app(EnterpriseBlueprintEvaluator::class)->buildGate($this->purpose));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Blueprint incomplete for purpose {$this->purpose->code}");
        try {
            app(EnterpriseKitBuilderService::class)->buildKit($this->purpose);
        } finally {
            $this->assertDatabaseHas((new Alert)->getTable(), [
                'purpose_id' => $this->purpose->id,
                'kit_id' => null,
                'alert_type' => Alert::TYPE_BLUEPRINT_INCOMPLETE,
                'message' => "Purpose {$this->purpose->code} blueprint INCOMPLETE: LEGACY_STRUCTURE_INCOMPLETE",
                'status' => Alert::STATUS_OPEN,
            ]);
        }
    }

    public function test_t21_replenishment_blocks_defective_legacy_stock_and_allows_empty_stock(): void
    {
        $this->kit(roles: ['primary'], migrated: false);
        $fresh = $this->purpose->replicate();
        $fresh->code = 'JP_TIKTOK_FRESH';
        $fresh->save();
        $replenishment = app(EnterpriseReplenishmentService::class);

        $this->assertNull($replenishment->replenishIfNeeded($this->purpose));
        $alerts = Alert::where('alert_type', Alert::TYPE_BLUEPRINT_INCOMPLETE);
        $alert = (clone $alerts)->where('purpose_id', $this->purpose->id)->sole();
        $this->assertSame(Alert::STATUS_OPEN, $alert->status);
        $this->assertSame("Purpose {$this->purpose->code} blueprint INCOMPLETE: LEGACY_STRUCTURE_INCOMPLETE", $alert->message);

        $this->assertInstanceOf(Kit::class, $replenishment->replenishIfNeeded($fresh));
        $this->assertFalse($alerts->where('purpose_id', $fresh->id)->exists());
    }

    public function test_r2_whole_purpose_binding_loss_preserves_migrated_gates(): void
    {
        $ledgerKit = $this->kit(Kit::STATUS_RETIRED);
        $this->recordMigration($ledgerKit);
        $first = $this->kit();
        $second = $this->kit();
        Binding::query()->delete();

        $result = $this->evaluate()['structure'];
        $this->assertSame('INCOMPLETE', $result['verdict']);
        $this->assertCount(2, $result['kits']);
        foreach ([$first, $second] as $kit) {
            $detail = $result['kits'][$kit->id];
            $this->assertSame('migrated', $detail['track']);
            $this->assertSame('INCOMPLETE', $detail['verdict']);
            $this->assertFalse($detail['checks']['C-04']);
            $this->assertContains('KIT_BINDING_MISSING', $detail['reasons']);
        }
        $this->assertNull(app(EnterpriseReplenishmentService::class)->replenishIfNeeded($this->purpose));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Blueprint incomplete for purpose {$this->purpose->code}");
        app(EnterpriseKitBuilderService::class)->buildKit($this->purpose);
    }

    public function test_r2_single_kit_binding_loss_preserves_migrated_verdict_and_guard(): void
    {
        $this->kit();
        $kit = $this->kit();
        $this->recordMigration($kit);
        Binding::where('kit_id', $kit->id)->delete();

        $result = $this->evaluate()['structure'];
        $this->assertSame('INCOMPLETE', $result['verdict']);
        $detail = $result['kits'][$kit->id];
        $this->assertSame('INCOMPLETE', $detail['verdict']);
        $this->assertSame('migrated', $detail['track']);
        $this->assertContains('KIT_BINDING_MISSING', $detail['reasons']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("kit {$kit->id} has been migrated to own-relay entries (ENT-R2); the legacy builder must not rebuild or re-match it");
        EnterpriseKitBuilderService::assertKitNotRelayMigrated($kit);
    }

    public function test_r2_removing_bindings_and_ledger_restores_legacy_track(): void
    {
        $this->recordMigration($this->kit(Kit::STATUS_RETIRED));
        $first = $this->kit();
        $second = $this->kit();
        Binding::query()->delete();
        $this->assertTrue(EnterpriseBlueprintEvaluator::purposeMigrated($this->purpose));
        EnterpriseMigrationStep::query()->delete();

        $result = $this->evaluate();
        $this->assertSame('COMPLETE', $result['structure']['verdict']);
        foreach ([$first, $second] as $kit) {
            $this->assertSame('legacy', $result['structure']['kits'][$kit->id]['track']);
        }
        $this->assertTrue($result['eligibility']['factors']['C']);
    }

    public function test_r2_inventory_rule_purpose_drift_fails_c06(): void
    {
        $kit = $this->kit();
        Rule::whereKey($this->binding($kit)->inventory_rule_id)->update(['purpose_id' => $this->otherPurpose()->id]);

        $detail = $this->evaluate()['structure']['kits'][$kit->id];
        $this->assertFalse($detail['checks']['C-06']);
        $this->assertSame('INCOMPLETE', $detail['verdict']);
        $this->assertContains('KIT_BINDING_ATTRIBUTION', $detail['reasons']);
    }

    public function test_r2_joint_target_port_drift_fails_c11(): void
    {
        $kit = $this->kit();
        $binding = $this->binding($kit);
        $wrongPort = Node::findOrFail($binding->inventory_node_id)->landing_port + 1;
        $binding->relayRule()->update(['target_port' => $wrongPort]);
        Rule::whereKey($binding->inventory_rule_id)->update(['target_port' => $wrongPort]);

        $detail = $this->evaluate()['structure']['kits'][$kit->id];
        $this->assertTrue($detail['checks']['C-07']);
        $this->assertTrue($detail['checks']['C-08']);
        $this->assertFalse($detail['checks']['C-11']);
        $this->assertSame('INCOMPLETE', $detail['verdict']);
        $this->assertContains('KIT_TARGET_PORT_DRIFT', $detail['reasons']);
    }

    public function test_r2_duplicate_machine_port_is_rejected_across_purposes(): void
    {
        $occupied = $this->binding($this->kit(Kit::STATUS_RETIRED));
        $other = $this->kit(purpose: $this->otherPurpose());
        $duplicate = $this->binding($other)->replicate();
        Binding::where('kit_id', $other->id)->where('node_role', $duplicate->node_role)->delete();
        $duplicate->relay_machine_id = $occupied->relay_machine_id;
        $duplicate->ingress_port = $occupied->ingress_port;

        // F-TP-03-20: pin the behaviour (the duplicate is rejected with
        // a QueryException and nothing is persisted), not the database
        // driver's error-message spelling or the index's column list —
        // those change with the driver or an index rename without the
        // behaviour changing.
        $bindingsBefore = Binding::count();
        try {
            $duplicate->save();
            $this->fail('a duplicate (relay_machine_id, ingress_port) binding must be rejected');
        } catch (QueryException) {
            // expected: unique-key rejection, whatever its message text
        }
        $this->assertSame($bindingsBefore, Binding::count(), 'the rejected duplicate must not be persisted');
    }

    public function test_r2_foreign_node_and_retired_rule_references_fail_c10(): void
    {
        $kit = $this->kit();
        $retired = $this->kit(Kit::STATUS_RETIRED);
        $foreign = $this->binding($this->kit(purpose: $this->otherPurpose()));
        $foreignNodeId = $foreign->inventory_node_id;
        $foreign->update(['inventory_node_id' => $this->binding($kit)->inventory_node_id]);

        $structure = $this->evaluate()['structure'];
        $detail = $structure['kits'][$kit->id];
        $this->assertFalse($detail['checks']['C-10']);
        $this->assertSame('INCOMPLETE', $detail['verdict']);
        $this->assertContains('KIT_BINDING_CONFLICT', $detail['reasons']);

        $foreign->update([
            'inventory_node_id' => $foreignNodeId,
            'inventory_rule_id' => $this->binding($retired)->inventory_rule_id,
        ]);

        $structure = $this->evaluate()['structure'];
        $this->assertTrue($structure['kits'][$kit->id]['checks']['C-10']);
        $this->assertArrayNotHasKey($retired->id, $structure['kits']);
        $this->assertSame('INCOMPLETE', $structure['verdict']);
        $this->assertSame(['KIT_BINDING_CONFLICT'], $structure['reasons']);
    }

    public function test_r2_defective_ready_kit_is_only_nominal_stock(): void
    {
        $this->binding($this->kit())->delete();

        $stock = $this->evaluate()['stock'];
        $this->assertSame(0, $stock['ready']);
        $this->assertSame(1, $stock['ready_nominal']);
    }

    public function test_r2_in_flight_stock_has_three_exclusive_buckets(): void
    {
        $this->kit(Kit::STATUS_BUILDING, roles: ['primary']);
        $this->binding($this->kit(Kit::STATUS_VERIFYING))->delete();
        $stale = $this->kit(Kit::STATUS_BUILDING);
        $stale->update(['created_at' => now()->subHours(25)]);
        $this->binding($stale)->update(['status' => Binding::STATUS_FAILED]);

        $stock = $this->evaluate()['stock'];
        $this->assertSame(3, $stock['in_transit']);
        foreach (['in_transit_legal', 'in_transit_illegal', 'in_transit_stale'] as $bucket) {
            $this->assertSame(1, $stock[$bucket]);
        }
    }

    public function test_r2_gap_counts_only_effective_ready_and_legal_in_flight(): void
    {
        $config = EnterpriseInventoryConfig::updateOrCreate(['purpose_id' => $this->purpose->id], ['target_level' => 2]);
        $this->binding($this->kit())->delete();
        $this->binding($this->kit(Kit::STATUS_VERIFYING))->delete();
        $this->kit(Kit::STATUS_BUILDING)->update(['created_at' => now()->subHours(25)]);

        $result = $this->evaluate();
        $this->assertSame(0, $result['stock']['ready']);
        $this->assertTrue($result['eligibility']['factors']['D']);

        $config->update(['target_level' => 1]);
        $this->kit(Kit::STATUS_BUILDING, roles: ['primary']);
        $this->assertFalse($this->evaluate()['eligibility']['factors']['D']);
    }

    public function test_r2_migrated_capacity_requires_evidence_and_two_slots_per_machine(): void
    {
        $kit = $this->kit();
        $this->recordMigration($kit);
        $this->relay->update(['relay_rules_limit' => 2]);

        $eligibility = $this->evaluate()['eligibility'];
        $this->assertFalse($eligibility['factors']['C']);
        $this->assertContains('CAPACITY_FULL', $eligibility['reasons']);

        $this->relay->update(['relay_rules_limit' => 3]);
        $this->assertTrue($this->evaluate()['eligibility']['factors']['C']);

        Binding::where('kit_id', $kit->id)->delete();
        $eligibility = $this->evaluate()['eligibility'];
        $this->assertFalse($eligibility['factors']['C']);
        $this->assertContains('CAPACITY_UNPROVEN', $eligibility['reasons']);
        $this->assertFalse($eligibility['factors']['R']);
        $this->assertContains('NO_LEGAL_PATH', $eligibility['reasons']);
    }

    public function test_r2_liveness_uses_the_in_flight_stale_bucket(): void
    {
        $kit = $this->kit(Kit::STATUS_BUILDING, roles: ['primary']);
        $this->assertTrue($this->evaluate()['eligibility']['factors']['L']);

        $kit->update(['created_at' => now()->subHours(25)]);
        $eligibility = $this->evaluate()['eligibility'];
        $this->assertFalse($eligibility['factors']['L']);
        $this->assertContains('STALE_IN_FLIGHT', $eligibility['reasons']);
    }

    private function recordMigration(Kit $kit): void
    {
        EnterpriseMigrationStep::create([
            'batch' => 'blueprint-r2', 'phase' => 'bindings', 'subject_type' => 'kit',
            'subject_id' => $kit->id, 'result' => EnterpriseMigrationStep::RESULT_FAILED,
        ]);
    }

    private function otherPurpose(): EnterprisePurpose
    {
        $purpose = $this->purpose->replicate();
        $purpose->code = 'JP_TIKTOK_OTHER';
        $purpose->save();

        return $purpose;
    }

    /** @param list<class-string<\Illuminate\Database\Eloquent\Model>> $models */
    private function tableState(array $models): array
    {
        return array_map(fn (string $model) => $model::orderBy('id')->get()->map->getAttributes()->all(), $models);
    }
}

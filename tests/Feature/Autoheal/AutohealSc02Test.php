<?php

namespace Tests\Feature\Autoheal;

use App\Services\Autoheal\JudgementEngine;
use App\Services\Autoheal\ObjectRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AutohealSc02Test extends TestCase
{
    use RefreshDatabase;

    public function test_stock_inbounds_are_excluded_from_instance_judgement(): void
    {
        $now = CarbonImmutable::parse('2026-12-06T12:00:00Z');
        $this->travelTo($now);
        $registry = new ObjectRegistry();
        $engine = JudgementEngine::fromConfig();
        $fixtures = [
            ['display_name' => 'Inventory [stock]'],
            ['display_name' => 'Inventory', 'metadata' => ['instance_expected' => false]],
        ];
        foreach ($fixtures as $index => $attrs) {
            $id = $registry->upsertObject('inbound', 'stock:' . $index, $attrs);
            for ($minute = 0; $minute < 3; $minute++) {
                $engine->recordObservation($id, 'agent', 'agent.instance', ['alive' => false], $now->subMinutes($minute));
            }
            $this->assertSame('UNKNOWN', $engine->evaluate($id, $now));
            $this->assertDatabaseHas('autoheal_health_states', ['object_id' => $id, 'health_state' => 'UNKNOWN']);
            $meta = json_decode(DB::table('autoheal_objects')->find($id)->metadata, true);
            $this->assertSame('stock_no_instance_deployment', $meta['unknown_reason']);
        }
        $engine->cycle($now);
        $this->assertDatabaseCount('autoheal_root_events', 0);
        $this->assertDatabaseCount('autoheal_sim_transactions', 0);
    }

    /**
     * SC-02 evidence override (GPT SC review 2026-12-06): a stock-named
     * inbound that later actually deploys an instance produces
     * agent.instance alive=true evidence; from that moment the name
     * exemption no longer applies and a subsequent death is judged.
     */
    public function test_stock_named_inbound_with_live_instance_evidence_is_judged_down_on_death(): void
    {
        $now = CarbonImmutable::parse('2026-12-06T12:00:00Z');
        $this->travelTo($now);
        $registry = new ObjectRegistry();
        $engine = JudgementEngine::fromConfig();
        $id = $registry->upsertObject('inbound', 'stock:deployed-later', ['display_name' => 'Later [STOCK]']);
        $this->assertFalse(ObjectRegistry::instanceExpected(DB::table('autoheal_objects')->find($id)));
        $engine->recordObservation($id, 'agent', 'agent.instance', ['alive' => true], $now->subMinutes(2));
        foreach ([$now->subMinute(), $now] as $at) {
            $engine->recordObservation($id, 'agent', 'agent.instance', ['alive' => false], $at);
        }
        $this->assertSame('DOWN', $engine->evaluate($id, $now));
        $this->assertDatabaseHas('autoheal_evaluations', ['object_id' => $id, 'rule' => 'instance_dead_rounds']);
    }

    public function test_deployed_inbound_still_goes_down_on_instance_death(): void
    {
        $now = CarbonImmutable::parse('2026-12-06T12:00:00Z');
        $this->travelTo($now);
        $id = (new ObjectRegistry())->upsertObject('inbound', 'deployed');
        $engine = JudgementEngine::fromConfig();
        foreach ([$now->subMinute(), $now] as $at) {
            $engine->recordObservation($id, 'agent', 'agent.instance', ['alive' => false], $at);
        }
        $this->assertSame('DOWN', $engine->evaluate($id, $now));
        $this->assertDatabaseHas('autoheal_health_states', ['object_id' => $id, 'fault_domain' => 'BACKEND']);
        $this->assertDatabaseHas('autoheal_evaluations', ['object_id' => $id, 'rule' => 'instance_dead_rounds']);
        $engine->cycle($now);
        $this->assertDatabaseCount('autoheal_root_events', 1);
        $this->assertDatabaseCount('autoheal_sim_transactions', 1);
    }

    public function test_remediation_previews_then_corrects_only_stock_events_and_preserves_history(): void
    {
        $now = CarbonImmutable::parse('2026-12-06T12:00:00Z');
        $this->travelTo($now);
        $registry = new ObjectRegistry();
        $engine = JudgementEngine::fromConfig();
        $firstSeen = $now->subMinute()->toDateTimeString();
        $fixtures = [];
        foreach (['Stock A [STOCK]', 'Stock B [STOCK]', 'Deployed'] as $name) {
            $id = $registry->upsertObject('inbound', $name, ['display_name' => $name]);
            $engine->recordObservation($id, 'agent', 'agent.instance', ['alive' => false], $now);
            $event = DB::table('autoheal_root_events')->insertGetId([
                'title' => $name, 'status' => 'OPEN', 'fault_domain' => 'BACKEND',
                'first_seen_at' => $firstSeen, 'last_seen_at' => $firstSeen,
            ]);
            DB::table('autoheal_root_event_objects')->insert(['object_id' => $id, 'root_event_id' => $event]);
            DB::table('autoheal_health_states')->where('object_id', $id)->update([
                'health_state' => 'DOWN', 'fault_domain' => 'BACKEND', 'root_event_id' => $event,
            ]);
            DB::table('autoheal_evaluations')->insert([
                'object_id' => $id, 'from_state' => 'UNKNOWN', 'to_state' => 'DOWN',
                'rule' => 'instance_dead_rounds', 'evaluated_at' => $firstSeen,
            ]);
            $tx = DB::table('autoheal_sim_transactions')->insertGetId([
                'object_id' => $id, 'root_event_id' => $event, 'action_class' => 'OBSERVE_ONLY',
                'status' => 'VERIFYING', 'idempotency_key' => $name, 'created_at' => $firstSeen, 'updated_at' => $firstSeen,
            ]);
            $fixtures[] = [$id, $event, $tx];
        }

        $counts = ' events_corrected=2 sim_transactions_corrected=2 health_states_reset=2';
        $auditCount = DB::table('autoheal_shadow_audit')->count();
        $this->artisan('autoheal:sc02-remediate', ['--dry-run' => true])
            ->expectsOutput('sc02-remediate dry_run=1' . $counts)->assertSuccessful();
        $this->assertDatabaseCount('autoheal_corrections', 0);
        $this->assertDatabaseCount('autoheal_shadow_audit', $auditCount);
        foreach ($fixtures as [$id, $event, $tx]) {
            $this->assertDatabaseHas('autoheal_root_events', ['id' => $event, 'status' => 'OPEN']);
            $this->assertDatabaseHas('autoheal_sim_transactions', ['id' => $tx, 'status' => 'VERIFYING']);
            $this->assertDatabaseHas('autoheal_health_states', ['object_id' => $id, 'health_state' => 'DOWN']);
        }

        $this->artisan('autoheal:sc02-remediate', ['--actor' => 'test-operator'])
            ->expectsOutput('sc02-remediate dry_run=0' . $counts)->assertSuccessful();
        foreach ($fixtures as $index => [$id, $event, $tx]) {
            $stock = $index < 2;
            $this->assertDatabaseHas('autoheal_root_events', [
                'id' => $event, 'status' => $stock ? 'CORRECTED' : 'OPEN',
                'first_seen_at' => $firstSeen, 'last_seen_at' => $firstSeen,
            ]);
            $this->assertDatabaseHas('autoheal_sim_transactions', ['id' => $tx, 'status' => $stock ? 'CORRECTED' : 'VERIFYING']);
            $this->assertDatabaseHas('autoheal_health_states', [
                'object_id' => $id, 'health_state' => $stock ? 'UNKNOWN' : 'DOWN',
                'root_event_id' => $stock ? null : $event, 'fault_domain' => $stock ? null : 'BACKEND',
                'version' => $stock ? 2 : 1,
            ]);
            $this->assertDatabaseHas('autoheal_evaluations', ['object_id' => $id, 'rule' => 'instance_dead_rounds']);
            if ($stock) {
                $this->assertDatabaseHas('autoheal_evaluations', ['object_id' => $id, 'rule' => 'sc02_correction']);
            }
        }
        $this->assertDatabaseCount('autoheal_observations', 3);
        $this->assertDatabaseCount('autoheal_evaluations', 5);
        $this->assertDatabaseCount('autoheal_corrections', 6);
        $this->assertSame(6, DB::table('autoheal_corrections')->where('actor', 'test-operator')->count());
        $this->artisan('autoheal:sc02-remediate')
            ->expectsOutput('sc02-remediate dry_run=0 events_corrected=0 sim_transactions_corrected=0 health_states_reset=0')
            ->assertSuccessful();
    }
}

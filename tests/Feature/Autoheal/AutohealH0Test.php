<?php

namespace Tests\Feature\Autoheal;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\Autoheal\HealthIngest;
use App\Services\Autoheal\ImpactEstimator;
use App\Services\Autoheal\JudgementEngine;
use App\Services\Autoheal\ObjectRegistry;
use App\Services\Autoheal\PanelSignals;
use App\Services\Autoheal\ShadowAudit;
use App\Services\Autoheal\SystemChecks;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * SB-AUTOHEAL H0 injection subset (design section 8, V-table):
 * V01 V02 V04 V05 V06 V09 V10 V15 V16 + G4 shadow-write proof.
 */
class AutohealH0Test extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;
    private JudgementEngine $engine;
    private ObjectRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        // FIX2-F2: retired IPs are deployment-injected in production; fixture here.
        // F-TP-02-06: fixture addresses are RFC 5737 documentation ranges
        // (192.0.2.0/24, 198.51.100.0/24, 203.0.113.0/24) - never real
        // fleet addresses, so no production history leaks via the repo.
        config(['autoheal.retired_ips' => ['192.0.2.170', '198.51.100.215', '203.0.113.61', '198.51.100.70']]);
        // F-C-01-04: patrol id is deployment-injected in production; fixture here.
        config(['autoheal.patrol_user_id' => 429]);
        $this->now = CarbonImmutable::parse('2026-11-29T12:00:00Z');
        $this->travelTo($this->now);
        $this->engine = JudgementEngine::fromConfig();
        $this->registry = new ObjectRegistry();
        // Panel fixture (M-04-R3): the patrol account the probes
        // authenticate with (config autoheal.patrol_user_id) exists and
        // is valid, as on the real panel. Credential tests mutate it.
        DB::table('v2_user')->insert([
            'id' => (int) config('autoheal.patrol_user_id'), 'email' => 'patrol@example.invalid',
            // DA-13: credential values are generated per run - no
            // deterministic credential-shaped literals in the repo.
            'password' => Hash::make(bin2hex(random_bytes(8))), 'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)), 'banned' => 0, 'expired_at' => 0,
            'created_at' => $this->now->timestamp, 'updated_at' => $this->now->timestamp,
        ]);
    }

    private function object(string $type, string $key, array $attrs = []): int
    {
        return $this->registry->upsertObject($type, $key, $attrs);
    }

    private function obs(int $objectId, string $signal, array $value, ?CarbonImmutable $at = null): void
    {
        $this->engine->recordObservation($objectId, 'agent', $signal, $value, $at ?? $this->now);
    }

    /** Instance rounds at distinct minutes (round independence, M-04-R1). */
    private function instRounds(int $objectId, bool $alive, int $rounds, int $startMinute = 0): void
    {
        for ($i = 0; $i < $rounds; $i++) {
            $this->engine->recordObservation($objectId, 'agent', 'agent.instance',
                ['alive' => $alive], $this->now->addMinutes($startMinute + $i));
        }
    }

    /** Probe rounds at distinct minutes (round independence, M-04). */
    private function probeRounds(int $objectId, string $point, bool $ok, int $rounds): void
    {
        for ($i = 0; $i < $rounds; $i++) {
            $this->engine->recordObservation($objectId, 'probe', 'probe.handshake',
                ['ok' => $ok, 'probe_point' => $point], $this->now->addMinutes($i));
        }
    }

    private function state(int $objectId): ?object
    {
        return DB::table('autoheal_health_states')->where('object_id', $objectId)->first();
    }

    public function test_v01_retired_machine_never_faults_alerts_or_enters_candidates(): void
    {
        $id = $this->object('machine', 'machine:ip:192.0.2.170');
        $this->registry->setLifecycle($id, 'RETIRED');
        for ($i = 0; $i < 3; $i++) {
            $this->obs($id, 'agent.instance', ['alive' => false]);
            $this->obs($id, 'panel.machine_seen_age', ['seconds' => 99999]);
        }
        $this->assertSame('UNKNOWN', $this->engine->evaluate($id, $this->now));
        $this->assertSame(0, DB::table('autoheal_alerts')->where('object_id', $id)->count());
        $obj = DB::table('autoheal_objects')->find($id);
        $this->assertFalse(ObjectRegistry::isActionable($obj));
    }

    public function test_registry_seed_retired_batch(): void
    {
        // DB-06: pin the retired objects by identity (the four deployment
        // IPs from the design's first retired batch), not just a count that
        // merely mirrors how many IPs the fixture injected.
        $keeper = $this->object('machine', 'machine:ip:203.0.113.77');
        $this->registry->seedRetired();
        $keys = DB::table('autoheal_objects')->where('lifecycle_state', 'RETIRED')
            ->pluck('object_key')->sort()->values()->all();
        // The identity set is the pin (DB-06); the array order is the
        // ascending order the ->sort() above produces.
        $this->assertSame([
            'machine:ip:192.0.2.170',
            'machine:ip:198.51.100.215',
            'machine:ip:198.51.100.70',
            'machine:ip:203.0.113.61',
        ], $keys);
        $this->assertSame(4, count($keys));
        // A machine outside the retired list must not be swept in.
        $this->assertNotSame('RETIRED', DB::table('autoheal_objects')->find($keeper)->lifecycle_state);
    }

    public function test_v02_agent_lost_but_data_plane_normal_is_control_plane_not_down(): void
    {
        $id = $this->object('machine', 'machine:77');
        $this->instRounds($id, false, 2);
        $this->obs($id, 'panel.machine_seen_age', ['seconds' => 9999], $this->now->addMinute());
        $this->engine->recordObservation($id, 'probe', 'probe.handshake', ['ok' => true, 'probe_point' => 'cn-shanghai'], $this->now->addMinute());
        $this->assertSame('DEGRADED', $this->engine->evaluate($id, $this->now->addMinute()));
        $this->assertSame('CONTROL_PLANE', $this->state($id)->fault_domain);
        $this->assertSame(1, DB::table('autoheal_alerts')->where('object_id', $id)->where('kind', 'control_plane')->count());
    }

    public function test_backend_down_via_instance_rounds(): void
    {
        $id = $this->object('inbound', 'inbound:501');
        $this->instRounds($id, false, 2);
        $this->assertSame('DOWN', $this->engine->evaluate($id, $this->now->addMinute()));
        $this->assertSame('BACKEND', $this->state($id)->fault_domain);
    }

    public function test_v04_v05_probe_failure_means_evidence_insufficient_never_down(): void
    {
        $id = $this->object('entry', 'entry:9');
        // Probe-side failure incl. credential invalid (V05): common cause on
        // the probe, not target death.
        $this->obs($id, 'probe.self', ['ok' => false, 'reason' => 'credential_invalid']);
        for ($i = 0; $i < 3; $i++) {
            $this->obs($id, 'probe.handshake', ['ok' => false, 'probe_point' => 'cn-shanghai']);
            $this->obs($id, 'probe.handshake', ['ok' => false, 'probe_point' => 'cn-alt']);
        }
        $this->assertSame('UNKNOWN', $this->engine->evaluate($id, $this->now));
        $this->assertNotSame('DOWN', $this->state($id)->health_state);
    }

    public function test_v06_metering_timeout_alerts_only_and_creates_no_transaction(): void
    {
        $id = $this->object('machine', 'machine:78');
        $this->obs($id, 'agent.metering_age', ['seconds' => 3600]);
        $this->obs($id, 'agent.instance', ['alive' => true]);
        $this->engine->evaluate($id, $this->now);
        $this->assertSame(1, DB::table('autoheal_alerts')->where('kind', 'metering_ack_timeout')->count());
        $this->assertSame(0, DB::table('autoheal_sim_transactions')->count());
    }

    public function test_v09_external_dns_change_is_event_only(): void
    {
        $id = $this->object('dns_alias', 'dns_alias:vendor.example', [
            'metadata' => [
                'registered_expectation' => '192.0.2.10',
                'authoritative_measured' => ['192.0.2.10'],
                'authoritative_confirmed' => true,
                'authoritative_checked_at' => $this->now->toDateTimeString(),
            ],
        ]);
        $obj = DB::table('autoheal_objects')->find($id);
        $signals = new PanelSignals($this->engine);
        $this->assertTrue($signals->dnsDivergence($obj, ['192.0.2.99'], $this->now));
        $this->assertSame(1, DB::table('autoheal_external_events')->where('object_id', $id)->count());
        $this->assertNotSame('DOWN', $this->state($id)->health_state);
        // Same value as authoritative: no event.
        $this->assertFalse($signals->dnsDivergence($obj, ['192.0.2.10'], $this->now));
    }

    public function test_m01_shadow_audit_rejects_before_any_write(): void
    {
        $before = DB::table('v2_server')->count();
        try {
            ShadowAudit::insert('v2_server', ['name' => 'must-not-land']);
            $this->fail('expected InvalidArgumentException');
        } catch (\InvalidArgumentException) {
        }
        $this->assertSame($before, DB::table('v2_server')->count());
        try {
            ShadowAudit::update('v2_user', 1, ['email' => 'x@y.z']);
            $this->fail('expected InvalidArgumentException');
        } catch (\InvalidArgumentException) {
        }
    }

    public function test_m03_seen_dead_without_dataplane_evidence_is_suspect_not_down(): void
    {
        $id = $this->object('machine', 'machine:79');
        $this->obs($id, 'panel.machine_seen_age', ['seconds' => 9999]);
        $this->assertSame('SUSPECT', $this->engine->evaluate($id, $this->now));
        $this->assertNotSame('DOWN', $this->state($id)->health_state);
    }

    public function test_m02_path_blocked_when_backend_unhealthy_or_unknown(): void
    {
        $id = $this->object('entry', 'entry:11');
        $this->probeRounds($id, 'cn-shanghai', false, 3);
        $this->probeRounds($id, 'cn-alt', false, 3);
        $this->obs($id, 'probe.handshake', ['ok' => true, 'probe_point' => 'overseas-hk']);
        $at = $this->now->addMinutes(3);
        // Backend unknown: no PATH verdict.
        $this->assertNotSame('DOWN', $this->engine->evaluate($id, $at));
        // Backend proven healthy via parent machine instance evidence.
        $parent = $this->object('machine', 'machine:90');
        DB::table('autoheal_objects')->where('id', $id)->update(['parent_object_id' => $parent]);
        $this->engine->recordObservation($parent, 'agent', 'agent.instance', ['alive' => true], $at);
        $this->assertSame('DOWN', $this->engine->evaluate($id, $at));
        $this->assertSame('PATH', $this->state($id)->fault_domain);
    }

    public function test_m11_recovery_requires_rounds_and_stability_window(): void
    {
        $id = $this->object('inbound', 'inbound:503');
        $t = $this->now;
        $this->instRounds($id, false, 2); // minutes 0,1
        $this->assertSame('DOWN', $this->engine->evaluate($id, $t->addMinute()));
        // Healthy rounds at minutes 2,3,4: first contact -> RECOVERING only.
        $this->instRounds($id, true, 3, 2);
        $this->assertSame('RECOVERING', $this->engine->evaluate($id, $t->addMinutes(4)));
        // A single fresh failure (below DOWN threshold) restarts the
        // stability window: it now runs from that negative cycle.
        $this->engine->recordObservation($id, 'agent', 'agent.instance', ['alive' => false], $t->addMinutes(5));
        $this->assertSame('RECOVERING', $this->engine->evaluate($id, $t->addMinutes(5)));
        // Healthy rounds resume; before window (300s from reset) elapses: still RECOVERING.
        $this->instRounds($id, true, 3, 6);
        $this->assertSame('RECOVERING', $this->engine->evaluate($id, $t->addMinutes(9)));
        // After the window with >=3 consecutive healthy rounds: HEALTHY.
        $this->instRounds($id, true, 3, 10);
        $this->assertSame('HEALTHY', $this->engine->evaluate($id, $t->addMinutes(12)));
    }

    public function test_m07_ingest_endpoint_disabled_refuses_all_reports(): void
    {
        $owner = ServerMachine::query()->create(['name' => 'owner', 'token' => 'owner-token', 'is_active' => true]);
        $other = ServerMachine::query()->create(['name' => 'other', 'token' => 'other-token', 'is_active' => true]);
        $node = Server::query()->create([
            'name' => 'owned node', 'type' => 'vless', 'host' => 'owned.example.test', 'port' => '443',
            'server_port' => 443, 'group_ids' => [], 'show' => 1, 'enabled' => true, 'rate' => 1,
            'sort' => 991, 'protocol_settings' => [], 'machine_id' => $owner->id,
        ]);
        $this->registry->syncFromSources();
        $payload = [
            'machine_id' => $other->id, 'token' => 'other-token',
            'reports' => [[
                'node_id' => $node->id, 'observed_at' => '2026-11-29T12:00:00Z',
                'instance' => ['alive' => false],
            ]],
        ];
        // Ingest endpoint stopped 2026-12-10 (AUTOHEAL shadow ended by
        // user order; route disabled in AutohealRoute): every report is
        // refused at the router, so nothing can be recorded at all.
        // F-TP-02-08: this case proves ONLY the disabled-endpoint
        // behaviour. The cross-machine ownership property itself is
        // covered at the service layer by
        // test_m07_cross_machine_ingest_is_dropped below, so it stays
        // regression-netted if the endpoint is ever re-enabled.
        $this->postJson('/api/v2/diagnostics/autoheal/ingest', $payload)->assertStatus(404);
        // The foreign machine's report about the owner's node is dropped.
        $this->assertSame(0, DB::table('autoheal_observations')->count());
    }

    public function test_m07_cross_machine_ingest_is_dropped(): void
    {
        $owner = ServerMachine::query()->create(['name' => 'owner', 'token' => 'owner-token', 'is_active' => true]);
        $other = ServerMachine::query()->create(['name' => 'other', 'token' => 'other-token', 'is_active' => true]);
        $node = Server::query()->create([
            'name' => 'owned node', 'type' => 'vless', 'host' => 'owned.example.test', 'port' => '443',
            'server_port' => 443, 'group_ids' => [], 'show' => 1, 'enabled' => true, 'rate' => 1,
            'sort' => 991, 'protocol_settings' => [], 'machine_id' => $owner->id,
        ]);
        $this->registry->syncFromSources();
        $ingest = new HealthIngest($this->engine);
        $report = [[
            'node_id' => $node->id, 'observed_at' => '2026-11-29T12:00:00Z',
            'instance' => ['alive' => false],
        ]];
        // M-07 ownership: the inbound object is registered to $owner,
        // so a report about it carrying $other's machine_id finds no
        // target object and is dropped whole.
        $this->assertSame(0, $ingest->receive(['machine_id' => $other->id, 'reports' => $report], $this->now));
        $this->assertSame(0, DB::table('autoheal_observations')->count());
        // Positive control: the owning machine's identical report IS
        // recorded, proving the drop above comes from the ownership
        // check and not from a broken ingest path.
        $this->assertSame(1, $ingest->receive(['machine_id' => $owner->id, 'reports' => $report], $this->now));
        $this->assertSame(1, DB::table('autoheal_observations')->count());
    }

    public function test_v10_stale_m1_marks_impact_unknown(): void
    {
        $eventId = ShadowAudit::insert('autoheal_root_events', [
            'title' => 'fixture', 'fault_domain' => 'BACKEND', 'status' => 'OPEN',
            'first_seen_at' => $this->now->toDateTimeString(), 'last_seen_at' => $this->now->toDateTimeString(),
        ]);
        (new ImpactEstimator())->estimate($eventId, [1, 2], $this->now);
        $row = DB::table('autoheal_impact_estimates')->where('root_event_id', $eventId)->first();
        $this->assertTrue((bool) $row->unknown);
        $this->assertNull($row->current_active_users);
    }

    public function test_v15_clock_skewed_evidence_is_excluded(): void
    {
        $id = $this->object('inbound', 'inbound:502');
        for ($i = 0; $i < 3; $i++) {
            $this->obs($id, 'agent.instance', ['alive' => false, 'clock_offset_ms' => 60000]);
        }
        $this->assertSame('UNKNOWN', $this->engine->evaluate($id, $this->now), 'clock-skewed evidence is excluded, so the verdict must be UNKNOWN, not merely not-DOWN');
    }

    public function test_v16_single_root_event_and_single_sim_transaction_for_many_children(): void
    {
        // Root cause: the parent MACHINE itself is down (M-09 aggregation
        // anchors on the DOWN ancestor, not on a shared parent alone).
        $parent = $this->object('machine', 'machine:88');
        $this->instRounds($parent, false, 2);
        $children = [];
        foreach ([601, 602, 603] as $nodeId) {
            $cid = $this->object('inbound', 'inbound:' . $nodeId, ['parent_object_id' => $parent]);
            $this->registry->addEdge($cid, $parent);
            $this->instRounds($cid, false, 2);
            $children[] = $cid;
        }
        $summary = $this->engine->cycle($this->now->addMinute());
        $this->assertSame(4, $summary['down']);
        $this->assertSame(1, DB::table('autoheal_root_events')->count());
        $this->assertSame(4, DB::table('autoheal_root_event_objects')->count());
        $this->assertSame(1, DB::table('autoheal_sim_transactions')->count());
        $tx = DB::table('autoheal_sim_transactions')->first();
        $this->assertSame('SIMULATED', $tx->mode);
    }

    public function test_m09_unrelated_siblings_under_healthy_parent_stay_separate(): void
    {
        $parent = $this->object('machine', 'machine:89');
        $this->obs($parent, 'agent.instance', ['alive' => true]);
        foreach ([611, 612] as $nodeId) {
            $cid = $this->object('inbound', 'inbound:' . $nodeId, ['parent_object_id' => $parent]);
            $this->instRounds($cid, false, 2);
        }
        $this->engine->cycle($this->now->addMinute());
        $this->assertSame(2, DB::table('autoheal_root_events')->count());
    }

    public function test_path_domain_requires_dual_mainland_agreement(): void
    {
        $id = $this->object('entry', 'entry:10');
        $this->probeRounds($id, 'cn-shanghai', false, 3);
        $this->obs($id, 'probe.handshake', ['ok' => true, 'probe_point' => 'overseas-hk']);
        // Only one mainland point failing: NOT a PATH verdict.
        $this->assertNotSame('DOWN', $this->engine->evaluate($id, $this->now->addMinutes(3)));
        $this->probeRounds($id, 'cn-alt', false, 3);
        // Dual mainland failing but backend health unproven: still no PATH.
        $this->assertNotSame('DOWN', $this->engine->evaluate($id, $this->now->addMinutes(3)));
        $parent = $this->object('machine', 'machine:91');
        DB::table('autoheal_objects')->where('id', $id)->update(['parent_object_id' => $parent]);
        $this->engine->recordObservation($parent, 'agent', 'agent.instance', ['alive' => true], $this->now->addMinutes(3));
        $this->assertSame('DOWN', $this->engine->evaluate($id, $this->now->addMinutes(3)));
        $this->assertSame('PATH', $this->state($id)->fault_domain);
    }

    public function test_g4_shadow_audit_only_autoheal_tables_and_refuses_foreign(): void
    {
        $machine = ServerMachine::query()->create(['name' => 'AH fixture', 'token' => 'ah-token', 'is_active' => true]);
        Server::query()->create([
            'name' => 'AH node', 'type' => 'vless', 'host' => 'ah.example.test', 'port' => '443',
            'server_port' => 443, 'group_ids' => [], 'show' => 1, 'enabled' => true, 'rate' => 1,
            'sort' => 990, 'protocol_settings' => [], 'machine_id' => $machine->id,
        ]);
        $usersBefore = DB::table('v2_user')->count();
        $nodesBefore = DB::table('v2_server')->count();
        $this->registry->syncFromSources();
        $this->engine->cycle($this->now);
        $bad = DB::table('autoheal_shadow_audit')->where('table_name', 'not like', 'autoheal_%')->count();
        $this->assertSame(0, $bad);
        $this->assertSame($usersBefore, DB::table('v2_user')->count());
        $this->assertSame($nodesBefore, DB::table('v2_server')->count());
        $this->expectException(\InvalidArgumentException::class);
        ShadowAudit::record('v2_server', 1, 'insert');
    }

    public function test_ingest_endpoint_is_stopped_and_records_nothing(): void
    {
        $machine = ServerMachine::query()->create(['name' => 'AH ingest', 'token' => 'ah-ingest-token', 'is_active' => true]);
        $payload = [
            'machine_id' => $machine->id, 'token' => 'ah-ingest-token',
            'reports' => [[
                'observed_at' => '2026-11-29T12:00:00Z',
                'instance' => ['alive' => true, 'applied_version' => 3, 'generation' => 1],
                'metering_age_seconds' => 42,
            ]],
        ];
        // Endpoint stopped 2026-12-10 (AUTOHEAL shadow ended by user
        // order): the route is disabled, so neither a bad token nor a
        // valid one reaches the controller and nothing is recorded.
        // (Replaces test_ingest_endpoint_records_and_rejects_bad_token.)
        $this->postJson('/api/v2/diagnostics/autoheal/ingest', [...$payload, 'token' => 'wrong'])->assertStatus(404);
        $this->postJson('/api/v2/diagnostics/autoheal/ingest', $payload)->assertStatus(404);
        $this->assertSame(0, DB::table('autoheal_observations')->count());
    }

    public function test_g2_sampling_accounting_marks_missed(): void
    {
        $now = $this->now->toDateTimeString();
        foreach ([['done', 0], ['done', 1], ['missed', 2], ['done', 3]] as [$status, $add]) {
            DB::table('autoheal_probe_runs')->insert([
                'probe_point' => 'cn-shanghai',
                'scheduled_at' => $this->now->addMinutes($add)->toDateTimeString(),
                'status' => $status, 'started_at' => $now, 'finished_at' => $now,
            ]);
        }
        $acc = (new SystemChecks())->samplingCompleteness($this->now->subHour(), $this->now->addHour());
        $this->assertSame(4, $acc['planned']);
        $this->assertSame(3, $acc['done']);
        $this->assertSame(1, $acc['missed']);
        $this->assertEqualsWithDelta(0.75, $acc['completeness'], 0.001);
    }

    public function test_p09_runtime_identity_readback_not_self_declared_scope(): void
    {
        DB::table('autoheal_credential_checks')->insert([
            'name' => 'scoped', 'kind' => 'test', 'expires_at' => null,
            'permission_scope' => 'dns:write', 'status' => 'unknown', 'last_checked_at' => null,
        ]);
        (new SystemChecks())->runP09($this->now);
        // Evidence row exists and carries the REAL runtime readback
        // (driver + grants detail), not a self-declared scope string.
        $check = DB::table('autoheal_system_checks')->where('check_name', 'p09_runtime_identity')->first();
        $this->assertNotNull($check);
        // Recorded statuses must fit the MySQL column enums (strict mode
        // rejects the raw identity vocabulary; SQLite does not enforce).
        $this->assertContains($check->status, ['ok', 'warning', 'failed', 'unknown']);
        $this->assertStringContainsString('identity_status', (string) $check->detail);
        $this->assertContains(DB::table('autoheal_credential_checks')->where('name', 'scoped')->value('status'),
            ['ok', 'expiring', 'expired', 'overprivileged', 'unknown']);
        $this->assertStringContainsString('driver', (string) $check->detail);
        // A declared scope string alone never certifies or condemns.
        $this->assertNotSame('overprivileged', DB::table('autoheal_credential_checks')->where('name', 'scoped')->value('status'));
    }

    public function test_m13r1_null_alive_is_unknown_never_death(): void
    {
        $id = $this->object('inbound', 'inbound:504');
        // Agent reports alive=null (indeterminate measurement) repeatedly.
        for ($i = 0; $i < 3; $i++) {
            $this->engine->recordObservation($id, 'agent', 'agent.instance',
                ['alive' => null, 'config_applied' => true], $this->now->addMinutes($i));
        }
        $this->assertSame('UNKNOWN', $this->engine->evaluate($id, $this->now->addMinutes(3)), 'alive=null is indeterminate measurement: verdict must be UNKNOWN');
        $this->assertSame('UNKNOWN', $this->state($id)->health_state);
    }

    public function test_m14r1_overseas_contradiction_blocks_external(): void
    {
        $id = $this->object('entry', 'entry:12', ['metadata' => ['kind' => 'third_party_forward']]);
        // Backend health UNKNOWN (no backend evidence at all): an
        // EXTERNAL verdict would have to exclude a backend cause, which
        // unknown evidence cannot do.
        $this->probeRounds($id, 'cn-shanghai', false, 3);
        $this->probeRounds($id, 'cn-alt', false, 3);
        $this->probeRounds($id, 'overseas-hk', false, 3);
        // The other overseas point explicitly SUCCEEDS: contradictory
        // evidence can never ground an EXTERNAL attribution.
        $this->engine->recordObservation($id, 'probe', 'probe.handshake',
            ['ok' => true, 'probe_point' => 'overseas-jp'], $this->now->addMinutes(3));
        $this->assertSame('SUSPECT', $this->engine->evaluate($id, $this->now->addMinutes(3)), 'contradictory overseas evidence can ground neither DOWN nor EXTERNAL: verdict must be SUSPECT');
        $this->assertSame('SUSPECT', $this->state($id)->health_state);
        $this->assertSame('UNKNOWN', $this->state($id)->fault_domain);
    }

    public function test_m12r1_probe_plan_is_per_entry(): void
    {
        foreach ([1, 2] as $eid) {
            DB::table('log_entries')->insert([
                'provider' => 'test', 'entry_key' => 'k' . $eid, 'hostname' => 'e' . $eid . '.example',
                'kind' => 'direct', 'created_at' => $this->now->toDateTimeString(),
                'updated_at' => $this->now->toDateTimeString(),
            ]);
        }
        $entries = DB::table('log_entries')->pluck('entry_id')->all();
        // Only entry #1 was actually sampled by cn-shanghai in this slot.
        DB::table('log_probe_results')->insert([
            'entry_id' => $entries[0], 'probe_point' => 'cn-shanghai',
            'checked_at' => $this->now->toDateTimeString(), 'target_ip' => '192.0.2.1',
            'dns_state' => 'ok', 'tcp_state' => 'ok', 'handshake_state' => 'ok',
            'report_digest' => str_repeat('a', 64), 'received_at' => $this->now->toDateTimeString(),
        ]);
        (new SystemChecks())->reconcileProbeRuns($this->now);
        $rows = DB::table('autoheal_probe_runs')->where('probe_point', 'cn-shanghai')
            ->where('scheduled_at', $this->now->startOfHour()->addMinutes(intdiv($this->now->minute, 5) * 5)->toDateTimeString())
            ->get()->keyBy('entry_id');
        $this->assertSame('done', $rows[$entries[0]]->status);
        $this->assertNotSame('done', $rows[$entries[1]]->status); // 1 of 2 sampled != 100%
    }

    public function test_m05r1_seed_dedupe_and_metadata_merge(): void
    {
        // A machine object already carrying a retired IP in its metadata:
        // the seed must not create a second machine:ip: identity for it.
        $mid = $this->object('machine', 'machine:4242', ['metadata' => ['ip' => '192.0.2.170']]);
        $this->registry->seedRetired();
        $this->assertSame(0, DB::table('autoheal_objects')->where('object_key', 'machine:ip:192.0.2.170')->count());
        $this->assertSame(3, DB::table('autoheal_objects')->where('object_key', 'like', 'machine:ip:%')->count());
        // Metadata merge: collector keys survive later syncs.
        $alias = $this->object('dns_alias', 'dns_alias:keep.example', ['metadata' => ['last_recursive' => ['192.0.2.5']]]);
        $this->registry->upsertObject('dns_alias', 'dns_alias:keep.example', ['display_name' => 'keep.example']);
        $meta = json_decode(DB::table('autoheal_objects')->find($alias)->metadata, true);
        $this->assertSame(['192.0.2.5'], $meta['last_recursive']);
    }

    public function test_m09r1_event_stays_open_until_members_confirmed_healthy(): void
    {
        $parent = $this->object('machine', 'machine:93');
        $child = $this->object('inbound', 'inbound:613', ['parent_object_id' => $parent]);
        $this->registry->addEdge($child, $parent);
        $this->instRounds($parent, false, 2);
        $this->instRounds($child, false, 2);
        $this->engine->cycle($this->now->addMinute());
        $this->assertSame(1, DB::table('autoheal_root_events')->where('status', 'OPEN')->count());
        // Evidence expires (TTL 600s): members decay to UNKNOWN - the
        // event must stay OPEN, because not-DOWN is not recovery.
        $this->engine->cycle($this->now->addMinutes(30));
        $this->assertSame(1, DB::table('autoheal_root_events')->where('status', 'OPEN')->count());
        $this->assertSame('UNKNOWN', $this->state($child)->health_state);
    }

    public function test_m02r2_one_unproven_dependency_blocks_backend_healthy(): void
    {
        $entry = $this->object('entry', 'entry:21');
        $inbound = $this->object('inbound', 'inbound:621');
        $machine = $this->object('machine', 'machine:94');
        DB::table('autoheal_objects')->where('id', $inbound)->update(['parent_object_id' => $machine]);
        $this->registry->addEdge($entry, $inbound);
        // Machine proven healthy; the inbound itself has NO evidence.
        $this->obs($machine, 'agent.instance', ['alive' => true]);
        $this->assertSame('unknown', $this->engine->backendHealth(DB::table('autoheal_objects')->find($entry), $this->now));
        // Prove the inbound too: now the whole set is healthy.
        $this->obs($inbound, 'agent.instance', ['alive' => true]);
        $this->assertSame('healthy', $this->engine->backendHealth(DB::table('autoheal_objects')->find($entry), $this->now));
    }

    public function test_m11r2_same_cycle_successes_count_once(): void
    {
        $id = $this->object('entry', 'entry:22');
        $t = $this->now;
        // DOWN first (PATH): dual mainland fail rounds + backend healthy.
        $parent = $this->object('machine', 'machine:95');
        DB::table('autoheal_objects')->where('id', $id)->update(['parent_object_id' => $parent]);
        $this->obs($parent, 'agent.instance', ['alive' => true]);
        $this->probeRounds($id, 'cn-shanghai', false, 3);
        $this->probeRounds($id, 'cn-alt', false, 3);
        $this->engine->recordObservation($id, 'probe', 'probe.handshake', ['ok' => true, 'probe_point' => 'overseas-hk'], $t->addMinutes(3));
        $this->assertSame('DOWN', $this->engine->evaluate($id, $t->addMinutes(3)));
        // Three probe successes inside ONE minute = ONE recovery cycle.
        foreach (['cn-shanghai', 'cn-alt', 'overseas-hk'] as $pt) {
            $this->engine->recordObservation($id, 'probe', 'probe.handshake', ['ok' => true, 'probe_point' => $pt], $t->addMinutes(4));
        }
        $this->assertSame('RECOVERING', $this->engine->evaluate($id, $t->addMinutes(4)));
        // Much later, with only ONE fresh cycle in the evidence window,
        // recovery still cannot confirm: one cycle is one round.
        $this->engine->recordObservation($id, 'probe', 'probe.handshake', ['ok' => true, 'probe_point' => 'cn-shanghai'], $t->addMinutes(39));
        $this->assertSame('RECOVERING', $this->engine->evaluate($id, $t->addMinutes(40)));
    }

    public function test_m07r2_contradictory_leg_report_is_dropped(): void
    {
        $machine = \App\Models\ServerMachine::query()->create(['name' => 'm7', 'token' => 'tok-m7', 'is_active' => true]);
        $this->object('machine', 'machine:' . $machine->id, ['machine_id' => $machine->id]);
        $legId = $this->object('leg', 'leg:RL7', ['relay_rule_id' => 'RL7', 'machine_id' => $machine->id]);
        $ingest = new HealthIngest($this->engine);
        $bad = ['machine_id' => $machine->id, 'reports' => [[
            'relay_rule_id' => 'RL7', 'observed_at' => '2026-11-29T12:00:00Z',
            'leg' => ['ok' => true, 'consecutive_fails' => 999],
        ]]];
        $this->assertSame(0, $ingest->receive($bad, $this->now));
        $good = ['machine_id' => $machine->id, 'reports' => [[
            'relay_rule_id' => 'RL7', 'observed_at' => '2026-11-29T12:00:00Z',
            'leg' => ['ok' => false, 'consecutive_fails' => 2, 'target_port' => 443],
        ]]];
        $this->assertSame(1, $ingest->receive($good, $this->now));
        $this->assertSame(1, DB::table('autoheal_observations')->where('object_id', $legId)->count());
    }

    public function test_m04r2_dedupe_key_is_database_enforced(): void
    {
        $id = $this->object('entry', 'entry:23');
        $key = 'hs|' . hash('sha256', '23|cn-shanghai|2026-11-29 12:00:00');
        $a = $this->engine->recordObservation($id, 'probe', 'probe.handshake',
            ['ok' => true, 'probe_point' => 'cn-shanghai'], $this->now, '1', 'h:1', $key);
        $b = $this->engine->recordObservation($id, 'probe', 'probe.handshake',
            ['ok' => true, 'probe_point' => 'cn-shanghai'], $this->now, '1', 'h:1', $key);
        $this->assertGreaterThan(0, $a);
        $this->assertSame(0, $b); // duplicate ignored by the unique index
        $this->assertSame(1, DB::table('autoheal_observations')->where('object_id', $id)->count());
    }

    /** Entry on a measured-healthy backend machine (PATH test fixture). */
    private function entryOnHealthyBackend(string $entryKey, string $machineKey): int
    {
        $entry = $this->object('entry', $entryKey);
        $machine = $this->object('machine', $machineKey);
        DB::table('autoheal_objects')->where('id', $entry)->update(['parent_object_id' => $machine]);
        $this->obs($machine, 'agent.instance', ['alive' => true]);
        return $entry;
    }

    public function test_m02r3_applied_state_alone_never_proves_machine_healthy(): void
    {
        $machine = $this->object('machine', 'machine:96');
        // APPLIED is configuration consistency only (M-02-R3): on its own
        // the machine must stay unknown, never healthy.
        $this->obs($machine, 'panel.relay_applied_state', ['state' => 'APPLIED']);
        $this->assertSame('unknown', $this->engine->backendHealth(DB::table('autoheal_objects')->find($machine), $this->now));
        // Measured evidence still proves health - the removal is surgical.
        $this->obs($machine, 'agent.instance', ['alive' => true]);
        $this->assertSame('healthy', $this->engine->backendHealth(DB::table('autoheal_objects')->find($machine), $this->now));
    }

    public function test_m04r3_self_failure_taints_only_that_point_that_round(): void
    {
        $id = $this->entryOnHealthyBackend('entry:31', 'machine:97');
        $t = $this->now;
        // Minutes 0-2: shanghai's own canary fails in the SAME rounds as
        // its handshake failures (tainted); cn-alt fails cleanly;
        // overseas reports success at minute 2.
        for ($i = 0; $i < 3; $i++) {
            $this->engine->recordObservation($id, 'probe', 'probe.self',
                ['ok' => false, 'probe_point' => 'cn-shanghai'], $t->addMinutes($i));
            $this->engine->recordObservation($id, 'probe', 'probe.handshake',
                ['ok' => false, 'probe_point' => 'cn-shanghai'], $t->addMinutes($i));
            $this->engine->recordObservation($id, 'probe', 'probe.handshake',
                ['ok' => false, 'probe_point' => 'cn-alt'], $t->addMinutes($i));
        }
        $this->engine->recordObservation($id, 'probe', 'probe.handshake',
            ['ok' => true, 'probe_point' => 'overseas-hk'], $t->addMinutes(2));
        // The clean failing point raises an unattributed suspicion.
        $this->assertSame('SUSPECT', $this->engine->evaluate($id, $t->addMinutes(2)));
        $this->assertSame('UNKNOWN', $this->state($id)->fault_domain);
        $evaluation = DB::table('autoheal_evaluations')->where('object_id', $id)->latest('id')->first();
        $this->assertEquals(['cn-alt' => 3, 'overseas-hk' => 0], json_decode($evaluation->evidence, true)['failure_rounds_by_point']);
        // Minutes 3-5: shanghai healthy again (canary ok) and failing for
        // real - those rounds count, and the PATH verdict lands.
        for ($i = 3; $i < 6; $i++) {
            $this->engine->recordObservation($id, 'probe', 'probe.self',
                ['ok' => true, 'probe_point' => 'cn-shanghai'], $t->addMinutes($i));
            $this->engine->recordObservation($id, 'probe', 'probe.handshake',
                ['ok' => false, 'probe_point' => 'cn-shanghai'], $t->addMinutes($i));
            $this->engine->recordObservation($id, 'probe', 'probe.handshake',
                ['ok' => false, 'probe_point' => 'cn-alt'], $t->addMinutes($i));
        }
        $this->engine->recordObservation($id, 'probe', 'probe.handshake',
            ['ok' => true, 'probe_point' => 'overseas-hk'], $t->addMinutes(5));
        $this->assertSame('DOWN', $this->engine->evaluate($id, $t->addMinutes(5)));
        $this->assertSame('PATH', $this->state($id)->fault_domain);
    }

    public function test_m04r3_banned_patrol_account_taints_all_handshakes_and_alerts(): void
    {
        $id = $this->entryOnHealthyBackend('entry:32', 'machine:98');
        DB::table('v2_user')->where('id', (int) config('autoheal.patrol_user_id'))->update(['banned' => 1]);
        $this->probeRounds($id, 'cn-shanghai', false, 3);
        $this->probeRounds($id, 'cn-alt', false, 3);
        $this->engine->recordObservation($id, 'probe', 'probe.handshake',
            ['ok' => true, 'probe_point' => 'overseas-hk'], $this->now->addMinutes(3));
        // Every handshake failure is credential-tainted (V05): no DOWN,
        // an evidence-insufficiency verdict and the dedicated alert.
        $this->assertSame('UNKNOWN', $this->engine->evaluate($id, $this->now->addMinutes(3)));
        $this->assertNotSame('DOWN', $this->state($id)->health_state);
        $rule = DB::table('autoheal_evaluations')->where('object_id', $id)->orderByDesc('id')->value('rule');
        $this->assertSame('probe_evidence_insufficient', $rule);
        $this->assertGreaterThanOrEqual(1, DB::table('autoheal_alerts')
            ->where('object_id', $id)->where('kind', 'probe_credential_invalid')->count());
    }

    public function test_m04r3_valid_patrol_account_handshake_failures_count_normally(): void
    {
        $id = $this->entryOnHealthyBackend('entry:33', 'machine:99');
        // Control group: the fixture patrol account is valid, so the
        // identical failure pattern judges normally (no exemption).
        $this->probeRounds($id, 'cn-shanghai', false, 3);
        $this->probeRounds($id, 'cn-alt', false, 3);
        $this->engine->recordObservation($id, 'probe', 'probe.handshake',
            ['ok' => true, 'probe_point' => 'overseas-hk'], $this->now->addMinutes(3));
        $this->assertSame('DOWN', $this->engine->evaluate($id, $this->now->addMinutes(3)));
        $this->assertSame('PATH', $this->state($id)->fault_domain);
        $this->assertSame(0, DB::table('autoheal_alerts')->where('kind', 'probe_credential_invalid')->count());
    }

    public function test_m11r3_recovery_window_survives_evidence_expiry(): void
    {
        // GPT round-4 counterexample, minutes mapped onto the PATH
        // timeline: DOWN -> RECOVERING 12:05, failure again 12:15, that
        // evidence expired by 12:26, healthy rounds at 12:30 must NOT
        // confirm; 12:45 is the earliest legal confirmation.
        $id = $this->entryOnHealthyBackend('entry:34', 'machine:100');
        $t = $this->now;
        $okAt = function (int $m) use ($id, $t) {
            $this->engine->recordObservation($id, 'probe', 'probe.handshake',
                ['ok' => true, 'probe_point' => 'cn-shanghai'], $t->addMinutes($m));
        };
        $this->probeRounds($id, 'cn-shanghai', false, 3);
        $this->probeRounds($id, 'cn-alt', false, 3);
        $this->engine->recordObservation($id, 'probe', 'probe.handshake',
            ['ok' => true, 'probe_point' => 'overseas-hk'], $t->addMinutes(2));
        $this->assertSame('DOWN', $this->engine->evaluate($id, $t->addMinutes(3)));
        foreach ([3, 4, 5] as $m) {
            $okAt($m);
        }
        $this->assertSame('RECOVERING', $this->engine->evaluate($id, $t->addMinutes(5)));
        // Failure again at 12:15 - persisted even though no transition fires.
        $this->engine->recordObservation($id, 'probe', 'probe.handshake',
            ['ok' => false, 'probe_point' => 'cn-shanghai'], $t->addMinutes(15));
        $this->engine->recordObservation($id, 'probe', 'probe.handshake',
            ['ok' => false, 'probe_point' => 'cn-alt'], $t->addMinutes(15));
        $this->assertSame('RECOVERING', $this->engine->evaluate($id, $t->addMinutes(15)));
        $this->assertSame('2026-11-29 12:15:00', $this->state($id)->last_failure_at);
        $this->assertSame('PATH', $this->state($id)->last_fault_domain);
        // 12:26: the 12:15 evidence is beyond the 600s TTL; the window
        // must still run from 12:15, not from the 12:05 recovery start.
        foreach ([24, 25, 26] as $m) {
            $okAt($m);
        }
        $this->assertSame('RECOVERING', $this->engine->evaluate($id, $t->addMinutes(26)));
        foreach ([28, 29, 30] as $m) {
            $okAt($m);
        }
        $this->assertSame('RECOVERING', $this->engine->evaluate($id, $t->addMinutes(30)));
        // 12:45 = 12:15 + 1800s: confirmation becomes legal.
        foreach ([43, 44, 45] as $m) {
            $okAt($m);
        }
        $this->assertSame('HEALTHY', $this->engine->evaluate($id, $t->addMinutes(45)));
    }

    public function test_m11r3_unknown_transit_keeps_path_window_and_domain(): void
    {
        $id = $this->entryOnHealthyBackend('entry:35', 'machine:101');
        $t = $this->now;
        $okAt = function (int $m) use ($id, $t) {
            $this->engine->recordObservation($id, 'probe', 'probe.handshake',
                ['ok' => true, 'probe_point' => 'cn-shanghai'], $t->addMinutes($m));
        };
        $this->probeRounds($id, 'cn-shanghai', false, 3);
        $this->probeRounds($id, 'cn-alt', false, 3);
        $this->engine->recordObservation($id, 'probe', 'probe.handshake',
            ['ok' => true, 'probe_point' => 'overseas-hk'], $t->addMinutes(2));
        $this->assertSame('DOWN', $this->engine->evaluate($id, $t->addMinutes(3)));
        foreach ([3, 4, 5] as $m) {
            $okAt($m);
        }
        $this->assertSame('RECOVERING', $this->engine->evaluate($id, $t->addMinutes(5)));
        // All evidence lapses: UNKNOWN transit overwrites fault_domain
        // but must NOT clear the persisted failure basis.
        $this->assertSame('UNKNOWN', $this->engine->evaluate($id, $t->addMinutes(20)));
        $this->assertSame('PATH', $this->state($id)->last_fault_domain);
        $this->assertNotNull($this->state($id)->last_failure_at);
        // Re-entry uses the original PATH domain, not UNKNOWN.
        foreach ([48, 49, 50] as $m) {
            $okAt($m);
        }
        $this->assertSame('RECOVERING', $this->engine->evaluate($id, $t->addMinutes(50)));
        $this->assertSame('PATH', $this->state($id)->fault_domain);
        // 12:56 is past a 300s default window but far inside the PATH
        // 1800s window (from the 12:50 re-entry): still RECOVERING.
        foreach ([54, 55, 56] as $m) {
            $okAt($m);
        }
        $this->assertSame('RECOVERING', $this->engine->evaluate($id, $t->addMinutes(56)));
        foreach ([78, 79, 80] as $m) {
            $okAt($m);
        }
        $this->assertSame('HEALTHY', $this->engine->evaluate($id, $t->addMinutes(80)));
    }

    public function test_m12r3_long_outage_backfill_advances_from_watermark(): void
    {
        DB::table('log_entries')->insert([
            'provider' => 'test', 'entry_key' => 'gap1', 'hostname' => 'gap.example',
            'kind' => 'direct', 'created_at' => $this->now->toDateTimeString(),
            'updated_at' => $this->now->toDateTimeString(),
        ]);
        $eid = (int) DB::table('log_entries')->value('entry_id');
        DB::table('log_probe_results')->insert([
            'entry_id' => $eid, 'probe_point' => 'cn-shanghai',
            'checked_at' => $this->now->toDateTimeString(), 'target_ip' => '192.0.2.1',
            'dns_state' => 'ok', 'tcp_state' => 'ok', 'handshake_state' => 'ok',
            'report_digest' => str_repeat('b', 64), 'received_at' => $this->now->toDateTimeString(),
        ]);
        // Watermark 72h in the past (scheduler outage).
        DB::table('autoheal_probe_runs')->insert([
            'probe_point' => 'cn-shanghai', 'entry_id' => $eid,
            'scheduled_at' => $this->now->subHours(72)->toDateTimeString(),
            'status' => 'missed', 'started_at' => null, 'finished_at' => null,
        ]);
        $checks = new SystemChecks();
        // Run 1 advances at most 24h FROM THE WATERMARK (to -48h), it
        // does not jump to the last 24h before now.
        $checks->reconcileProbeRuns($this->now);
        $this->assertSame('2026-11-27 11:50:00', DB::table('autoheal_probe_runs')->max('scheduled_at'));
        // Run 2 advances the next 24h - no permanent hole.
        $checks->reconcileProbeRuns($this->now);
        $this->assertSame('2026-11-28 11:40:00', DB::table('autoheal_probe_runs')->max('scheduled_at'));
        $this->assertSame(0, DB::table('autoheal_probe_runs')
            ->where('scheduled_at', '>', '2026-11-28 11:40:00')->count());
    }

    public function test_m12r3_sample_completes_exactly_one_slot(): void
    {
        DB::table('log_entries')->insert([
            'provider' => 'test', 'entry_key' => 'sus1', 'hostname' => 'sus.example',
            'kind' => 'direct', 'created_at' => $this->now->toDateTimeString(),
            'updated_at' => $this->now->toDateTimeString(),
        ]);
        $eid = (int) DB::table('log_entries')->value('entry_id');
        $oid = $this->object('entry', 'entry:' . $eid);
        // SUSPECT since 12:01: 1-minute slots may not start earlier.
        DB::table('autoheal_health_states')->where('object_id', $oid)
            ->update(['health_state' => 'SUSPECT', 'state_since' => '2026-11-29 12:01:00']);
        $sample = function (string $at) use ($eid) {
            DB::table('log_probe_results')->insert([
                'entry_id' => $eid, 'probe_point' => 'cn-shanghai',
                'checked_at' => $at, 'target_ip' => '192.0.2.1',
                'dns_state' => 'ok', 'tcp_state' => 'ok', 'handshake_state' => 'ok',
                'report_digest' => str_repeat('c', 64), 'received_at' => $at,
            ]);
        };
        $sample('2026-11-29 12:02:30'); // belongs to the 12:02 1-minute slot only
        $sample('2026-11-29 12:00:20'); // boundary sample: the 12:00 slot only
        $now2 = $this->now->addMinutes(5); // 12:05
        (new SystemChecks())->reconcileProbeRuns($now2);
        $rows = DB::table('autoheal_probe_runs')->where('probe_point', 'cn-shanghai')->where('entry_id', $eid)
            ->get()->keyBy('scheduled_at');
        $this->assertSame('done', $rows['2026-11-29 12:02:00']->status);
        $this->assertSame('done', $rows['2026-11-29 12:00:00']->status);
        // Exactly two completions: neither sample filled a second slot.
        $this->assertSame(2, DB::table('autoheal_probe_runs')->where('entry_id', $eid)->where('status', 'done')->count());
        foreach (['2026-11-29 12:01:00', '2026-11-29 12:03:00', '2026-11-29 12:04:00', '2026-11-29 12:05:00'] as $slot) {
            $this->assertNotSame('done', $rows[$slot]->status);
        }
        // No 1-minute slot exists before the SUSPECT state took effect.
        $this->assertSame(0, DB::table('autoheal_probe_runs')->where('entry_id', $eid)
            ->whereIn('scheduled_at', ['2026-11-29 11:56:00', '2026-11-29 11:57:00', '2026-11-29 11:58:00', '2026-11-29 11:59:00'])
            ->whereRaw("strftime('%M', scheduled_at) NOT IN ('00','05','10','15','20','25','30','35','40','45','50','55')")->count());
        // Re-running the same reconciliation adds no rows and never errors.
        $countBefore = DB::table('autoheal_probe_runs')->where('entry_id', $eid)->count();
        (new SystemChecks())->reconcileProbeRuns($now2);
        $this->assertSame($countBefore, DB::table('autoheal_probe_runs')->where('entry_id', $eid)->count());
    }

    public function test_m12r4_sample_attribution_survives_suspect_recovery_across_cycles(): void
    {
        // GPT round-5 counterexample timeline: 12:01 entry goes
        // SUSPECT, 12:02 the only sample arrives, 12:05 reconciliation
        // completes the 12:02 1-minute slot, 12:10 the entry recovers,
        // 12:15 reconciliation must NOT re-attribute the same sample
        // to the 12:00 5-minute slot.
        DB::table('log_entries')->insert([
            'provider' => 'test', 'entry_key' => 'rec1', 'hostname' => 'rec.example',
            'kind' => 'direct', 'created_at' => $this->now->toDateTimeString(),
            'updated_at' => $this->now->toDateTimeString(),
        ]);
        $eid = (int) DB::table('log_entries')->value('entry_id');
        $oid = $this->object('entry', 'entry:' . $eid);
        DB::table('autoheal_health_states')->where('object_id', $oid)
            ->update(['health_state' => 'SUSPECT', 'state_since' => '2026-11-29 12:01:00']);
        DB::table('log_probe_results')->insert([
            'entry_id' => $eid, 'probe_point' => 'cn-shanghai',
            'checked_at' => '2026-11-29 12:02:30', 'target_ip' => '192.0.2.1',
            'dns_state' => 'ok', 'tcp_state' => 'ok', 'handshake_state' => 'ok',
            'report_digest' => str_repeat('d', 64), 'received_at' => '2026-11-29 12:02:30',
        ]);
        $checks = new SystemChecks();
        $checks->reconcileProbeRuns($this->now->addMinutes(5)); // 12:05
        $rows = DB::table('autoheal_probe_runs')->where('probe_point', 'cn-shanghai')->where('entry_id', $eid)
            ->get()->keyBy('scheduled_at');
        $this->assertSame('done', $rows['2026-11-29 12:02:00']->status);
        $this->assertNotSame('done', $rows['2026-11-29 12:00:00']->status);
        // 12:10 the entry recovers; the materialised 12:02 slot must
        // stay in the plan at the 12:15 reconciliation.
        DB::table('autoheal_health_states')->where('object_id', $oid)
            ->update(['health_state' => 'HEALTHY', 'state_since' => '2026-11-29 12:10:00']);
        $checks->reconcileProbeRuns($this->now->addMinutes(15)); // 12:15
        $rows = DB::table('autoheal_probe_runs')->where('probe_point', 'cn-shanghai')->where('entry_id', $eid)
            ->get()->keyBy('scheduled_at');
        $this->assertSame('done', $rows['2026-11-29 12:02:00']->status);
        $this->assertNotSame('done', $rows['2026-11-29 12:00:00']->status);
        // The single sample still completes exactly one slot in total,
        // and no duplicate row was materialised for any slot.
        $this->assertSame(1, DB::table('autoheal_probe_runs')->where('entry_id', $eid)->where('status', 'done')->count());
        $total = DB::table('autoheal_probe_runs')->where('entry_id', $eid)->count();
        $distinct = DB::table('autoheal_probe_runs')->where('entry_id', $eid)
            ->distinct()->count('scheduled_at');
        $this->assertSame($total, $distinct);
    }

    public function test_retired_disabled_and_closed_mapping_entries_stop_planning_at_cutoff(): void
    {
        $now = $this->now->addMinutes(10);
        foreach (['active', 'retired', 'disabled', 'closed', 'both', 'open', 'unsynced'] as $key) {
            $entries[$key] = DB::table('log_entries')->insertGetId([
                'provider' => 'test', 'entry_key' => $key, 'hostname' => $key . '.example',
                'kind' => 'direct', 'created_at' => $this->now, 'updated_at' => $this->now,
            ], 'entry_id');
        }
        $this->object('entry', 'entry:' . $entries['active']);
        $this->travelTo($this->now->addMinutes(5));
        foreach (['retired' => 'RETIRED', 'disabled' => 'DISABLED', 'both' => 'RETIRED'] as $key => $lifecycle) {
            $oid = $this->object('entry', 'entry:' . $entries[$key]);
            $this->registry->setLifecycle($oid, $lifecycle);
        }
        foreach (['closed', 'open', 'both'] as $key) {
            $mapping = [
                'entry_id' => $entries[$key], 'entry_ip' => '192.0.2.1',
                'backend_node_id' => 1, 'backend_port' => 443,
                'valid_from' => $this->now->subHour(), 'valid_to' => $this->now,
                'provenance' => 'manual_check', 'mapping_confidence' => 'VERIFIED_DIRECT',
                'created_by' => 'test', 'created_at' => $this->now,
            ];
            DB::table('log_entry_mappings')->insert($mapping);
            if ($key === 'open') {
                DB::table('log_entry_mappings')->insert(array_replace($mapping, [
                    'valid_from' => $this->now, 'valid_to' => null,
                ]));
            }
        }
        $runs = DB::table('autoheal_probe_runs');
        $history = [];
        foreach (['11:56:00' => 'planned', '11:57:00' => 'missed', '12:05:00' => 'planned'] as $time => $status) {
            $history[] = $runs->insertGetId([
                'entry_id' => $entries['retired'], 'probe_point' => 'cn-shanghai',
                'scheduled_at' => '2026-11-29 ' . $time, 'status' => $status,
            ]);
        }
        $snapshot = (clone $runs)->whereIn('id', $history)->orderBy('id')->get()->toJson();
        DB::table('log_probe_results')->insert([
            'entry_id' => $entries['retired'], 'probe_point' => 'cn-shanghai',
            'checked_at' => '2026-11-29 11:57:30', 'target_ip' => '192.0.2.1',
            'dns_state' => 'ok', 'tcp_state' => 'ok', 'handshake_state' => 'ok',
            'report_digest' => str_repeat('d', 64), 'received_at' => $this->now,
        ]);
        $checks = new SystemChecks();
        $checks->reconcileProbeRuns($now);
        $checks->reconcileProbeRuns($now->addMinutes(5));

        foreach (['active', 'open', 'unsynced'] as $key) {
            $this->assertTrue((clone $runs)->where('entry_id', $entries[$key])
                ->where('scheduled_at', '2026-11-29 12:15:00')->exists(), $key);
        }
        foreach (['retired' => '12:05:00', 'disabled' => '12:05:00', 'closed' => '12:00:00', 'both' => '12:00:00'] as $key => $end) {
            $entryRuns = (clone $runs)->where('entry_id', $entries[$key]);
            $cutoff = CarbonImmutable::parse('2026-11-29 ' . $end, 'UTC');
            $this->assertTrue((clone $entryRuns)->where('scheduled_at', $cutoff->subMinutes(5))->exists(), $key);
            $this->assertFalse($entryRuns->where('scheduled_at', '>=', $cutoff)->whereNotIn('id', $history)->exists(), $key);
        }
        $this->assertSame($snapshot, (clone $runs)->whereIn('id', $history)->orderBy('id')->get()->toJson());
        $this->assertFalse((clone $runs)->where('entry_id', $entries['retired'])->where('status', 'done')->exists());
    }

    public function test_lifecycle_cutoff_survives_registry_sync(): void
    {
        $entryId = DB::table('log_entries')->insertGetId([
            'provider' => 'test', 'entry_key' => 'retired-sync', 'hostname' => 'retired-sync.example',
            'kind' => 'direct', 'created_at' => $this->now, 'updated_at' => $this->now,
        ], 'entry_id');
        $key = 'entry:' . $entryId;
        $objectId = $this->object('entry', $key);
        $cutoff = $this->now->addMinutes(5);
        $this->travelTo($cutoff);
        $this->registry->setLifecycle($objectId, 'RETIRED');

        foreach ([10, 15] as $minutes) {
            $syncAt = $this->now->addMinutes($minutes);
            $this->travelTo($syncAt);
            $this->registry->upsertObject('entry', $key);
            $row = DB::table('autoheal_objects')->find($objectId);
            $this->assertSame($syncAt->toDateTimeString(), $row->updated_at);
            $this->assertSame($cutoff->toDateTimeString(), $row->lifecycle_effective_at);
        }

        DB::table('log_probe_results')->insert([
            'entry_id' => $entryId, 'probe_point' => 'cn-shanghai',
            'checked_at' => $this->now->subMinutes(3)->addSeconds(30), 'target_ip' => '192.0.2.1',
            'dns_state' => 'ok', 'tcp_state' => 'ok', 'handshake_state' => 'ok',
            'report_digest' => str_repeat('d', 64), 'received_at' => $this->now,
        ]);
        $checks = new SystemChecks();
        $runs = DB::table('autoheal_probe_runs')->where('entry_id', $entryId);
        foreach ([20, 25] as $minutes) {
            $checks->reconcileProbeRuns($this->now->addMinutes($minutes));
            $this->assertFalse((clone $runs)->where('scheduled_at', '>=', $cutoff)->exists());
            $this->assertTrue((clone $runs)->where('scheduled_at', $cutoff->subMinutes(5))->exists());
        }
    }

    public function test_m12r4_five_minute_attribution_is_not_reopened_by_later_suspect(): void
    {
        // First-come attribution is final: a sample that completed the
        // 12:00 5-minute slot while the entry was healthy must not be
        // re-attributed to a 1-minute slot when the entry later goes
        // SUSPECT (SUSPECT 1-minute slots start at state_since, and
        // materialised history is never re-interpreted).
        DB::table('log_entries')->insert([
            'provider' => 'test', 'entry_key' => 'late1', 'hostname' => 'late.example',
            'kind' => 'direct', 'created_at' => $this->now->toDateTimeString(),
            'updated_at' => $this->now->toDateTimeString(),
        ]);
        $eid = (int) DB::table('log_entries')->value('entry_id');
        $oid = $this->object('entry', 'entry:' . $eid);
        DB::table('log_probe_results')->insert([
            'entry_id' => $eid, 'probe_point' => 'cn-shanghai',
            'checked_at' => '2026-11-29 12:02:30', 'target_ip' => '192.0.2.1',
            'dns_state' => 'ok', 'tcp_state' => 'ok', 'handshake_state' => 'ok',
            'report_digest' => str_repeat('e', 64), 'received_at' => '2026-11-29 12:02:30',
        ]);
        $checks = new SystemChecks();
        $checks->reconcileProbeRuns($this->now->addMinutes(5)); // 12:05, entry healthy
        $rows = DB::table('autoheal_probe_runs')->where('probe_point', 'cn-shanghai')->where('entry_id', $eid)
            ->get()->keyBy('scheduled_at');
        $this->assertSame('done', $rows['2026-11-29 12:00:00']->status);
        $this->assertFalse(isset($rows['2026-11-29 12:02:00']));
        $this->assertSame(1, DB::table('autoheal_probe_runs')->where('entry_id', $eid)->where('status', 'done')->count());
        // Entry goes SUSPECT at 12:10; the 12:15 reconciliation must
        // leave the 12:02 sample's attribution untouched.
        DB::table('autoheal_health_states')->where('object_id', $oid)
            ->update(['health_state' => 'SUSPECT', 'state_since' => '2026-11-29 12:10:00']);
        $checks->reconcileProbeRuns($this->now->addMinutes(15)); // 12:15
        $rows = DB::table('autoheal_probe_runs')->where('probe_point', 'cn-shanghai')->where('entry_id', $eid)
            ->get()->keyBy('scheduled_at');
        $this->assertSame('done', $rows['2026-11-29 12:00:00']->status);
        $this->assertFalse(isset($rows['2026-11-29 12:02:00']));
        $this->assertSame(1, DB::table('autoheal_probe_runs')->where('entry_id', $eid)->where('status', 'done')->count());
    }
}

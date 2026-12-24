<?php

namespace Tests\Feature\Autoheal;

use App\Services\Autoheal\JudgementEngine;
use App\Services\Autoheal\ObjectRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AutohealSc03Test extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;
    private ObjectRegistry $registry;
    private JudgementEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-12-06T12:00:00Z');
        $this->travelTo($this->now);
        $this->registry = new ObjectRegistry();
        $this->engine = JudgementEngine::fromConfig();
    }

    /**
     * SC-03 correction (GPT SC review 2026-12-06): a fresh heartbeat
     * alone proves control-plane reachability only. It ends the
     * SUSPECT evidence-insufficient state (to UNKNOWN) and keeps
     * advancing last_evidence_at, but it must NEVER promote the
     * machine to RECOVERING/HEALTHY without data-plane evidence.
     */
    public function test_machine_heartbeat_only_exits_suspect_to_unknown_never_healthy(): void
    {
        $machine = $this->registry->upsertObject('machine', 'machine:hb-only');
        $this->engine->recordObservation($machine, 'panel', 'panel.machine_seen_age', ['seconds' => 9999], $this->now->subMinute());
        $this->assertSame('SUSPECT', $this->engine->evaluate($machine, $this->now->subMinute()));

        $previous = $this->lastEvidence($machine);
        for ($minute = 0; $minute <= 6; $minute++) {
            $at = $this->now->addMinutes($minute);
            $this->travelTo($at);
            $this->engine->recordObservation($machine, 'panel', 'panel.machine_seen_age', ['seconds' => 30], $at);
            $this->assertSame('UNKNOWN', $this->engine->evaluate($machine, $at));
            $latest = $this->lastEvidence($machine);
            $this->assertGreaterThan($previous, $latest);
            $this->assertSame($at->subSeconds(30)->toDateTimeString(), $latest);
            $previous = $latest;
        }
        $meta = json_decode(DB::table('autoheal_objects')->find($machine)->metadata, true);
        $this->assertSame('heartbeat_only_control_plane_unproven', $meta['unknown_reason']);
    }

    public function test_machine_recovers_from_child_inbound_evidence_machine27_shape(): void
    {
        $this->assertMachineRecovery(true);
    }

    /**
     * F-TP-02-15: the $viaChild = false branch of assertMachineRecovery
     * (direct panel.machine_seen_age evidence) was never executed.
     * It cannot reuse the recovery expectations: per the SC-03
     * correction pinned by the first test in this file, heartbeat-only
     * evidence must stay UNKNOWN and never promote to
     * RECOVERING/HEALTHY. Execute the direct branch with those
     * semantics instead.
     */
    public function test_machine_direct_heartbeat_evidence_stays_unknown_never_recovers(): void
    {
        $machine = $this->registry->upsertObject('machine', 'machine:direct');
        $this->engine->recordObservation($machine, 'panel', 'panel.machine_seen_age', ['seconds' => 9999], $this->now->subMinute());
        $this->assertSame('SUSPECT', $this->engine->evaluate($machine, $this->now->subMinute()));

        $previous = $this->lastEvidence($machine);
        for ($minute = 0; $minute <= 6; $minute++) {
            $at = $this->now->addMinutes($minute);
            $this->travelTo($at);
            // Same direct-evidence call the dead else-branch made.
            $this->engine->recordObservation($machine, 'panel', 'panel.machine_seen_age', ['seconds' => 30], $at);
            $this->assertSame('UNKNOWN', $this->engine->evaluate($machine, $at));
            $latest = $this->lastEvidence($machine);
            $this->assertGreaterThan($previous, $latest);
            $this->assertSame($at->subSeconds(30)->toDateTimeString(), $latest);
            $previous = $latest;
        }
    }

    private function assertMachineRecovery(bool $viaChild): void
    {
        $machine = $this->registry->upsertObject('machine', 'machine:27');
        $this->engine->recordObservation($machine, 'panel', 'panel.machine_seen_age', ['seconds' => 9999], $this->now->subMinute());
        $this->assertSame('SUSPECT', $this->engine->evaluate($machine, $this->now->subMinute()));
        $child = $viaChild ? $this->registry->upsertObject('inbound', 'inbound:27', ['parent_object_id' => $machine]) : null;

        $previous = $this->lastEvidence($machine);
        for ($minute = 0; $minute <= 6; $minute++) {
            $at = $this->now->addMinutes($minute);
            $this->travelTo($at);
            if ($viaChild) {
                $this->engine->recordObservation($child, 'agent', 'agent.instance', ['alive' => true], $at);
            } else {
                $this->engine->recordObservation($machine, 'panel', 'panel.machine_seen_age', ['seconds' => 30], $at);
            }
            $this->assertSame($minute < 5 ? 'RECOVERING' : 'HEALTHY', $this->engine->evaluate($machine, $at));
            $latest = $this->lastEvidence($machine);
            $this->assertGreaterThan($previous, $latest);
            $this->assertSame($at->subSeconds($viaChild ? 0 : 30)->toDateTimeString(), $latest);
            $previous = $latest;
        }
    }

    public function test_machine_with_only_stale_evidence_stays_suspect_with_reason(): void
    {
        $machine = $this->registry->upsertObject('machine', 'stale');
        foreach ([$this->now, $this->now->addMinute()] as $at) {
            $this->travelTo($at);
            $this->engine->recordObservation($machine, 'panel', 'panel.machine_seen_age', ['seconds' => 9999], $at);
            $this->assertSame('SUSPECT', $this->engine->evaluate($machine, $at));
            $this->assertSame($at->subSeconds(9999)->toDateTimeString(), $this->lastEvidence($machine));
        }
        $meta = json_decode(DB::table('autoheal_objects')->find($machine)->metadata, true);
        $this->assertSame('heartbeat_stale_no_dataplane', $meta['unknown_reason']);
    }

    public function test_machine_seen_age_never_seen_sentinel_records_no_evidence(): void
    {
        $machine = $this->registry->upsertObject('machine', 'never-seen');
        $this->engine->recordObservation($machine, 'panel', 'panel.machine_seen_age', ['seconds' => 999999], $this->now);
        $this->engine->evaluate($machine, $this->now);
        $this->assertNull($this->lastEvidence($machine));
    }

    private function lastEvidence(int $machine): ?string
    {
        return DB::table('autoheal_health_states')->where('object_id', $machine)->value('last_evidence_at');
    }
}

<?php

namespace Tests\Feature\Autoheal;

use App\Services\Autoheal\JudgementEngine;
use App\Services\Autoheal\ObjectRegistry;
use App\Services\Autoheal\PanelSignals;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class AutohealSc05ReplayTest extends TestCase
{
    use RefreshDatabase;

    private const POINTS = ['cn-shanghai', 'cn-alt', 'overseas-hk'];

    private CarbonImmutable $now;
    private JudgementEngine $engine;
    private ObjectRegistry $registry;
    private int $rounds;

    protected function setUp(): void
    {
        parent::setUp();
        // F-C-01-04: patrol id is deployment-injected in production; fixture here.
        config(['autoheal.patrol_user_id' => 429]);
        $this->now = CarbonImmutable::parse('2026-12-06 12:00:00', 'UTC');
        $this->travelTo($this->now);
        DB::table('v2_user')->insert([
            'id' => (int) config('autoheal.patrol_user_id'), 'email' => 'patrol@example.invalid',
            // DA-13: credential values are generated per run - no
            // deterministic credential-shaped literals in the repo.
            'password' => Hash::make(bin2hex(random_bytes(8))), 'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)), 'banned' => 0, 'expired_at' => 0,
            'created_at' => $this->now->timestamp, 'updated_at' => $this->now->timestamp,
        ]);
        $this->engine = JudgementEngine::fromConfig();
        $this->registry = new ObjectRegistry();
        $this->rounds = (int) config('autoheal.debounce.probe_rounds');
    }

    public function test_replay_22_all_points_fail_with_healthy_history_and_live_backend(): void
    {
        [$entry, $machine] = $this->healthyEntry();
        $at = $this->probeRounds($entry, $this->now->addMinute(), $this->rounds, false, false);
        $this->engine->recordObservation($machine, 'agent', 'agent.instance', ['alive' => true], $at);
        $this->engine->cycle($at);

        $this->assertSame('SUSPECT', $this->state($entry)->health_state);
        $this->assertSame('UNKNOWN', $this->state($entry)->fault_domain);
        $this->assertSame($at->toDateTimeString(), $this->state($entry)->last_failure_at);
        $evaluations = DB::table('autoheal_evaluations')->where('object_id', $entry)
            ->where('rule', 'failure_evidence_unattributed');
        $evaluation = $evaluations->first();
        $this->assertNotNull($evaluation);
        $this->assertSame('HEALTHY', $evaluation->from_state);
        $this->assertEquals([
            'failure_rounds_by_point' => array_fill_keys(self::POINTS, $this->rounds),
            'backend' => 'healthy',
            'overseas_ok' => false,
            'overseas_failure_rounds' => true,
            'ambiguous' => false,
        ], json_decode($evaluation->evidence, true));

        $this->engine->cycle($at);
        $this->assertSame(1, $evaluations->count());
        $this->assertSame(1, DB::table('autoheal_alerts')->where('object_id', $entry)
            ->where('kind', 'evidence_insufficient')->count());
    }

    public function test_replay_23_mainland_failure_with_healthy_backend_remains_path(): void
    {
        [$entry, $machine] = $this->healthyEntry();
        $at = $this->probeRounds($entry, $this->now->addMinute(), $this->rounds, false, true);
        $this->engine->recordObservation($machine, 'agent', 'agent.instance', ['alive' => true], $at);
        $this->engine->cycle($at);

        $this->assertSame('DOWN', $this->state($entry)->health_state);
        $this->assertSame('PATH', $this->state($entry)->fault_domain);
    }

    public function test_replay_23_mainland_failure_without_backend_evidence_is_suspect(): void
    {
        [$entry] = $this->healthyEntry();
        $at = $this->probeRounds($entry, $this->now->addMinute(), $this->rounds, false, true);
        $this->engine->cycle($at);

        $this->assertSame('SUSPECT', $this->state($entry)->health_state);
        $this->assertSame('UNKNOWN', $this->state($entry)->fault_domain);
        $this->assertDatabaseHas('autoheal_evaluations', [
            'object_id' => $entry, 'from_state' => 'HEALTHY', 'to_state' => 'SUSPECT',
            'rule' => 'path_backend_not_proven_healthy',
        ]);
        $this->engine->cycle($at);
        $this->assertSame(1, DB::table('autoheal_alerts')->where('object_id', $entry)
            ->where('kind', 'evidence_insufficient')->count());
    }

    public function test_partial_point_failure_alerts_even_when_other_mainland_point_ok(): void
    {
        [$entry] = $this->healthyEntry();
        for ($round = 1; $round <= $this->rounds; $round++) {
            $at = $this->now->addMinutes($round);
            foreach (self::POINTS as $point) {
                $this->engine->recordObservation($entry, 'probe', 'probe.handshake', [
                    'probe_point' => $point, 'ok' => $point !== 'cn-shanghai',
                ], $at);
            }
        }
        $this->engine->cycle($at);

        $this->assertSame(1, DB::table('autoheal_alerts')->where('object_id', $entry)
            ->where('kind', 'evidence_insufficient')->count());
        $this->assertSame('HEALTHY', $this->state($entry)->health_state, 'one failing mainland point with the other OK must leave the entry HEALTHY (alert only), not merely not-DOWN');
        $this->assertSame($at->toDateTimeString(), $this->state($entry)->last_failure_at);
    }

    public function test_replay_single_failed_round_keeps_healthy_state(): void
    {
        [$entry] = $this->healthyEntry();
        $at = $this->probeRounds($entry, $this->now->addMinute(), 1, false, false);
        $this->engine->cycle($at);

        $this->assertSame('HEALTHY', $this->state($entry)->health_state);
        $this->assertDatabaseMissing('autoheal_evaluations', [
            'object_id' => $entry, 'rule' => 'failure_evidence_unattributed',
        ]);
        $this->assertDatabaseMissing('autoheal_alerts', [
            'object_id' => $entry, 'kind' => 'evidence_insufficient',
        ]);
    }

    public function test_v08_dns_old_new_cache_coexistence_stays_verifying(): void
    {
        $old = '192.0.2.10';
        $new = '192.0.2.20';
        $authoritative = [$new, '192.0.2.30'];
        $recursive = [$old, $new];
        $dns = $this->registry->upsertObject('dns_alias', 'dns_alias:rollover.example', [
            'metadata' => [
                'registered_expectation' => $new,
                'authoritative_measured' => $authoritative,
                'authoritative_confirmed' => true,
                'authoritative_checked_at' => $this->now->toDateTimeString(),
            ],
        ]);
        // DNS collection records recursive evidence before judging divergence.
        $this->engine->recordObservation($dns, 'panel', 'panel.dns_recursive', ['ips' => $recursive], $this->now);
        $signals = new PanelSignals($this->engine);
        $this->assertFalse($signals->dnsDivergence(DB::table('autoheal_objects')->find($dns), $recursive, $this->now));
        $this->assertDatabaseMissing('autoheal_external_events', ['object_id' => $dns]);
        $this->assertSame('UNKNOWN', $this->state($dns)->health_state);

        $metadata = json_decode(DB::table('autoheal_objects')->find($dns)->metadata, true);
        $observation = DB::table('autoheal_observations')->where('object_id', $dns)
            ->where('signal', 'panel.dns_recursive')->value('value');
        $this->assertSame($new, $metadata['registered_expectation']);
        $this->assertSame($authoritative, $metadata['authoritative_measured']);
        $this->assertSame($recursive, json_decode($observation, true)['ips']);
    }

    private function healthyEntry(): array
    {
        $machine = $this->registry->upsertObject('machine', 'machine:replay');
        $entry = $this->registry->upsertObject('entry', 'entry:22', [
            'parent_object_id' => $machine,
            'metadata' => ['kind' => 'direct'],
        ]);
        $this->probeRounds($entry, $this->now->subMinutes($this->rounds - 1), $this->rounds, true, true);
        $this->engine->cycle($this->now);
        $this->assertSame('HEALTHY', $this->state($entry)->health_state);
        return [$entry, $machine];
    }

    private function probeRounds(int $entry, CarbonImmutable $start, int $rounds, bool $mainlandOk, bool $overseasOk): CarbonImmutable
    {
        for ($i = 0; $i < $rounds; $i++) {
            $at = $start->addMinutes($i);
            foreach (self::POINTS as $point) {
                $this->engine->recordObservation($entry, 'probe', 'probe.handshake', [
                    'probe_point' => $point, 'ok' => $point === 'overseas-hk' ? $overseasOk : $mainlandOk,
                ], $at);
            }
        }
        return $start->addMinutes($rounds - 1);
    }

    private function state(int $id): object
    {
        return DB::table('autoheal_health_states')->where('object_id', $id)->first();
    }
}

<?php

namespace Tests\Feature\Autoheal;

use App\Services\Autoheal\JudgementEngine;
use App\Services\Autoheal\ObjectRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * F-P-16-19 regression: dataPlaneStatus must debounce data-plane
 * failure with the same probe_rounds rule the entry path uses.
 * A single failing usable handshake combined with a stale heartbeat
 * (seenDead) must NOT judge a machine DOWN; probe_rounds consecutive
 * failing rounds from one probe point must.
 */
class AutohealP16DebounceTest extends TestCase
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
        // Patrol account fixture (same as AutohealH0Test): the probes
        // authenticate with this panel account; it exists and is valid.
        DB::table('v2_user')->insert([
            'id' => (int) config('autoheal.patrol_user_id'), 'email' => 'patrol@example.invalid',
            'password' => 'x', 'uuid' => '00000000-0000-0000-0000-000000000429',
            'token' => str_repeat('p', 32), 'banned' => 0, 'expired_at' => 0,
            'created_at' => $this->now->timestamp, 'updated_at' => $this->now->timestamp,
        ]);
    }

    private function handshake(int $id, bool $ok, string $point, CarbonImmutable $at): void
    {
        $this->engine->recordObservation($id, 'probe', 'probe.handshake', ['ok' => $ok, 'probe_point' => $point], $at);
    }

    private function seenDeadMachine(string $key): int
    {
        $id = $this->registry->upsertObject('machine', $key);
        $this->engine->recordObservation($id, 'panel', 'panel.machine_seen_age', ['seconds' => 9999], $this->now);
        return $id;
    }

    public function test_single_failing_handshake_with_seen_dead_is_not_down(): void
    {
        $id = $this->seenDeadMachine('machine:p16-single-fail');
        $this->handshake($id, false, 'cn-shanghai', $this->now);
        $this->assertSame('SUSPECT', $this->engine->evaluate($id, $this->now));
    }

    public function test_two_failing_rounds_still_below_probe_rounds_is_not_down(): void
    {
        $id = $this->seenDeadMachine('machine:p16-two-fails');
        $this->handshake($id, false, 'cn-shanghai', $this->now->subMinute());
        $this->handshake($id, false, 'cn-shanghai', $this->now);
        $this->assertSame('SUSPECT', $this->engine->evaluate($id, $this->now));
    }

    public function test_probe_rounds_consecutive_fails_from_one_point_with_seen_dead_is_down(): void
    {
        $id = $this->seenDeadMachine('machine:p16-three-fails');
        $rounds = (int) config('autoheal.debounce.probe_rounds');
        for ($i = $rounds - 1; $i >= 0; $i--) {
            $this->handshake($id, false, 'cn-shanghai', $this->now->subMinutes($i));
        }
        $this->assertSame('DOWN', $this->engine->evaluate($id, $this->now));
        $state = DB::table('autoheal_health_states')->where('object_id', $id)->first();
        $this->assertSame('BACKEND', $state->fault_domain);
    }

    public function test_fails_scattered_across_points_never_reaching_probe_rounds_each_is_not_down(): void
    {
        $id = $this->seenDeadMachine('machine:p16-scattered');
        // Two points, one fail each: no single point sustains probe_rounds.
        $this->handshake($id, false, 'cn-shanghai', $this->now->subMinute());
        $this->handshake($id, false, 'cn-alt', $this->now);
        $this->assertSame('SUSPECT', $this->engine->evaluate($id, $this->now));
    }

    public function test_latest_handshake_ok_with_seen_dead_stays_control_plane_degraded(): void
    {
        $id = $this->seenDeadMachine('machine:p16-latest-ok');
        $this->handshake($id, false, 'cn-shanghai', $this->now->subMinutes(2));
        $this->handshake($id, false, 'cn-shanghai', $this->now->subMinute());
        $this->handshake($id, true, 'cn-shanghai', $this->now);
        $this->assertSame('DEGRADED', $this->engine->evaluate($id, $this->now));
    }
}

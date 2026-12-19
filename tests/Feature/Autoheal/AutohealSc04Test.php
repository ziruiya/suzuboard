<?php

namespace Tests\Feature\Autoheal;

use App\Services\Autoheal\JudgementEngine;
use App\Services\Autoheal\ObjectRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AutohealSc04Test extends TestCase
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
        config(['autoheal.patrol_user_id' => null]);
        $this->registry = new ObjectRegistry();
        $this->engine = JudgementEngine::fromConfig();
    }

    /**
     * SC-04 correction: machine-level APPLIED must not prove a specific
     * relay_rule healthy (it attests the machine's config bundle only).
     * The rule's positive evidence is its own leg's leg_check; the
     * machine-level BROKEN debounce still degrades the rule.
     */
    public function test_relay_rule_uses_parent_rounds_and_debounces_apply_faults(): void
    {
        $parent = $this->registry->upsertObject('machine', 'parent');
        $rule = $this->registry->upsertObject('relay_rule', 'rule', ['parent_object_id' => $parent]);
        $leg = $this->registry->upsertObject('leg', 'rule-leg', ['parent_object_id' => $rule]);
        $this->assertUnknownReason($rule, 'relay_no_rule_level_evidence');

        foreach ([-1, 0] as $minute) {
            $this->observe($parent, 'panel.relay_applied_state', ['state' => 'APPLIED'], $minute);
        }
        // APPLIED alone: still UNKNOWN, never HEALTHY.
        $this->assertSame('UNKNOWN', $this->engine->evaluate($rule, $this->now));

        $this->observe($leg, 'agent.leg_check', ['ok' => true]);
        $this->assertSame('HEALTHY', $this->engine->evaluate($rule, $this->now));

        $this->observe($parent, 'panel.relay_applied_state', ['state' => 'BROKEN'], 1);
        $this->assertSame('HEALTHY', $this->engine->evaluate($rule, $this->now->addMinute()));
        $this->observe($parent, 'panel.relay_applied_state', ['state' => 'BROKEN'], 2);
        $this->assertSame('DEGRADED', $this->engine->evaluate($rule, $this->now->addMinutes(2)));
        $this->assertDatabaseHas('autoheal_health_states', ['object_id' => $rule, 'fault_domain' => 'BACKEND']);
        $this->assertDatabaseHas('autoheal_evaluations', ['object_id' => $rule, 'rule' => 'relay_apply_broken_rounds']);
    }

    public function test_relay_conflict_requires_three_distinct_rounds(): void
    {
        $parent = $this->registry->upsertObject('machine', 'conflict-parent');
        $rule = $this->registry->upsertObject('relay_rule', 'conflict-rule', ['parent_object_id' => $parent]);
        foreach ([-2, -1] as $minute) {
            $this->observe($parent, 'panel.relay_applied_state', ['state' => 'CONFLICT'], $minute);
        }
        $this->assertSame('UNKNOWN', $this->engine->evaluate($rule, $this->now));
        $this->observe($parent, 'panel.relay_applied_state', ['state' => 'CONFLICT']);
        $this->assertSame('DEGRADED', $this->engine->evaluate($rule, $this->now));
        $this->assertDatabaseHas('autoheal_evaluations', ['object_id' => $rule, 'rule' => 'relay_config_conflict_rounds']);
    }

    public function test_leg_health_and_recovery_use_successful_leg_checks(): void
    {
        $leg = $this->registry->upsertObject('leg', 'checked-leg');
        $this->assertUnknownReason($leg, 'leg_check_not_reported');
        $this->observe($leg, 'agent.leg_check', ['ok' => true], -1);
        $this->assertSame('HEALTHY', $this->engine->evaluate($leg, $this->now->subMinute()));
        $this->observe($leg, 'agent.leg_check', ['ok' => false, 'consecutive_fails' => 3]);
        $this->assertSame('DOWN', $this->engine->evaluate($leg, $this->now));
        for ($minute = 1; $minute <= 6; $minute++) {
            $this->observe($leg, 'agent.leg_check', ['ok' => true, 'consecutive_fails' => 0], $minute);
            $this->assertSame($minute < 6 ? 'RECOVERING' : 'HEALTHY',
                $this->engine->evaluate($leg, $this->now->addMinutes($minute)));
        }
    }

    public function test_dns_alias_judges_matching_answers_and_explains_missing_or_divergent_answers(): void
    {
        $expected = '192.0.2.10';
        $alias = $this->registry->upsertObject('dns_alias', 'alias', ['metadata' => ['registered_expectation' => $expected]]);
        $this->assertUnknownReason($alias, 'dns_recursive_not_collected');
        $this->observe($alias, 'panel.dns_recursive', ['ips' => []], -1);
        $this->assertUnknownReason($alias, 'dns_no_recursive_answer');
        $this->observe($alias, 'panel.dns_recursive', ['ips' => [$expected]]);
        $this->assertSame('HEALTHY', $this->engine->evaluate($alias, $this->now));

        $diverged = $this->registry->upsertObject('dns_alias', 'diverged', ['metadata' => [
            'registered_expectation' => $expected, 'authoritative_confirmed' => true,
            'authoritative_measured' => ['192.0.2.20'], 'authoritative_checked_at' => $this->now->toDateTimeString(),
        ]]);
        $this->observe($diverged, 'panel.dns_recursive', ['ips' => [$expected]]);
        $this->assertUnknownReason($diverged, 'dns_authoritative_recursive_divergence');
    }

    public function test_external_resource_uses_any_success_in_each_sampling_round(): void
    {
        $panel = $this->registry->upsertObject('external_resource', 'panel:self');
        $this->observe($panel, 'panel.subscription_reach', ['ok' => false]);
        $this->observe($panel, 'panel.subscription_reach', ['ok' => true]);
        $this->assertSame('HEALTHY', $this->engine->evaluate($panel, $this->now));

        $provider = $this->registry->upsertObject('external_resource', 'provider');
        $entry = $this->registry->upsertObject('entry', 'entry');
        $this->registry->addEdge($entry, $provider, 'depends_on_external');
        $this->assertUnknownReason($provider, 'no_probe_evidence_from_dependent_entries');
        $this->observe($entry, 'probe.handshake', ['ok' => false, 'probe_point' => 'cn-alt']);
        $this->observe($entry, 'probe.handshake', ['ok' => true, 'probe_point' => 'cn-shanghai']);
        $this->assertSame('HEALTHY', $this->engine->evaluate($provider, $this->now));
    }

    /**
     * SC-04 correction: subscription_reach is attributed per domain -
     * one domain's success must not prove another domain reachable.
     */
    public function test_external_resource_subscription_reach_is_attributed_per_domain(): void
    {
        $panel = $this->registry->upsertObject('external_resource', 'panel:domains');
        $this->observe($panel, 'panel.subscription_reach', ['domain' => 'a.example', 'ok' => true]);
        $this->observe($panel, 'panel.subscription_reach', ['domain' => 'b.example', 'ok' => false]);
        $this->assertSame('UNKNOWN', $this->engine->evaluate($panel, $this->now));

        $both = $this->registry->upsertObject('external_resource', 'panel:domains-ok');
        $this->observe($both, 'panel.subscription_reach', ['domain' => 'a.example', 'ok' => true]);
        $this->observe($both, 'panel.subscription_reach', ['domain' => 'b.example', 'ok' => true]);
        $this->assertSame('HEALTHY', $this->engine->evaluate($both, $this->now));
    }

    public function test_cycle_evaluates_all_sixteen_resource_objects(): void
    {
        $ids = [];
        for ($index = 0; $index < 4; $index++) {
            $parent = $this->registry->upsertObject('machine', 'parent:' . $index);
            $rule = $this->registry->upsertObject('relay_rule', 'rule:' . $index, ['parent_object_id' => $parent]);
            $leg = $this->registry->upsertObject('leg', 'leg:' . $index, ['parent_object_id' => $rule]);
            $dns = $this->registry->upsertObject('dns_alias', 'dns:' . $index, ['metadata' => ['registered_expectation' => '192.0.2.10']]);
            $external = $this->registry->upsertObject('external_resource', 'external:' . $index);
            $ids = array_merge($ids, [$rule, $leg, $dns, $external]);

            $this->observe($parent, 'panel.relay_applied_state', ['state' => 'APPLIED']);
            $this->observe($parent, 'panel.config_drift', ['drift' => false]);
            $this->observe($leg, 'agent.leg_check', ['ok' => true]);
            $this->observe($dns, 'panel.dns_recursive', ['ips' => ['192.0.2.10']]);
            $this->observe($external, 'panel.subscription_reach', ['ok' => true]);
        }
        $this->engine->cycle($this->now);
        $this->assertSame(0, DB::table('autoheal_health_states')->whereIn('object_id', $ids)->where('health_state', 'UNKNOWN')->count());
        $this->assertSame(16, DB::table('autoheal_health_states')->whereIn('object_id', $ids)->where('health_state', 'HEALTHY')->count());
    }

    private function observe(int $id, string $signal, array $value, int $minute = 0): void
    {
        $at = $this->now->addMinutes($minute);
        $this->travelTo($at);
        $this->engine->recordObservation($id, explode('.', $signal, 2)[0], $signal, $value, $at);
    }

    private function assertUnknownReason(int $id, string $reason): void
    {
        $this->assertSame('UNKNOWN', $this->engine->evaluate($id, $this->now));
        $meta = json_decode(DB::table('autoheal_objects')->find($id)->metadata, true);
        $this->assertSame($reason, $meta['unknown_reason']);
    }
}

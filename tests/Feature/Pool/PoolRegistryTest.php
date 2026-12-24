<?php

namespace Tests\Feature\Pool;

use App\Models\PoolCircuitBreaker;
use App\Models\PoolCohort;
use App\Models\PoolLabel;
use App\Models\PoolLabelEvent;
use App\Models\PoolMintBatch;
use App\Models\PoolParentDomain;
use App\Models\PoolWorkOrder;
use App\Services\Pool\CircuitBreakerService;
use App\Services\Pool\CohortAssignmentService;
use App\Services\Pool\InvalidPoolTransitionException;
use App\Services\Pool\LabelGenerator;
use App\Services\Pool\LabelStateMachine;
use App\Services\Pool\NullDnsProvisioner;
use App\Services\Pool\PoolIssuanceGuard;
use App\Services\Pool\ReplenishmentService;
use App\Services\Pool\RetirementService;
use App\Services\Pool\Sentinel\SentinelSignal;
use App\Services\Pool\SentinelSignalIngestor;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * S2 pool-registry behaviour tests. All data is fictional (fictional
 * parent domains, fictional user ids); nothing touches production.
 */
class PoolRegistryTest extends TestCase
{
    use RefreshDatabase;

    private LabelStateMachine $sm;
    private CircuitBreakerService $breakers;
    private CohortAssignmentService $cohorts;
    private RetirementService $retirement;
    private SentinelSignalIngestor $ingestor;
    private ReplenishmentService $replenish;
    private PoolIssuanceGuard $guard;

    /** @var list<PoolParentDomain> */
    private array $domains = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->sm = new LabelStateMachine();
        $this->breakers = new CircuitBreakerService();
        $this->cohorts = new CohortAssignmentService($this->sm);
        $this->retirement = new RetirementService($this->sm, $this->breakers, $this->cohorts);
        $this->ingestor = new SentinelSignalIngestor($this->retirement);
        $this->replenish = new ReplenishmentService(new LabelGenerator(), new NullDnsProvisioner());
        $this->guard = new PoolIssuanceGuard();

        // Fictional phase-1 shape: 3 in-use + 1 hot spare used here,
        // spread over 2 TLDs / 2 registrars / 2 DNS providers.
        $specs = [
            ['alpha-example.com', 'com', 'RegistrarA', 'DnsHostA', PoolParentDomain::ROLE_IN_USE],
            ['bravo-example.net', 'net', 'RegistrarB', 'DnsHostB', PoolParentDomain::ROLE_IN_USE],
            ['charlie-example.com', 'com', 'RegistrarB', 'DnsHostA', PoolParentDomain::ROLE_IN_USE],
            ['delta-example.net', 'net', 'RegistrarA', 'DnsHostB', PoolParentDomain::ROLE_HOT_SPARE],
        ];
        foreach ($specs as [$domain, $tld, $registrar, $dns, $role]) {
            $this->domains[] = PoolParentDomain::create([
                'domain' => $domain,
                'tld' => $tld,
                'registrar' => $registrar,
                'dns_provider' => $dns,
                'role' => $role,
                'enabled' => true,
                'cert_fingerprint' => 'SHA256:fake-' . $domain,
                'key_ref' => 'keystore://' . $domain,
            ]);
        }
    }

    private function mintStock(int $perDomain = 18): void
    {
        foreach ($this->domains as $domain) {
            $result = $this->replenish->evaluateDomain($domain, CarbonImmutable::parse('2026-12-19 10:00:00'));
            $this->assertSame(ReplenishmentService::RESULT_MINTED, $result);
            $this->assertSame($perDomain, $domain->reserveLabels()->count());
        }
    }

    private function makeLabel(PoolParentDomain $domain, string $state = PoolLabel::STATE_RESERVE, ?CarbonImmutable $at = null): PoolLabel
    {
        $at ??= CarbonImmutable::parse('2026-12-19 10:00:00');
        $value = (new LabelGenerator())->generate();
        $label = PoolLabel::create([
            'label' => $value,
            'parent_domain_id' => $domain->id,
            'fqdn' => $value . '.' . $domain->domain,
            'state' => PoolLabel::STATE_RESERVE,
            'minted_at' => $at,
        ]);
        if ($state !== PoolLabel::STATE_RESERVE) {
            $this->sm->transition($label, $state, PoolLabelEvent::ACTOR_SYSTEM, null, [], $at);
        }
        return $label->refresh();
    }

    public function test_replenishment_mints_to_target_and_throttles_concurrent_batch(): void
    {
        $domain = $this->domains[0];
        $this->assertSame(ReplenishmentService::RESULT_MINTED, $this->replenish->evaluateDomain($domain));
        $this->assertSame(18, $domain->reserveLabels()->count());
        // Stock healthy now: no further minting.
        $this->assertSame(ReplenishmentService::RESULT_NOT_TRIGGERED, $this->replenish->evaluateDomain($domain));

        // Drain below the <6 trigger and park a RUNNING batch: the
        // per-domain single-batch throttle must skip.
        $domain->reserveLabels()->limit(13)->delete();
        $this->assertSame(5, $domain->reserveLabels()->count());
        PoolMintBatch::create([
            'parent_domain_id' => $domain->id,
            'requested_count' => 13,
            'minted_count' => 0,
            'status' => PoolMintBatch::STATUS_RUNNING,
            'started_at' => CarbonImmutable::now(),
        ]);
        $this->assertSame(ReplenishmentService::RESULT_SKIPPED_CONCURRENT, $this->replenish->evaluateDomain($domain));
        $this->assertSame(5, $domain->reserveLabels()->count());
    }

    public function test_hot_spare_low_stock_raises_domain_purchase_work_order(): void
    {
        $hot = $this->domains[3];
        $this->makeLabel($hot); // exactly 1 label of stock
        $this->replenish->evaluateDomain($hot);
        $this->assertSame(1, PoolWorkOrder::query()
            ->where('type', PoolWorkOrder::TYPE_DOMAIN_PURCHASE)
            ->where('parent_domain_id', $hot->id)
            ->where('status', PoolWorkOrder::STATUS_OPEN)
            ->count());
        // Idempotent: a second evaluation must not duplicate the order.
        $this->replenish->evaluateDomain($hot);
        $this->assertSame(1, PoolWorkOrder::query()->where('type', PoolWorkOrder::TYPE_DOMAIN_PURCHASE)->count());
    }

    public function test_cohort_gets_three_labels_on_three_distinct_domains(): void
    {
        $this->mintStock();
        $cohort = $this->cohorts->createCohort(range(1001, 1014), CarbonImmutable::parse('2026-12-19 11:00:00'));

        $labels = $cohort->activeLabels()->get();
        $this->assertCount(3, $labels);
        $this->assertSame(3, $labels->pluck('parent_domain_id')->unique()->count());
        $this->assertSame(
            [PoolLabel::SLOT_BACKUP1, PoolLabel::SLOT_BACKUP2, PoolLabel::SLOT_PRIMARY],
            $labels->pluck('slot_role')->sort()->values()->all()
        );
        foreach ($labels as $label) {
            $this->assertTrue($this->guard->isIssuable($label->fqdn, $cohort->id));
            $this->assertNotNull($label->rotation_due_at);
        }
        $this->assertSame($labels->firstWhere('slot_role', PoolLabel::SLOT_PRIMARY)->fqdn, $this->guard->primaryNameForCohort($cohort));
    }

    public function test_cohort_size_bounds_enforced(): void
    {
        $this->mintStock();
        // F-TP-15-29: rejection must leave no side effects — no cohort
        // row persisted, no labels claimed.
        try {
            $this->cohorts->createCohort(range(2001, 2011)); // 11 users < 12
            $this->fail('undersized cohort must be rejected');
        } catch (InvalidPoolTransitionException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        $this->assertSame(0, PoolCohort::count(), 'rejected cohort must not persist a cohort row');
        $this->assertSame(0, PoolLabel::query()->whereNotNull('cohort_id')->count(), 'rejected cohort must not claim labels');
    }

    public function test_domain_user_share_cap_binds_at_fleet_scale(): void
    {
        // 30 reserve labels per domain, minted directly (replenishment
        // target is 18; this test needs deeper stock for 8 cohorts).
        foreach ($this->domains as $domain) {
            for ($i = 0; $i < 30; $i++) {
                $this->makeLabel($domain);
            }
        }
        // 8 cohorts x 13 users = 104 users; no domain may exceed 40%.
        for ($c = 0; $c < 8; $c++) {
            $this->cohorts->createCohort(range(3000 + $c * 100, 3000 + $c * 100 + 12));
        }
        // F-TP-15-27: every seeded domain is checked, including the
        // 4th (HOT_SPARE) domain - slicing off the tail would let an
        // over-cap assignment hide on the unchecked domain.
        foreach ($this->domains as $domain) {
            $this->assertLessThanOrEqual(0.40 + 1e-9, $this->cohorts->domainUserShare($domain->id),
                "domain {$domain->domain} exceeds the 40% user-share cap");
        }
    }

    public function test_two_consecutive_confirmed_rounds_quarantine_and_backfill(): void
    {
        $this->mintStock();
        $cohort = $this->cohorts->createCohort(range(4001, 4013), CarbonImmutable::parse('2026-12-19 11:00:00'));
        $primary = $cohort->activeLabels()->where('slot_role', PoolLabel::SLOT_PRIMARY)->first();
        // Domains this cohort already uses (PRIMARY + both BACKUPs),
        // captured before retirement (F-TP-15-28).
        $usedDomainIds = $cohort->activeLabels()->pluck('parent_domain_id')->all();
        $this->assertCount(3, array_unique($usedDomainIds));
        $t0 = CarbonImmutable::parse('2026-12-20 00:00:00');

        $r1 = $this->ingestor->ingest(new SentinelSignal($primary->fqdn, SentinelSignal::VERDICT_CONFIRMED, 'round-1', $t0));
        $this->assertSame(SentinelSignalIngestor::RESULT_RECORDED, $r1);
        $this->assertSame(PoolLabel::STATE_ACTIVE, $primary->refresh()->state);

        // Duplicate re-send of the same round must not count twice.
        $dup = $this->ingestor->ingest(new SentinelSignal($primary->fqdn, SentinelSignal::VERDICT_CONFIRMED, 'round-1', $t0));
        $this->assertSame(SentinelSignalIngestor::RESULT_DUPLICATE, $dup);
        $this->assertSame(PoolLabel::STATE_ACTIVE, $primary->refresh()->state);

        $r2 = $this->ingestor->ingest(new SentinelSignal($primary->fqdn, SentinelSignal::VERDICT_CONFIRMED, 'round-2', $t0->addMinutes(10)));
        $this->assertSame(SentinelSignalIngestor::RESULT_CONFIRMED_RETIREMENT, $r2);
        $primary->refresh();
        $this->assertSame(PoolLabel::STATE_QUARANTINED, $primary->state);
        $this->assertSame(PoolLabel::REASON_SENTINEL_CONFIRMED, $primary->quarantine_reason);
        // Issuance block is the flip itself: no longer issuable.
        $this->assertFalse($this->guard->isIssuable($primary->fqdn, $cohort->id));
        // Cohort slot backfilled on a domain the cohort did not use.
        $replacement = $cohort->activeLabels()->where('slot_role', PoolLabel::SLOT_PRIMARY)->first();
        $this->assertNotNull($replacement);
        $this->assertNotSame($primary->id, $replacement->id);
        $this->assertNotSame($primary->parent_domain_id, $replacement->parent_domain_id);
        // F-TP-15-28: the replacement must sit on a domain the cohort
        // did not use at all - reusing a BACKUP domain would break the
        // three-distinct-domains invariant while still differing from
        // the retired PRIMARY's domain.
        $this->assertNotContains($replacement->parent_domain_id, $usedDomainIds,
            'replacement must be on a domain the cohort did not use');
        $this->assertCount(3, $cohort->activeLabels()->get());
        $this->assertCount(3, $cohort->activeLabels()->pluck('parent_domain_id')->unique(),
            'cohort active labels must span three distinct domains');
    }

    public function test_healthy_round_breaks_confirmation_streak(): void
    {
        $label = $this->makeLabel($this->domains[0], PoolLabel::STATE_ACTIVE);
        $t0 = CarbonImmutable::parse('2026-12-20 00:00:00');
        $this->ingestor->ingest(new SentinelSignal($label->fqdn, SentinelSignal::VERDICT_CONFIRMED, 'r1', $t0));
        $this->ingestor->ingest(new SentinelSignal($label->fqdn, SentinelSignal::VERDICT_HEALTHY, 'r2', $t0->addMinutes(10)));
        $this->ingestor->ingest(new SentinelSignal($label->fqdn, SentinelSignal::VERDICT_CONFIRMED, 'r3', $t0->addMinutes(20)));
        $this->assertSame(PoolLabel::STATE_ACTIVE, $label->refresh()->state);
    }

    public function test_breaker_b1_freezes_after_three_domain_retirements_in_24h(): void
    {
        $domain = $this->domains[0];
        $t0 = CarbonImmutable::parse('2026-12-20 00:00:00');
        for ($i = 0; $i < 3; $i++) {
            $label = $this->makeLabel($domain, PoolLabel::STATE_ACTIVE, $t0);
            $result = $this->retirement->confirmRetirement($label, $t0->addMinutes($i * 30));
            $this->assertSame(RetirementService::RESULT_QUARANTINED, $result);
        }
        $this->assertTrue($this->breakers->isFrozen($domain->id, $t0->addHours(2)));

        $fourth = $this->makeLabel($domain, PoolLabel::STATE_ACTIVE, $t0);
        $result = $this->retirement->confirmRetirement($fourth, $t0->addHours(2));
        $this->assertSame(RetirementService::RESULT_DEFERRED_FROZEN, $result);
        $this->assertSame(PoolLabel::STATE_ACTIVE, $fourth->refresh()->state);
        $this->assertSame(1, PoolWorkOrder::query()
            ->where('type', PoolWorkOrder::TYPE_MANUAL_RETIREMENT_REVIEW)
            ->where('label_id', $fourth->id)
            ->count());

        // Manual release unfreezes.
        $breaker = PoolCircuitBreaker::query()->whereNull('released_at')->first();
        $this->breakers->release($breaker, 9001, $t0->addHours(3));
        $this->assertFalse($this->breakers->isFrozen($domain->id, $t0->addHours(3)));
    }

    public function test_breaker_b3_two_anomalous_names_in_ten_minutes_defers(): void
    {
        $domain = $this->domains[1];
        $t0 = CarbonImmutable::parse('2026-12-20 00:00:00');
        $a = $this->makeLabel($domain, PoolLabel::STATE_ACTIVE, $t0);
        $b = $this->makeLabel($domain, PoolLabel::STATE_ACTIVE, $t0);

        $this->ingestor->ingest(new SentinelSignal($a->fqdn, SentinelSignal::VERDICT_ANOMALOUS, 'r1', $t0));
        $this->ingestor->ingest(new SentinelSignal($b->fqdn, SentinelSignal::VERDICT_CONFIRMED, 'r1', $t0->addMinutes(1)));
        $result = $this->ingestor->ingest(new SentinelSignal($b->fqdn, SentinelSignal::VERDICT_CONFIRMED, 'r2', $t0->addMinutes(2)));

        $this->assertSame(SentinelSignalIngestor::RESULT_CONFIRMED_DEFERRED, $result);
        $this->assertSame(PoolLabel::STATE_ACTIVE, $b->refresh()->state);
        $this->assertTrue($this->breakers->isFrozen($domain->id, $t0->addMinutes(3)));
    }

    public function test_breaker_b2_cross_domain_dead_ratio_trips_globally(): void
    {
        $t0 = CarbonImmutable::parse('2026-12-20 00:00:00');
        // Fleet of 3 in-service names across 2 domains.
        $a = $this->makeLabel($this->domains[0], PoolLabel::STATE_ACTIVE, $t0);
        $b = $this->makeLabel($this->domains[1], PoolLabel::STATE_ACTIVE, $t0);
        $this->makeLabel($this->domains[0], PoolLabel::STATE_ACTIVE, $t0);

        $r1 = $this->retirement->confirmRetirement($a, $t0);
        $this->assertSame(RetirementService::RESULT_QUARANTINED, $r1);

        // Second death within 1h on a second domain: 2/3 dead > 30%.
        $r2 = $this->retirement->confirmRetirement($b, $t0->addMinutes(20));
        $this->assertSame(RetirementService::RESULT_DEFERRED_FROZEN, $r2);
        $this->assertSame(PoolLabel::STATE_ACTIVE, $b->refresh()->state);
        $this->assertTrue($this->breakers->isFrozen($this->domains[1]->id, $t0->addMinutes(21)));
        $breaker = PoolCircuitBreaker::query()->whereNull('released_at')->first();
        $this->assertSame(PoolCircuitBreaker::REASON_CROSS_DOMAIN_DEAD_RATIO, $breaker->reason);
        $this->assertSame(PoolCircuitBreaker::SCOPE_GLOBAL, $breaker->scope_type);
    }

    public function test_quarantine_review_timing_and_revive_demotes_to_reserve(): void
    {
        $label = $this->makeLabel($this->domains[2], PoolLabel::STATE_ACTIVE);
        $t0 = CarbonImmutable::parse('2026-12-20 00:00:00');
        $this->retirement->confirmRetirement($label, $t0);
        $this->assertSame(PoolLabel::STATE_QUARANTINED, $label->refresh()->state);

        // Too early: review before 72h is refused.
        try {
            $this->retirement->reviewQuarantine($label, 'REVIVE', 9001, $t0->addHours(71));
            $this->fail('expected InvalidPoolTransitionException for early review');
        } catch (InvalidPoolTransitionException $e) {
            $this->assertStringContainsString('72h', $e->getMessage());
        }

        $revived = $this->retirement->reviewQuarantine($label, 'REVIVE', 9001, $t0->addHours(73));
        $this->assertSame(PoolLabel::STATE_RESERVE, $revived->state);
        $this->assertNull($revived->cohort_id);

        // RETIRE path is terminal.
        $label2 = $this->makeLabel($this->domains[2], PoolLabel::STATE_ACTIVE, $t0);
        $this->retirement->confirmRetirement($label2, $t0);
        $retired = $this->retirement->reviewQuarantine($label2, 'RETIRE', 9001, $t0->addHours(80));
        $this->assertSame(PoolLabel::STATE_RETIRED, $retired->state);
        $this->expectException(InvalidPoolTransitionException::class);
        $this->sm->transition($retired, PoolLabel::STATE_RESERVE, PoolLabelEvent::ACTOR_ADMIN, 9001);
    }

    public function test_rotation_respects_minimum_service_and_shifts_slots(): void
    {
        $this->mintStock();
        $t0 = CarbonImmutable::parse('2026-12-19 11:00:00');
        $cohort = $this->cohorts->createCohort(range(5001, 5012), $t0);
        $primary = $cohort->activeLabels()->where('slot_role', PoolLabel::SLOT_PRIMARY)->first();

        // Before 72h minimum service: refused.
        try {
            $this->cohorts->rotatePrimary($cohort, $t0->addHours(71));
            $this->fail('expected refusal before 72h minimum service');
        } catch (InvalidPoolTransitionException $e) {
            $this->assertStringContainsString('72h', $e->getMessage());
        }

        $this->cohorts->rotatePrimary($cohort, $t0->addHours(73));
        $this->assertSame(PoolLabel::STATE_QUARANTINED, $primary->refresh()->state);
        $this->assertSame(PoolLabel::REASON_ROTATED_OUT, $primary->quarantine_reason);
        $labels = $cohort->activeLabels()->get();
        $this->assertCount(3, $labels);
        $this->assertSame(3, $labels->pluck('parent_domain_id')->unique()->count());
    }

    public function test_unknown_fqdn_signal_is_ignored(): void
    {
        $result = $this->ingestor->ingest(new SentinelSignal(
            'notapoolname.alpha-example.com',
            SentinelSignal::VERDICT_CONFIRMED,
            'r1',
            CarbonImmutable::now()
        ));
        $this->assertSame(SentinelSignalIngestor::RESULT_UNKNOWN_LABEL, $result);
        // F-TP-15-30: unknown input must leave no persisted trace —
        // no signal row, no label event.
        $this->assertSame(0, \App\Models\PoolSentinelSignal::count(), 'unknown fqdn must not persist a signal row');
        $this->assertSame(0, PoolLabelEvent::count(), 'unknown fqdn must not produce label events');
    }

    public function test_pool_status_reports_reserve_target_and_diversity(): void
    {
        $this->mintStock();
        $status = $this->replenish->status();
        // F-TP-15-31: expectations derived from the seeded fixture and
        // the named production constant, not magic numbers copied from
        // the implementation's arithmetic.
        $expectedReserve = PoolLabel::query()->where('state', PoolLabel::STATE_RESERVE)->count();
        $this->assertSame(72, $expectedReserve); // fixture sanity: 4 domains x 18
        $this->assertSame($expectedReserve, $status['pool_reserve']);
        $this->assertSame(\App\Services\Pool\PoolParams::POOL_RESERVE_TARGET, $status['pool_reserve_target']);
        $this->assertSame($expectedReserve >= \App\Services\Pool\PoolParams::POOL_RESERVE_TARGET, $status['pool_reserve_ok']);
        // Diversity is checked field by field against the seeded
        // domains (2 TLDs / 2 registrars / 2 DNS providers), and 'ok'
        // must agree with the PoolParams minimums applied to them.
        $this->assertSame(2, $status['diversity']['tlds']);
        $this->assertSame(2, $status['diversity']['registrars']);
        $this->assertSame(2, $status['diversity']['dns_providers']);
        $expectedOk = $status['diversity']['tlds'] >= \App\Services\Pool\PoolParams::DOMAIN_MIN_TLDS
            && $status['diversity']['registrars'] >= \App\Services\Pool\PoolParams::DOMAIN_MIN_REGISTRARS
            && $status['diversity']['dns_providers'] >= \App\Services\Pool\PoolParams::DOMAIN_MIN_DNS_PROVIDERS;
        $this->assertSame($expectedOk, $status['diversity']['ok']);
        $this->assertTrue($status['diversity']['ok']);
    }
}

<?php

namespace Tests\Feature\Pool;

use App\Models\PoolCircuitBreaker;
use App\Models\PoolLabel;
use App\Models\PoolLabelEvent;
use App\Models\PoolMintBatch;
use App\Models\PoolParentDomain;
use App\Models\PoolWorkOrder;
use App\Services\Pool\CircuitBreakerService;
use App\Services\Pool\CohortAssignmentService;
use App\Services\Pool\DnsProvisioner;
use App\Services\Pool\InvalidPoolTransitionException;
use App\Services\Pool\LabelGenerator;
use App\Services\Pool\LabelStateMachine;
use App\Services\Pool\NullDnsProvisioner;
use App\Services\Pool\ReplenishmentService;
use App\Services\Pool\RetirementService;
use App\Services\Pool\Sentinel\SentinelSignal;
use App\Services\Pool\SentinelSignalIngestor;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Chief-review rework tests (2026-12-19): F-1 40% cap on rotation /
 * PRIMARY backfill, F-2 enabled filter, F-3 retirement transaction +
 * backfill-shortage surfacing, F-4 B2 judged-dead accounting, and the
 * production-wiring filings (ANOMALOUS chain break, SLA flip
 * timestamps, fail-closed DNS binding, status() primary shares,
 * forceMint gates, duplicate cohort members). All data fictional.
 */
class PoolChiefReworkTest extends TestCase
{
    use RefreshDatabase;

    private LabelStateMachine $sm;
    private CircuitBreakerService $breakers;
    private CohortAssignmentService $cohorts;
    private RetirementService $retirement;
    private SentinelSignalIngestor $ingestor;
    private ReplenishmentService $replenish;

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

    private function mintStock(int $perDomain = 18): void
    {
        foreach ($this->domains as $domain) {
            $this->assertSame(
                ReplenishmentService::RESULT_MINTED,
                $this->replenish->evaluateDomain($domain, CarbonImmutable::parse('2026-12-19 10:00:00'))
            );
            $this->assertSame($perDomain, $domain->reserveLabels()->count());
        }
    }

    private function deepStock(int $perDomain = 30): void
    {
        foreach ($this->domains as $domain) {
            for ($i = 0; $i < $perDomain; $i++) {
                $this->makeLabel($domain);
            }
        }
    }

    private function assertAllDomainsWithinCap(): void
    {
        foreach ($this->domains as $domain) {
            $this->assertLessThanOrEqual(
                0.40 + 1e-9,
                $this->independentDomainUserShare($domain->id),
                "domain {$domain->domain} exceeds the 40% user-share cap"
            );
        }
    }

    /**
     * Independent oracle for the 40% cap (F-TP-15-17): recomputes the
     * per-domain user share directly from the raw pool_labels /
     * pool_cohort_members rows instead of calling the service under
     * test (CohortAssignmentService::domainUserShare), so a systematic
     * error in that calculation cannot make assignment and assertion
     * wrong in the same way. Definition, restated independently: of all
     * current cohort members, the fraction whose cohort's ACTIVE
     * PRIMARY label sits on this domain.
     */
    private function independentDomainUserShare(int $domainId): float
    {
        $total = DB::table('pool_cohort_members')->whereNull('left_at')->count();
        if ($total === 0) {
            return 0.0;
        }
        $primaryCohortIds = DB::table('pool_labels')
            ->where('state', PoolLabel::STATE_ACTIVE)
            ->where('slot_role', PoolLabel::SLOT_PRIMARY)
            ->where('parent_domain_id', $domainId)
            ->pluck('cohort_id');
        $carried = DB::table('pool_cohort_members')
            ->whereNull('left_at')
            ->whereIn('cohort_id', $primaryCohortIds)
            ->count();
        return $carried / $total;
    }

    // ---- F-1: cap accounting on rotation and PRIMARY backfill ----

    public function test_rotation_and_retirement_backfill_keep_primary_share_within_cap_at_fleet_scale(): void
    {
        $this->deepStock();
        $t0 = CarbonImmutable::parse('2026-12-19 11:00:00');
        $cohorts = [];
        for ($c = 0; $c < 8; $c++) {
            $cohorts[] = $this->cohorts->createCohort(range(3000 + $c * 100, 3000 + $c * 100 + 12), $t0);
        }
        $this->assertAllDomainsWithinCap();

        // Rotations: promotion to PRIMARY must respect the cap.
        foreach (array_slice($cohorts, 0, 3) as $cohort) {
            $this->cohorts->rotatePrimary($cohort, $t0->addHours(73));
            $this->assertCount(3, $cohort->activeLabels()->get());
            $this->assertAllDomainsWithinCap();
        }

        // Confirmed retirements of primaries: PRIMARY backfill must
        // respect the cap too.
        foreach (array_slice($cohorts, 3, 2) as $i => $cohort) {
            $primary = $cohort->activeLabels()->where('slot_role', PoolLabel::SLOT_PRIMARY)->first();
            // Spaced > 24h apart so the rotations above age out of the
            // B1 window and each retirement is evaluated on its own.
            $result = $this->retirement->confirmRetirement($primary, $t0->addHours(80 + $i * 25));
            $this->assertSame(RetirementService::RESULT_QUARANTINED, $result);
            $this->assertCount(3, $cohort->activeLabels()->get());
            $this->assertAllDomainsWithinCap();
        }
    }

    // ---- F-2: disabled domains are never assigned ----

    public function test_disabled_domain_reserve_is_never_assigned_or_backfilled(): void
    {
        $cold = PoolParentDomain::create([
            'domain' => 'cold-example.org',
            'tld' => 'org',
            'registrar' => 'RegistrarC',
            'dns_provider' => 'DnsHostC',
            'role' => PoolParentDomain::ROLE_COLD_SPARE,
            'enabled' => false,
            'cert_fingerprint' => 'SHA256:fake-cold-example.org',
            'key_ref' => 'keystore://cold-example.org',
        ]);
        // Disabled stock is the OLDEST stock: an unfiltered
        // first-by-minted_at pick would grab it first.
        for ($i = 0; $i < 10; $i++) {
            $this->makeLabel($cold, PoolLabel::STATE_RESERVE, CarbonImmutable::parse('2026-12-19 09:00:00'));
        }
        $this->mintStock();

        $cohort = $this->cohorts->createCohort(range(6001, 6013), CarbonImmutable::parse('2026-12-19 11:00:00'));
        foreach ($cohort->activeLabels()->get() as $label) {
            $this->assertNotSame($cold->id, $label->parent_domain_id, 'disabled domain label was assigned to a cohort');
        }

        // Backfill with eligible enabled stock drained: the disabled
        // domain's stock must not be used; the slot stays empty (null).
        PoolLabel::query()->where('state', PoolLabel::STATE_RESERVE)
            ->where('parent_domain_id', '!=', $cold->id)->delete();
        $this->assertNull($this->cohorts->backfillSlot($cohort, PoolLabel::SLOT_BACKUP2));
        $this->assertSame(10, $cold->reserveLabels()->count(), 'disabled domain stock must remain untouched reserve');
    }

    // ---- F-3: transaction + backfill shortage surfacing ----

    public function test_backfill_shortage_opens_work_order_and_audit_event(): void
    {
        $this->mintStock();
        $cohort = $this->cohorts->createCohort(range(7001, 7013), CarbonImmutable::parse('2026-12-19 11:00:00'));
        $primary = $cohort->activeLabels()->where('slot_role', PoolLabel::SLOT_PRIMARY)->first();

        // Drain every reserve outside the cohort's own domains so the
        // backfill has no eligible label.
        $cohortDomainIds = $cohort->activeLabels()->pluck('parent_domain_id')->all();
        PoolLabel::query()->where('state', PoolLabel::STATE_RESERVE)
            ->whereNotIn('parent_domain_id', $cohortDomainIds)->delete();

        $result = $this->retirement->confirmRetirement($primary, CarbonImmutable::parse('2026-12-20 00:00:00'));
        $this->assertSame(RetirementService::RESULT_QUARANTINED, $result);
        $this->assertSame(PoolLabel::STATE_QUARANTINED, $primary->refresh()->state);
        $this->assertCount(2, $cohort->activeLabels()->get());

        $order = PoolWorkOrder::query()
            ->where('type', PoolWorkOrder::TYPE_BACKFILL_SHORTAGE)
            ->where('label_id', $primary->id)
            ->where('status', PoolWorkOrder::STATUS_OPEN)
            ->first();
        $this->assertNotNull($order, 'backfill shortage must open a manual work order, not fail silently');
        $this->assertSame($cohort->id, $order->payload['cohort_id']);
        $this->assertSame(PoolLabel::SLOT_PRIMARY, $order->payload['slot_role']);

        $this->assertSame(1, PoolLabelEvent::query()
            ->where('label_id', $primary->id)
            ->where('event', PoolLabelEvent::EVENT_BACKFILL_FAILED)
            ->count(), 'backfill shortage must leave an audit event');
    }

    public function test_confirm_retirement_rolls_back_when_a_step_fails(): void
    {
        $this->mintStock();
        $cohort = $this->cohorts->createCohort(range(8001, 8013), CarbonImmutable::parse('2026-12-19 11:00:00'));
        $primary = $cohort->activeLabels()->where('slot_role', PoolLabel::SLOT_PRIMARY)->first();
        $cohortDomainIds = $cohort->activeLabels()->pluck('parent_domain_id')->all();
        PoolLabel::query()->where('state', PoolLabel::STATE_RESERVE)
            ->whereNotIn('parent_domain_id', $cohortDomainIds)->delete();

        // Injected failure: the backfill-shortage work order (written
        // after the flip, inside the same transaction) cannot persist.
        DB::statement("CREATE TRIGGER pool_rework_fail_wo BEFORE INSERT ON pool_work_orders BEGIN SELECT RAISE(ABORT, 'injected failure'); END");
        try {
            $this->retirement->confirmRetirement($primary, CarbonImmutable::parse('2026-12-20 00:00:00'));
            $this->fail('expected the injected failure to propagate');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('injected failure', $e->getMessage());
        } finally {
            DB::statement('DROP TRIGGER IF EXISTS pool_rework_fail_wo');
        }

        // The flip must have been rolled back with everything else.
        $this->assertSame(PoolLabel::STATE_ACTIVE, $primary->refresh()->state);
        $this->assertSame(0, PoolLabelEvent::query()
            ->where('label_id', $primary->id)
            ->where('event', PoolLabelEvent::EVENT_QUARANTINED)
            ->count());
        $this->assertCount(3, $cohort->activeLabels()->get());
    }

    // ---- Filing-6(a): ANOMALOUS breaks the confirmation chain ----

    public function test_anomalous_round_breaks_confirmation_chain(): void
    {
        $label = $this->makeLabel($this->domains[0], PoolLabel::STATE_ACTIVE);
        $t0 = CarbonImmutable::parse('2026-12-20 00:00:00');
        $this->ingestor->ingest(new SentinelSignal($label->fqdn, SentinelSignal::VERDICT_CONFIRMED, 'r1', $t0));
        $this->ingestor->ingest(new SentinelSignal($label->fqdn, SentinelSignal::VERDICT_ANOMALOUS, 'r2', $t0->addMinutes(10)));
        $this->ingestor->ingest(new SentinelSignal($label->fqdn, SentinelSignal::VERDICT_CONFIRMED, 'r3', $t0->addMinutes(20)));
        $this->assertSame(PoolLabel::STATE_ACTIVE, $label->refresh()->state,
            'CONFIRMED-ANOMALOUS-CONFIRMED is not 2 consecutive confirmed rounds');

        $this->ingestor->ingest(new SentinelSignal($label->fqdn, SentinelSignal::VERDICT_CONFIRMED, 'r4', $t0->addMinutes(30)));
        $this->assertSame(PoolLabel::STATE_QUARANTINED, $label->refresh()->state,
            'r3+r4 are 2 consecutive confirmed rounds and must retire the label');
    }

    // ---- Filing-7: SLA timestamps are the flip wall-clock ----

    public function test_sla_timestamps_record_flip_time_and_observed_at_separately(): void
    {
        $label = $this->makeLabel($this->domains[0], PoolLabel::STATE_ACTIVE);
        $observed = CarbonImmutable::parse('2026-12-20 00:00:00');
        $flipped = CarbonImmutable::parse('2026-12-20 00:03:00');
        $this->retirement->confirmRetirement($label, $observed, PoolLabel::REASON_SENTINEL_CONFIRMED, $flipped);

        $event = PoolLabelEvent::query()
            ->where('label_id', $label->id)
            ->where('event', PoolLabelEvent::EVENT_QUARANTINED)
            ->first();
        $this->assertNotNull($event);
        $this->assertSame($observed->toIso8601String(), $event->payload['observed_at']);
        $this->assertSame($flipped->toIso8601String(), $event->payload['issuance_blocked_at']);
        $this->assertSame($flipped->toIso8601String(), $event->payload['list_removed_at']);
    }

    // ---- F-4: B2 judged-dead accounting ----

    private function judgedDead(PoolParentDomain $domain, CarbonImmutable $at, string $reason = PoolLabel::REASON_SENTINEL_CONFIRMED): PoolLabel
    {
        $label = $this->makeLabel($domain, PoolLabel::STATE_ACTIVE, $at->subHours(2));
        $this->sm->transition($label, PoolLabel::STATE_QUARANTINED, PoolLabelEvent::ACTOR_SENTINEL, null, ['reason' => $reason], $at);
        return $label->refresh();
    }

    public function test_b2_exactly_30_percent_boundary_counts(): void
    {
        $t0 = CarbonImmutable::parse('2026-12-20 00:00:00');
        $this->judgedDead($this->domains[0], $t0->subMinutes(10));
        $this->judgedDead($this->domains[1], $t0->subMinutes(10));
        // Exactly 7 other ACTIVE labels + candidate = 8 ACTIVE.
        for ($i = 0; $i < 7; $i++) {
            $this->makeLabel($this->domains[$i % 4], PoolLabel::STATE_ACTIVE, $t0->subHours(2));
        }
        $candidate = $this->makeLabel($this->domains[2], PoolLabel::STATE_ACTIVE, $t0->subHours(2));
        // dead = 3 (incl. candidate), in-service = 8 + 2 = 10 -> 30.0%
        // exactly; the verdict says > 30%, so no trip.
        $this->assertNull($this->breakers->evaluateForRetirement($candidate, $t0));
        $this->assertSame(0, PoolCircuitBreaker::query()
            ->where('reason', PoolCircuitBreaker::REASON_CROSS_DOMAIN_DEAD_RATIO)->count());
    }

    public function test_b2_above_30_percent_trips(): void
    {
        $t0 = CarbonImmutable::parse('2026-12-20 00:00:00');
        $this->judgedDead($this->domains[0], $t0->subMinutes(10));
        $this->judgedDead($this->domains[1], $t0->subMinutes(10));
        $this->judgedDead($this->domains[3], $t0->subMinutes(10));
        // 6 other ACTIVE + candidate = 7 ACTIVE; in-service = 7 + 3 = 10,
        // dead = 4 (incl. candidate) -> 40% > 30% across 4 domains.
        for ($i = 0; $i < 6; $i++) {
            $this->makeLabel($this->domains[$i % 4], PoolLabel::STATE_ACTIVE, $t0->subHours(2));
        }
        $candidate = $this->makeLabel($this->domains[2], PoolLabel::STATE_ACTIVE, $t0->subHours(2));
        $breaker = $this->breakers->evaluateForRetirement($candidate, $t0);
        $this->assertNotNull($breaker);
        $this->assertSame(PoolCircuitBreaker::REASON_CROSS_DOMAIN_DEAD_RATIO, $breaker->reason);
        $this->assertSame(PoolCircuitBreaker::SCOPE_GLOBAL, $breaker->scope_type);
        $this->assertSame(4, $breaker->detail['dead_in_window']);
        $this->assertSame(10, $breaker->detail['in_service']);
    }

    public function test_b2_ignores_rotated_out_and_manual_quarantines(): void
    {
        $t0 = CarbonImmutable::parse('2026-12-20 00:00:00');
        // Three non-judged-dead quarantines in the window: if these
        // counted as "dead", the ratio below would be 4/10 = 40%.
        $this->judgedDead($this->domains[0], $t0->subMinutes(10), PoolLabel::REASON_ROTATED_OUT);
        $this->judgedDead($this->domains[1], $t0->subMinutes(10), PoolLabel::REASON_ROTATED_OUT);
        $this->judgedDead($this->domains[3], $t0->subMinutes(10), PoolLabel::REASON_MANUAL);
        for ($i = 0; $i < 6; $i++) {
            $this->makeLabel($this->domains[$i % 4], PoolLabel::STATE_ACTIVE, $t0->subHours(2));
        }
        $candidate = $this->makeLabel($this->domains[2], PoolLabel::STATE_ACTIVE, $t0->subHours(2));
        // Only the candidate is judged dead: 1 dead, 1 domain -> no B2.
        $this->assertNull($this->breakers->evaluateForRetirement($candidate, $t0));
    }

    // ---- Filing-13: DNS provisioner binding is fail-closed ----

    public function test_dns_provisioner_binding_is_fail_closed(): void
    {
        config(['pool.dns.provider' => null]);
        try {
            $this->app->make(DnsProvisioner::class);
            $this->fail('unbound DnsProvisioner must throw instead of defaulting to the no-op provisioner');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('POOL_DNS_PROVIDER', $e->getMessage());
        }
    }

    // F-TP-15-21: split into its own method (no mid-test
    // expectException) and held to the same message standard as the
    // unbound branch above.
    public function test_dns_provisioner_bogus_binding_is_fail_closed(): void
    {
        config(['pool.dns.provider' => 'bogus']);
        try {
            $this->app->make(DnsProvisioner::class);
            $this->fail('bogus DnsProvisioner provider must throw instead of defaulting to the no-op provisioner');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('POOL_DNS_PROVIDER', $e->getMessage());
        }
    }

    public function test_dns_provisioner_explicit_null_binding_still_resolves(): void
    {
        config(['pool.dns.provider' => 'null']);
        $this->assertInstanceOf(NullDnsProvisioner::class, $this->app->make(DnsProvisioner::class));
    }

    // ---- Ruling 2(a): status() exposes per-domain primary shares ----

    public function test_status_reports_primary_user_share_per_domain(): void
    {
        $this->mintStock();
        $this->cohorts->createCohort(range(9001, 9013), CarbonImmutable::parse('2026-12-19 11:00:00'));
        $this->cohorts->createCohort(range(9101, 9113), CarbonImmutable::parse('2026-12-19 11:05:00'));

        $status = $this->replenish->status();
        // F-TP-15-20: independent oracle — recount per-domain primary
        // users straight from the member/label tables instead of
        // trusting totals to conserve. total_users is the fleet-wide
        // active member count, recounted here from raw rows.
        $expectedTotal = (int) DB::table('pool_cohort_members')->whereNull('left_at')->count();
        $this->assertSame(26, $expectedTotal);
        $expectedPrimaryByDomain = [];
        foreach (PoolLabel::query()->where('state', PoolLabel::STATE_ACTIVE)
            ->where('slot_role', PoolLabel::SLOT_PRIMARY)->get() as $primary) {
            $n = (int) DB::table('pool_cohort_members')
                ->where('cohort_id', $primary->cohort_id)->whereNull('left_at')->count();
            $expectedPrimaryByDomain[$primary->parent_domain_id] = ($expectedPrimaryByDomain[$primary->parent_domain_id] ?? 0) + $n;
        }
        $shareSum = 0.0;
        $userSum = 0;
        foreach ($status['per_domain'] as $name => $row) {
            $this->assertArrayHasKey('primary_user_share', $row, "status() must expose primary share for {$name}");
            $this->assertArrayHasKey('primary_users', $row);
            $this->assertSame($expectedTotal, $row['total_users']);
            $domain = collect($this->domains)->firstWhere('domain', $name);
            $expectedPrimary = $expectedPrimaryByDomain[$domain->id] ?? 0;
            $this->assertSame($expectedPrimary, $row['primary_users'], "primary_users for {$name} must match the DB recount");
            $this->assertEqualsWithDelta(
                $expectedTotal > 0 ? $expectedPrimary / $expectedTotal : 0.0,
                $row['primary_user_share'],
                1e-9,
                "primary_user_share for {$name} must match the DB recount"
            );
            $shareSum += $row['primary_user_share'];
            $userSum += $row['primary_users'];
        }
        $this->assertSame($expectedTotal, $userSum);
        $this->assertEqualsWithDelta(1.0, $shareSum, 1e-9);
    }

    // ---- Filing-4: forceMint gates ----

    public function test_force_mint_refuses_disabled_domain_and_running_batch(): void
    {
        $disabled = PoolParentDomain::create([
            'domain' => 'cold2-example.org', 'tld' => 'org', 'registrar' => 'RegistrarC',
            'dns_provider' => 'DnsHostC', 'role' => PoolParentDomain::ROLE_COLD_SPARE,
            'enabled' => false, 'cert_fingerprint' => 'SHA256:fake', 'key_ref' => 'keystore://x',
        ]);
        try {
            $this->replenish->forceMint($disabled, 1);
            $this->fail('forceMint on a disabled domain must be refused');
        } catch (InvalidPoolTransitionException $e) {
            $this->assertStringContainsString('disabled', $e->getMessage());
        }
        $this->assertSame(0, $disabled->labels()->count());

        $domain = $this->domains[0];
        PoolMintBatch::create([
            'parent_domain_id' => $domain->id, 'requested_count' => 1, 'minted_count' => 0,
            'status' => PoolMintBatch::STATUS_RUNNING, 'started_at' => CarbonImmutable::now(),
        ]);
        // F-TP-15-19: the running-batch branch must refuse BEFORE any
        // side effect — no labels minted, no second batch row.
        try {
            $this->replenish->forceMint($domain, 1);
            $this->fail('forceMint with a RUNNING batch must be refused');
        } catch (InvalidPoolTransitionException $e) {
            $this->assertStringContainsString('RUNNING', $e->getMessage());
        }
        $this->assertSame(0, $domain->labels()->count(), 'refused forceMint must not mint labels');
        $this->assertSame(1, PoolMintBatch::query()->where('parent_domain_id', $domain->id)->count(),
            'refused forceMint must not create a new batch');
    }

    // ---- Filing-1: duplicate / already-assigned cohort members ----

    public function test_create_cohort_rejects_duplicate_and_already_assigned_users(): void
    {
        $this->mintStock();
        try {
            $this->cohorts->createCohort([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 12]);
            $this->fail('duplicate user ids must be rejected');
        } catch (InvalidPoolTransitionException $e) {
            $this->assertStringContainsString('duplicate', $e->getMessage());
        }

        $this->cohorts->createCohort(range(10001, 10013));
        // F-TP-15-18: the already-assigned branch must be held to the
        // same standard as the duplicate branch — message checked and
        // no partial cohort/label side effects left behind.
        $cohortCountBefore = \App\Models\PoolCohort::count();
        $assignedBefore = PoolLabel::query()->whereNotNull('cohort_id')->count();
        try {
            $this->cohorts->createCohort(range(10013, 10025)); // reuses user 10013
            $this->fail('reusing an already-assigned user must be rejected');
        } catch (InvalidPoolTransitionException $e) {
            $this->assertStringContainsString('already a member', $e->getMessage());
        }
        $this->assertSame($cohortCountBefore, \App\Models\PoolCohort::count(), 'rejected createCohort must not persist a cohort row');
        $this->assertSame($assignedBefore, PoolLabel::query()->whereNotNull('cohort_id')->count(), 'rejected createCohort must not claim labels');
    }
}

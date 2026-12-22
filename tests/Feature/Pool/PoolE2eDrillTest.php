<?php
namespace Tests\Feature\Pool;

use App\Models\PoolCircuitBreaker;
use App\Models\PoolLabel;
use App\Models\PoolParentDomain;
use App\Services\Pool\CircuitBreakerService;
use App\Services\Pool\CohortAssignmentService;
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

/** End-to-end drills over the S2 registry (all parent domains fictional .example names - F-TP-15-22: no production pool root domain may appear in this file): issuance, 2-round retirement with issuance cutoff, B3 breaker freeze + manual release + recovery, replenishment trigger. Mirrors the live drills run via the pool:* artisan commands. */
class PoolE2eDrillTest extends TestCase
{
    use RefreshDatabase;

    private ReplenishmentService $mint;
    private CohortAssignmentService $cohorts;
    private SentinelSignalIngestor $ingestor;
    private PoolIssuanceGuard $guard;
    private CircuitBreakerService $breakers;
    /** @var array<string, PoolParentDomain> */
    private array $domains = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->mint = new ReplenishmentService(new LabelGenerator(), new NullDnsProvisioner());
        $sm = new LabelStateMachine();
        $this->cohorts = new CohortAssignmentService($sm);
        $this->breakers = new CircuitBreakerService();
        $retirement = new RetirementService($sm, $this->breakers, $this->cohorts);
        $this->ingestor = new SentinelSignalIngestor($retirement);
        $this->guard = new PoolIssuanceGuard();
        foreach (['pooltest-a.example', 'pooltest-b.example', 'pooltest-c.example'] as $name) {
            $this->domains[$name] = PoolParentDomain::create([
                'domain' => $name, 'tld' => substr($name, strpos($name, '.') + 1),
                'registrar' => 'e2e-test', 'dns_provider' => 'cloudflare',
                'role' => PoolParentDomain::ROLE_IN_USE, 'enabled' => true,
            ]);
            $this->mint->forceMint($this->domains[$name], 20);
        }
    }

    public function test_mint_cohort_issuance_retirement_breaker_release_recovery_and_replenishment(): void
    {
        // (1) minting: >= 18 RESERVE per domain, all valid 12-char base32
        foreach ($this->domains as $domain) {
            $labels = $domain->reserveLabels()->get();
            $this->assertGreaterThanOrEqual(18, $labels->count());
            // DB-06: validate against the spec directly (12 chars from
            // the base32 alphabet a-z2-7, per PoolParams design values
            // frozen here), not with the generator's own validator.
            foreach ($labels as $l) { $this->assertMatchesRegularExpression('/\A[a-z2-7]{12}\z/', $l->label); }
        }

        // (3) issuance drill: fictional cohort of 14, primary via guard
        $cohort = $this->cohorts->createCohort(range(900001, 900014));
        $primary = $this->guard->primaryNameForCohort($cohort);
        $this->assertNotNull($primary);
        $this->assertTrue($this->guard->isIssuable($primary, $cohort->id));
        $this->assertCount(3, $this->guard->issuableNamesForCohort($cohort));

        // (4a) retirement: 2 consecutive CONFIRMED rounds flip the primary
        $label = PoolLabel::where('fqdn', $primary)->firstOrFail();
        $domainId = $label->parent_domain_id;
        $t0 = microtime(true);
        $this->ingestor->ingest(new SentinelSignal($primary, 'CONFIRMED', 'e2e-r1', CarbonImmutable::now()));
        $this->assertTrue($this->guard->isIssuable($primary));
        $r = $this->ingestor->ingest(new SentinelSignal($primary, 'CONFIRMED', 'e2e-r2', CarbonImmutable::now()));
        $elapsed = microtime(true) - $t0;
        $this->assertSame(SentinelSignalIngestor::RESULT_CONFIRMED_RETIREMENT, $r);
        $this->assertSame(PoolLabel::STATE_QUARANTINED, $label->fresh()->state);
        $this->assertFalse($this->guard->isIssuable($primary));
        $this->assertLessThan(60, $elapsed, 'issuance cutoff must land well inside 60s');

        // (4b) B3: two more anomalous names on the same domain inside
        // 10 minutes -> next confirmed retirement is deferred + frozen.
        $others = PoolLabel::where('parent_domain_id', $domainId)->where('state', PoolLabel::STATE_RESERVE)->limit(2)->get();
        $this->assertCount(2, $others);
        foreach ($others as $o) {
            $this->ingestor->ingest(new SentinelSignal($o->fqdn, 'ANOMALOUS', 'e2e-a1', CarbonImmutable::now()));
        }
        $victim = $others[0];
        $this->ingestor->ingest(new SentinelSignal($victim->fqdn, 'CONFIRMED', 'e2e-b1', CarbonImmutable::now()));
        $r = $this->ingestor->ingest(new SentinelSignal($victim->fqdn, 'CONFIRMED', 'e2e-b2', CarbonImmutable::now()));
        $this->assertSame(SentinelSignalIngestor::RESULT_CONFIRMED_DEFERRED, $r);
        $this->assertSame(PoolLabel::STATE_RESERVE, $victim->fresh()->state);
        $breaker = PoolCircuitBreaker::where('reason', PoolCircuitBreaker::REASON_DOMAIN_ANOMALY_10MIN)->whereNull('released_at')->first();
        $this->assertNotNull($breaker, 'B3 breaker must be tripped and unreleased');
        $this->assertTrue($this->breakers->isFrozen($domainId));

        // manual release restores; a fresh label 11 minutes later (outside
        // the B3 window) retires automatically again.
        $this->breakers->release($breaker, 1);
        $this->assertFalse($this->breakers->isFrozen($domainId));
        $fresh = $others[1];
        $later = CarbonImmutable::now()->addMinutes(11);
        $this->ingestor->ingest(new SentinelSignal($fresh->fqdn, 'CONFIRMED', 'e2e-c1', $later));
        $r = $this->ingestor->ingest(new SentinelSignal($fresh->fqdn, 'CONFIRMED', 'e2e-c2', $later));
        $this->assertSame(SentinelSignalIngestor::RESULT_CONFIRMED_RETIREMENT, $r);
        $this->assertSame(PoolLabel::STATE_QUARANTINED, $fresh->fresh()->state);

        // (5) replenishment: drain a fresh domain below the trigger, run
        // the evaluation, reserve returns to the target water level.
        $d = PoolParentDomain::create(['domain' => 'pooltest-d.example', 'tld' => 'example', 'registrar' => 'e2e-test', 'dns_provider' => 'cloudflare', 'role' => PoolParentDomain::ROLE_IN_USE, 'enabled' => true]);
        $this->mint->forceMint($d, 3);
        $this->assertSame(3, $d->reserveLabels()->count());
        $result = $this->mint->evaluateDomain($d->fresh());
        $this->assertSame(ReplenishmentService::RESULT_MINTED, $result);
        $this->assertSame(18, $d->reserveLabels()->count());
    }
}

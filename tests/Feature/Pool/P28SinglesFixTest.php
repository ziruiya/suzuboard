<?php

namespace Tests\Feature\Pool;

use App\Models\PoolCohort;
use App\Models\PoolLabel;
use App\Models\PoolLabelEvent;
use App\Models\PoolMintBatch;
use App\Models\PoolParentDomain;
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
use App\Services\Pool\SubscribeHostValidator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * R2-P3-072 (P-28 singles) feature-level fixes. Fictional data only.
 */
class P28SinglesFixTest extends TestCase
{
    use RefreshDatabase;

    private LabelStateMachine $sm;
    private RetirementService $retirement;
    private SentinelSignalIngestor $ingestor;
    private ReplenishmentService $replenish;
    private PoolParentDomain $domain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sm = new LabelStateMachine();
        $breakers = new CircuitBreakerService();
        $cohorts = new CohortAssignmentService($this->sm);
        $this->retirement = new RetirementService($this->sm, $breakers, $cohorts);
        $this->ingestor = new SentinelSignalIngestor($this->retirement);
        $this->replenish = new ReplenishmentService(new LabelGenerator(), new NullDnsProvisioner());
        $this->domain = PoolParentDomain::create([
            'domain' => 'alpha-example.com', 'tld' => 'com', 'registrar' => 'RegistrarA',
            'dns_provider' => 'DnsHostA', 'role' => PoolParentDomain::ROLE_IN_USE,
            'enabled' => true, 'cert_fingerprint' => 'SHA256:fake', 'key_ref' => 'keystore://x',
        ]);
    }

    private function makeLabel(string $state = PoolLabel::STATE_RESERVE, ?CarbonImmutable $at = null): PoolLabel
    {
        $at ??= CarbonImmutable::parse('2026-12-19 10:00:00');
        $value = (new LabelGenerator())->generate();
        $label = PoolLabel::create([
            'label' => $value, 'parent_domain_id' => $this->domain->id,
            'fqdn' => $value . '.' . $this->domain->domain,
            'state' => PoolLabel::STATE_RESERVE, 'minted_at' => $at,
        ]);
        if ($state !== PoolLabel::STATE_RESERVE) {
            $this->sm->transition($label, $state, PoolLabelEvent::ACTOR_SYSTEM, null, [], $at);
        }
        return $label->refresh();
    }

    // ---- F-P-28-06: quarantine vacates the cohort slot on the row ----

    public function test_quarantine_transition_clears_cohort_slot_fields(): void
    {
        $cohort = PoolCohort::create(['name' => 'cohort-x']);
        $label = $this->makeLabel(PoolLabel::STATE_ACTIVE);
        $label->forceFill([
            'cohort_id' => $cohort->id, 'slot_role' => PoolLabel::SLOT_PRIMARY,
        ])->save();
        $label = $label->refresh();
        $this->assertNotNull($label->activated_at);
        $this->assertNotNull($label->rotation_due_at);

        $this->sm->transition($label, PoolLabel::STATE_QUARANTINED, PoolLabelEvent::ACTOR_SYSTEM, null, ['reason' => PoolLabel::REASON_MANUAL]);

        $label = $label->refresh();
        $this->assertSame(PoolLabel::STATE_QUARANTINED, $label->state);
        $this->assertNull($label->cohort_id);
        $this->assertNull($label->slot_role);
        $this->assertNull($label->activated_at);
        $this->assertNull($label->rotation_due_at);
        $this->assertNotNull($label->quarantined_at);
    }

    // ---- F-P-28-18: quarantined_at is the flip time, not observation ----

    public function test_confirm_retirement_stamps_quarantine_with_flip_time(): void
    {
        $label = $this->makeLabel(PoolLabel::STATE_ACTIVE);
        $observed = CarbonImmutable::parse('2026-12-19 10:00:00');
        $flipped = CarbonImmutable::parse('2026-12-19 12:30:00');

        $result = $this->retirement->confirmRetirement($label, $observed, PoolLabel::REASON_SENTINEL_CONFIRMED, $flipped);

        $this->assertSame(RetirementService::RESULT_QUARANTINED, $result);
        $label = $label->refresh();
        $this->assertSame($flipped->toIso8601String(), CarbonImmutable::parse($label->quarantined_at)->toIso8601String());
        $event = PoolLabelEvent::where('label_id', $label->id)
            ->where('event', PoolLabelEvent::EVENT_QUARANTINED)->first();
        $this->assertNotNull($event);
        $this->assertSame($observed->toIso8601String(), $event->payload['observed_at']);
        $this->assertSame($flipped->toIso8601String(), $event->payload['issuance_blocked_at']);
    }

    // ---- F-P-28-19: reviewQuarantine locked re-read + unified refusal ----

    public function test_review_quarantine_with_missing_quarantined_at_refuses_cleanly(): void
    {
        $label = PoolLabel::create([
            'label' => (new LabelGenerator())->generate(), 'parent_domain_id' => $this->domain->id,
            'fqdn' => 'x.' . $this->domain->domain, 'state' => PoolLabel::STATE_QUARANTINED,
            'minted_at' => CarbonImmutable::parse('2026-12-19 10:00:00'), 'quarantined_at' => null,
        ]);
        $this->expectException(InvalidPoolTransitionException::class);
        $this->retirement->reviewQuarantine($label, 'REVIVE', 1, CarbonImmutable::parse('2026-12-25 10:00:00'));
    }

    public function test_review_quarantine_second_review_on_stale_model_refuses(): void
    {
        $label = $this->makeLabel(PoolLabel::STATE_QUARANTINED, CarbonImmutable::parse('2026-12-19 10:00:00'));
        $after72h = CarbonImmutable::parse('2026-12-23 10:00:01');
        $revived = $this->retirement->reviewQuarantine($label, 'REVIVE', 1, $after72h);
        $this->assertSame(PoolLabel::STATE_RESERVE, $revived->state);
        // The caller-side model is stale now (its in-memory state was
        // re-synced by the first review, but a second stale copy must
        // be judged on the committed row, not the snapshot).
        $stale = PoolLabel::find($label->id);
        $stale->state = PoolLabel::STATE_QUARANTINED; // stale in-memory lie
        $this->expectException(InvalidPoolTransitionException::class);
        $this->retirement->reviewQuarantine($stale, 'RETIRE', 1, $after72h);
    }

    // ---- F-P-28-27: NOT_APPLICABLE is not reported as DEFERRED ----

    public function test_ingest_reports_not_applicable_for_already_quarantined_label(): void
    {
        $label = $this->makeLabel(PoolLabel::STATE_QUARANTINED);
        $t0 = CarbonImmutable::parse('2026-12-20 00:00:00');
        $r1 = $this->ingestor->ingest(new SentinelSignal($label->fqdn, SentinelSignal::VERDICT_CONFIRMED, 'r1', $t0));
        $this->assertSame(SentinelSignalIngestor::RESULT_RECORDED, $r1);
        $r2 = $this->ingestor->ingest(new SentinelSignal($label->fqdn, SentinelSignal::VERDICT_CONFIRMED, 'r2', $t0->addMinutes(10)));
        $this->assertSame('CONFIRMED_NOT_APPLICABLE', $r2);
    }

    // ---- F-P-28-15: forceMint count validation ----

    public function test_force_mint_rejects_non_positive_and_huge_counts(): void
    {
        foreach ([0, -3, 1001] as $count) {
            try {
                $this->replenish->forceMint($this->domain, $count);
                $this->fail("count {$count} must be refused");
            } catch (InvalidPoolTransitionException) {
            }
        }
        $this->assertSame(0, PoolMintBatch::count(), 'a refused forceMint creates no batch row');
        $this->assertSame(0, PoolLabel::count());
    }

    // ---- F-P-28-12: minted_count reflects committed rows only ----

    public function test_failed_mint_batch_reports_zero_minted(): void
    {
        $throwing = new class implements DnsProvisioner {
            public function createRecord(PoolParentDomain $domain, string $label): string
            {
                throw new RuntimeException('dns down (fictional)');
            }
            public function deleteRecord(PoolLabel $label): void
            {
            }
        };
        $service = new ReplenishmentService(new LabelGenerator(), $throwing);
        try {
            $service->forceMint($this->domain, 3);
            $this->fail('minting must fail when DNS fails');
        } catch (RuntimeException) {
        }
        $batch = PoolMintBatch::first();
        $this->assertNotNull($batch);
        $this->assertSame(PoolMintBatch::STATUS_FAILED, $batch->status);
        $this->assertSame(0, (int) $batch->minted_count, 'a rolled-back batch must not report phantom minted labels');
        $this->assertSame(0, PoolLabel::count());
    }

    public function test_successful_force_mint_reports_exact_minted_count(): void
    {
        $labels = $this->replenish->forceMint($this->domain, 3);
        $this->assertCount(3, $labels);
        $batch = PoolMintBatch::first();
        $this->assertSame(PoolMintBatch::STATUS_COMPLETED, $batch->status);
        $this->assertSame(3, (int) $batch->minted_count);
    }

    // ---- F-P-28-14: stale RUNNING batch is reclaimed, fresh one is not ----

    public function test_stale_running_batch_is_reclaimed_and_minting_proceeds(): void
    {
        $stale = PoolMintBatch::create([
            'parent_domain_id' => $this->domain->id, 'requested_count' => 5, 'minted_count' => 0,
            'status' => PoolMintBatch::STATUS_RUNNING,
            'started_at' => CarbonImmutable::now()->subHours(3),
        ]);
        $result = $this->replenish->evaluateDomain($this->domain);
        $this->assertSame(ReplenishmentService::RESULT_MINTED, $result);
        $this->assertSame(PoolMintBatch::STATUS_FAILED, $stale->refresh()->status);
        $this->assertNotNull($stale->finished_at);
    }

    public function test_fresh_running_batch_still_throttles(): void
    {
        PoolMintBatch::create([
            'parent_domain_id' => $this->domain->id, 'requested_count' => 5, 'minted_count' => 0,
            'status' => PoolMintBatch::STATUS_RUNNING, 'started_at' => CarbonImmutable::now(),
        ]);
        $this->assertSame(ReplenishmentService::RESULT_SKIPPED_CONCURRENT, $this->replenish->evaluateDomain($this->domain));
    }

    // ---- F-P-28-13: unique-key collision between probe and insert retries ----

    public function test_mint_retries_when_concurrent_insert_wins_the_value(): void
    {
        $racer = new class implements DnsProvisioner {
            public int $deletes = 0;
            public bool $raced = false;
            public function createRecord(PoolParentDomain $domain, string $label): string
            {
                if (!$this->raced) {
                    $this->raced = true;
                    // Simulate the concurrent winner: between the
                    // service's exists() probe and its create(), the
                    // same (domain, label) value lands first.
                    PoolLabel::create([
                        'label' => $label, 'parent_domain_id' => $domain->id,
                        'fqdn' => $label . '.' . $domain->domain,
                        'state' => PoolLabel::STATE_RESERVE,
                        'dns_record_ref' => 'winner-ref', 'minted_at' => CarbonImmutable::now(),
                    ]);
                }
                return 'null-dns:' . $domain->domain . ':' . $label;
            }
            public function deleteRecord(PoolLabel $label): void
            {
                $this->deletes++;
            }
        };
        $service = new ReplenishmentService(new LabelGenerator(), $racer);
        $labels = $service->forceMint($this->domain, 1);
        $this->assertCount(1, $labels);
        $this->assertSame(2, PoolLabel::count(), 'the winner row plus the retried row');
        $this->assertSame(1, $racer->deletes, 'the orphaned DNS ref of the lost race is compensated');
    }

    // ---- F-P-28-07: NullDnsProvisioner refuses to run in production ----

    public function test_null_dns_provisioner_refuses_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        $p = new NullDnsProvisioner();
        $this->expectException(RuntimeException::class);
        $p->createRecord($this->domain, 'abcd2345efgh');
    }

    // ---- F-P-28-29: illegal ports are not stripped-and-accepted ----

    public function test_subscribe_host_validator_rejects_out_of_range_ports(): void
    {
        $label = $this->makeLabel(PoolLabel::STATE_ACTIVE);
        $validator = new SubscribeHostValidator();
        $this->assertTrue($validator->isAllowedSubscribeHost($label->fqdn));
        $this->assertTrue($validator->isAllowedSubscribeHost($label->fqdn . ':443'));
        $this->assertFalse($validator->isAllowedSubscribeHost($label->fqdn . ':0'));
        $this->assertFalse($validator->isAllowedSubscribeHost($label->fqdn . ':99999'));
        $this->assertFalse($validator->isAllowedSubscribeHost($label->fqdn . ':65536'));
    }
}

<?php

namespace Tests\Feature\Pool;

use App\Models\PoolLabel;
use App\Models\PoolLabelEvent;
use App\Models\PoolMintBatch;
use App\Models\PoolParentDomain;
use App\Models\PoolSentinelSignal;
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
use RuntimeException;
use Tests\TestCase;

/**
 * Round-2 P-28 regression tests (R2-P2-066): transaction / locking /
 * external-write placement fixes for the pool services. Fictional
 * data only.
 */
class P28Round2FixTest extends TestCase
{
    use RefreshDatabase;

    private PoolParentDomain $domain;
    private LabelStateMachine $sm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sm = new LabelStateMachine();
        $this->domain = PoolParentDomain::create([
            'domain' => 'alpha-example.com',
            'tld' => 'com',
            'registrar' => 'RegistrarA',
            'dns_provider' => 'DnsHostA',
            'role' => PoolParentDomain::ROLE_IN_USE,
            'enabled' => true,
        ]);
    }

    private function makeLabel(string $label, string $state = PoolLabel::STATE_RESERVE): PoolLabel
    {
        return PoolLabel::create([
            'label' => $label,
            'parent_domain_id' => $this->domain->id,
            'fqdn' => $label . '.' . $this->domain->domain,
            'state' => $state,
            'minted_at' => now(),
        ]);
    }

    public function test_state_machine_judges_the_locked_row_not_a_stale_model(): void
    {
        // F-P-28-05: a stale in-memory model must not pass the gate on
        // its remembered state. The label is flipped to QUARANTINED by
        // a fresh copy; the stale RESERVE copy then tries RESERVE ->
        // ACTIVE, which is illegal from the committed QUARANTINED
        // state and must be refused without overwriting it.
        $stale = $this->makeLabel('stale0000001');
        $fresh = PoolLabel::find($stale->id);
        $this->sm->transition($fresh, PoolLabel::STATE_QUARANTINED, PoolLabelEvent::ACTOR_SYSTEM);

        try {
            $this->sm->transition($stale, PoolLabel::STATE_ACTIVE, PoolLabelEvent::ACTOR_SYSTEM);
            $this->fail('stale RESERVE -> ACTIVE must be refused once the committed state is QUARANTINED');
        } catch (InvalidPoolTransitionException) {
            $this->assertSame(PoolLabel::STATE_QUARANTINED, PoolLabel::find($stale->id)->state);
        }
        // Exactly one event (the quarantine); the refused flip wrote none.
        $this->assertSame(1, PoolLabelEvent::where('label_id', $stale->id)->count());
    }

    public function test_confirm_retirement_rereads_state_under_lock(): void
    {
        // F-P-28-17: a stale ACTIVE model whose committed row is
        // already QUARANTINED must get NOT_APPLICABLE, not a second
        // quarantine flip + backfill run.
        $retirement = new RetirementService($this->sm, new CircuitBreakerService(), new CohortAssignmentService($this->sm));
        $stale = $this->makeLabel('stale0000002', PoolLabel::STATE_ACTIVE);
        $fresh = PoolLabel::find($stale->id);
        $this->sm->transition($fresh, PoolLabel::STATE_QUARANTINED, PoolLabelEvent::ACTOR_SENTINEL);

        $result = $retirement->confirmRetirement($stale, CarbonImmutable::now());
        $this->assertSame(RetirementService::RESULT_NOT_APPLICABLE, $result);
        $this->assertSame(
            1,
            PoolLabelEvent::where('label_id', $stale->id)->where('event', PoolLabelEvent::EVENT_QUARANTINED)->count()
        );
    }

    public function test_minting_creates_dns_records_outside_the_registry_transaction(): void
    {
        // F-P-28-11: the DNS boundary must be invoked with NO database
        // transaction open, and the registry rows commit afterwards.
        $levels = [];
        $dns = new class($levels) implements DnsProvisioner {
            /** @var list<int> */
            public array $levels = [];

            public function createRecord(PoolParentDomain $domain, string $label): string
            {
                $this->levels[] = DB::transactionLevel();
                return 'rec:' . $label;
            }

            public function deleteRecord(PoolLabel $label): void
            {
            }
        };
        $service = new ReplenishmentService(new LabelGenerator(), $dns);
        // RefreshDatabase itself holds one transaction open, so the
        // discriminating quantity is the level RELATIVE to the level
        // before the call: minting must not add a transaction layer
        // around the DNS writes (pre-fix it did: base + 1).
        $baseLevel = DB::transactionLevel();
        $labels = $service->forceMint($this->domain, 3, CarbonImmutable::now());

        $this->assertCount(3, $labels);
        $this->assertSame([$baseLevel, $baseLevel, $baseLevel], $dns->levels);
        $this->assertSame(3, $this->domain->reserveLabels()->count());
    }

    public function test_failed_mint_deletes_already_created_dns_records_and_writes_no_rows(): void
    {
        // F-P-28-11 compensation: when the second DNS create fails,
        // the first record is deleted again and no registry rows or
        // events survive — no orphan DNS, no phantom labels.
        $dns = new class implements DnsProvisioner {
            /** @var list<string> */
            public array $deleted = [];
            private int $calls = 0;

            public function createRecord(PoolParentDomain $domain, string $label): string
            {
                $this->calls++;
                if ($this->calls === 2) {
                    throw new RuntimeException('fictional DNS outage');
                }
                return 'rec:' . $label;
            }

            public function deleteRecord(PoolLabel $label): void
            {
                $this->deleted[] = (string) $label->dns_record_ref;
            }
        };
        $service = new ReplenishmentService(new LabelGenerator(), $dns);

        try {
            $service->forceMint($this->domain, 2, CarbonImmutable::now());
            $this->fail('forceMint must propagate the DNS failure');
        } catch (RuntimeException) {
            $this->assertCount(1, $dns->deleted);
            $this->assertStringStartsWith('rec:', $dns->deleted[0]);
        }
        $this->assertSame(0, $this->domain->labels()->count());
        $this->assertSame(0, PoolLabelEvent::count());
        $batch = PoolMintBatch::first();
        $this->assertSame(PoolMintBatch::STATUS_FAILED, $batch->status);
        $this->assertSame(0, (int) $batch->minted_count);
    }

    public function test_force_mint_is_refused_while_a_batch_is_running(): void
    {
        // F-P-28-16 (behavioural half): the single-RUNNING-batch
        // throttle holds on the forceMint entry point too.
        PoolMintBatch::create([
            'parent_domain_id' => $this->domain->id,
            'requested_count' => 1,
            'minted_count' => 0,
            'status' => PoolMintBatch::STATUS_RUNNING,
            'started_at' => CarbonImmutable::now(),
        ]);
        $service = new ReplenishmentService(new LabelGenerator(), new NullDnsProvisioner());
        $this->expectException(InvalidPoolTransitionException::class);
        $service->forceMint($this->domain, 1, CarbonImmutable::now());
    }

    public function test_signal_and_failed_retirement_roll_back_together(): void
    {
        // F-P-28-25/26: if the retirement chain throws after the
        // confirming signal is written, the signal row must NOT stay
        // committed — otherwise a re-delivery is swallowed as a
        // duplicate and the confirmed retirement is lost forever.
        $label = $this->makeLabel('victim000001', PoolLabel::STATE_ACTIVE);
        // RetirementService is final and cannot be doubled; the
        // failure is injected one layer down instead — the state
        // machine's audit-event write inside confirmRetirement is
        // made to throw, which is exactly a mid-chain retirement
        // failure from the ingestor's point of view.
        PoolLabelEvent::creating(function () {
            throw new RuntimeException('fictional retirement failure');
        });
        $retirement = new RetirementService($this->sm, new CircuitBreakerService(), new CohortAssignmentService($this->sm));
        $ingestor = new SentinelSignalIngestor($retirement);

        $at = CarbonImmutable::parse('2099-01-01T00:00:00+00:00');
        $first = new SentinelSignal($label->fqdn, SentinelSignal::VERDICT_CONFIRMED, 'sentinel:1001', $at);
        $second = new SentinelSignal($label->fqdn, SentinelSignal::VERDICT_CONFIRMED, 'sentinel:1002', $at->addHour());

        $this->assertSame(SentinelSignalIngestor::RESULT_RECORDED, $ingestor->ingest($first));
        try {
            $ingestor->ingest($second);
            $this->fail('the retirement failure must propagate');
        } catch (RuntimeException) {
            $this->assertSame(1, PoolSentinelSignal::where('label_id', $label->id)->count());
            $this->assertSame(
                0,
                PoolSentinelSignal::where('label_id', $label->id)->where('round_key', 'sentinel:1002')->count()
            );
        }

        // And a plain duplicate of the committed round is a DUPLICATE,
        // not an exception (F-P-28-25 behavioural half).
        $this->assertSame(SentinelSignalIngestor::RESULT_DUPLICATE, $ingestor->ingest($first));
    }
}

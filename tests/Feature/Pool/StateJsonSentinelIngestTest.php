<?php

namespace Tests\Feature\Pool;

use App\Models\PoolLabel;
use App\Models\PoolLabelEvent;
use App\Models\PoolParentDomain;
use App\Models\PoolSentinelSignal;
use App\Services\Pool\CircuitBreakerService;
use App\Services\Pool\CohortAssignmentService;
use App\Services\Pool\LabelStateMachine;
use App\Services\Pool\RetirementService;
use App\Services\Pool\Sentinel\StateJsonSentinelSource;
use App\Services\Pool\SentinelSignalIngestor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * End-to-end binding drill: fictional sentinel state.json fixtures ->
 * StateJsonSentinelSource -> SentinelSignalIngestor against a fictional
 * registry. Covers verdict mapping through the real ingest path,
 * (label, round) idempotency, unknown-fqdn ignorance, and the HEALTHY
 * break in the consecutive-CONFIRMED count. All data is fictional.
 */
class StateJsonSentinelIngestTest extends TestCase
{
    use RefreshDatabase;

    private SentinelSignalIngestor $ingestor;
    private PoolParentDomain $domain;

    /** @var list<string> */
    private array $tmpFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $sm = new LabelStateMachine();
        $breakers = new CircuitBreakerService();
        $cohorts = new CohortAssignmentService($sm);
        $this->ingestor = new SentinelSignalIngestor(new RetirementService($sm, $breakers, $cohorts));
        $this->domain = PoolParentDomain::create([
            'domain' => 'alpha-example.com',
            'tld' => 'com',
            'registrar' => 'RegistrarA',
            'dns_provider' => 'DnsHostA',
            'role' => PoolParentDomain::ROLE_IN_USE,
            'enabled' => true,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $f) {
            @unlink($f);
        }
        parent::tearDown();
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

    /** @param array<string, string> $fqdnToState fqdn => sentinel state */
    private function sourceFor(array $fqdnToState, int $roundTs): StateJsonSentinelSource
    {
        $domains = [];
        foreach ($fqdnToState as $fqdn => $state) {
            $domains[$fqdn] = [
                'state' => $state,
                'raw_state' => $state,
                'class' => 'pool-reserve',
                'evidence_ref' => 'evidence-20990101.jsonl#' . $roundTs,
                'last_change' => '2099-01-01T00:00:00+00:00',
                'since' => '2099-01-01T00:00:00+00:00',
                'bad_rounds' => 0,
                'healthy_streak' => 0,
            ];
        }
        $path = tempnam(sys_get_temp_dir(), 'sentinel-state-') . '.json';
        file_put_contents($path, json_encode([
            'version' => 2,
            'updated_at' => '2099-01-01T01:00:00+00:00',
            'domains' => $domains,
        ]));
        $this->tmpFiles[] = $path;
        return new StateJsonSentinelSource($path);
    }

    public function test_ingest_from_source_records_registry_hits_and_ignores_unknown_fqdn(): void
    {
        $healthy = $this->makeLabel('healthylabel1');
        $confirmed = $this->makeLabel('confirmedlabel');

        $source = $this->sourceFor([
            $healthy->fqdn => 'HEALTHY',
            $confirmed->fqdn => 'DNS_INJECTION_CONFIRMED',
            'notapoolname.alpha-example.com' => 'DNS_INJECTION_CONFIRMED',
            // Unmapped sentinel state: the source skips it, so it never
            // reaches the ingestor at all.
            'down.alpha-example.com' => 'APPLICATION_DOWN',
        ], 1893456000);

        $results = $this->ingestor->ingestFromSource($source);

        $this->assertSame(1, $source->skippedCount());
        $this->assertSame(['APPLICATION_DOWN' => 1], $source->skippedByState());
        $this->assertCount(3, $results);
        $this->assertSame(2, count(array_filter(
            $results,
            fn (string $r): bool => $r === SentinelSignalIngestor::RESULT_RECORDED
        )));
        $this->assertSame(1, count(array_filter(
            $results,
            fn (string $r): bool => $r === SentinelSignalIngestor::RESULT_UNKNOWN_LABEL
        )));
        $this->assertSame(2, PoolSentinelSignal::count());
        $this->assertSame(
            'HEALTHY',
            PoolSentinelSignal::where('label_id', $healthy->id)->firstOrFail()->verdict
        );
        $this->assertSame(
            'sentinel:1893456000',
            PoolSentinelSignal::where('label_id', $confirmed->id)->firstOrFail()->round_key
        );
        // One CONFIRMED round alone never retires.
        $this->assertSame(PoolLabel::STATE_RESERVE, $confirmed->refresh()->state);
    }

    public function test_repeated_ingest_of_the_same_round_is_idempotent(): void
    {
        $label = $this->makeLabel('repeatlabel01');
        $map = [$label->fqdn => 'DNS_INJECTION_CONFIRMED'];

        $first = $this->ingestor->ingestFromSource($this->sourceFor($map, 1893456000));
        $this->assertSame([SentinelSignalIngestor::RESULT_RECORDED], $first);
        $eventsAfterFirst = PoolLabelEvent::count();

        // A fresh source over an identical file (same evidence round ts)
        // must replay as duplicates, not as a second confirmed round.
        $second = $this->ingestor->ingestFromSource($this->sourceFor($map, 1893456000));
        $this->assertSame([SentinelSignalIngestor::RESULT_DUPLICATE], $second);
        $this->assertSame(1, PoolSentinelSignal::count());
        $this->assertSame($eventsAfterFirst, PoolLabelEvent::count());
        $this->assertSame(PoolLabel::STATE_RESERVE, $label->refresh()->state);
    }

    public function test_healthy_round_breaks_the_confirmed_streak_across_source_rounds(): void
    {
        $label = $this->makeLabel('streaklabel01', PoolLabel::STATE_ACTIVE);
        $t0 = 1893456000;

        $this->ingestor->ingestFromSource($this->sourceFor([$label->fqdn => 'DNS_INJECTION_CONFIRMED'], $t0));
        $this->ingestor->ingestFromSource($this->sourceFor([$label->fqdn => 'HEALTHY'], $t0 + 3600));
        $r3 = $this->ingestor->ingestFromSource($this->sourceFor([$label->fqdn => 'DNS_INJECTION_CONFIRMED'], $t0 + 7200));

        // HEALTHY broke the streak: this CONFIRMED is round 1 of a new
        // streak, so the label must still be in service.
        $this->assertSame([SentinelSignalIngestor::RESULT_RECORDED], $r3);
        $this->assertSame(PoolLabel::STATE_ACTIVE, $label->refresh()->state);

        $r4 = $this->ingestor->ingestFromSource($this->sourceFor([$label->fqdn => 'DNS_INJECTION_CONFIRMED'], $t0 + 10800));
        $this->assertSame([SentinelSignalIngestor::RESULT_CONFIRMED_RETIREMENT], $r4);
        $this->assertSame(PoolLabel::STATE_QUARANTINED, $label->refresh()->state);
        $this->assertSame(4, PoolSentinelSignal::where('label_id', $label->id)->count());
    }
}

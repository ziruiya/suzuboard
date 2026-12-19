<?php

namespace Tests\Unit\Pool;

use App\Services\Pool\Sentinel\SentinelSignal;
use App\Services\Pool\Sentinel\StateJsonSentinelSource;
use PHPUnit\Framework\TestCase;

/**
 * StateJsonSentinelSource mapping tests over fictional state.json
 * fixtures shaped like the real domain-watch sentinel state file
 * (domains map; per-name state / evidence_ref / last_change; top-level
 * updated_at). No production data.
 */
class StateJsonSentinelSourceTest extends TestCase
{
    /** @var list<string> */
    private array $tmpFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    /** @param array<string, mixed> $payload */
    private function fixture(array $payload): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sentinel-state-') . '.json';
        file_put_contents($path, json_encode($payload));
        $this->tmpFiles[] = $path;
        return $path;
    }

    /** @return array<string, mixed> one fictional sentinel entry */
    private function entry(string $state, ?string $evidenceRef = 'evidence-20990101.jsonl#1893456000', string $class = 'inservice'): array
    {
        return [
            'state' => $state,
            'raw_state' => $state,
            'class' => $class,
            'evidence_ref' => $evidenceRef,
            'last_change' => '2099-01-01T00:00:00+00:00',
            'since' => '2099-01-01T00:00:00+00:00',
            'bad_rounds' => 0,
            'healthy_streak' => 0,
        ];
    }

    public function test_maps_the_three_verdict_states_and_skips_the_rest(): void
    {
        $path = $this->fixture([
            'version' => 2,
            'updated_at' => '2099-01-01T01:00:00+00:00',
            'domains' => [
                'dead.alpha-example.com' => $this->entry('DNS_INJECTION_CONFIRMED'),
                'odd.alpha-example.com' => $this->entry('DNS_ANOMALY'),
                'fine.alpha-example.com' => $this->entry('HEALTHY'),
                'down.alpha-example.com' => $this->entry('APPLICATION_DOWN'),
                'mystery.alpha-example.com' => $this->entry('UNKNOWN'),
                // A seeded baseline candidate is not a HEALTHY verdict:
                // only the persisted `state` field maps, raw_state does not.
                'seed.alpha-example.com' => $this->entry('HEALTHY_CANDIDATE'),
            ],
        ]);

        $source = new StateJsonSentinelSource($path);
        $signals = [];
        foreach ($source->fetchSignals() as $s) {
            $signals[$s->fqdn] = $s;
        }

        $this->assertCount(3, $signals);
        $this->assertSame(SentinelSignal::VERDICT_CONFIRMED, $signals['dead.alpha-example.com']->verdict);
        $this->assertSame(SentinelSignal::VERDICT_ANOMALOUS, $signals['odd.alpha-example.com']->verdict);
        $this->assertSame(SentinelSignal::VERDICT_HEALTHY, $signals['fine.alpha-example.com']->verdict);
        $this->assertSame(3, $source->producedCount());
        $this->assertSame(3, $source->skippedCount());
        $this->assertSame(
            ['APPLICATION_DOWN' => 1, 'UNKNOWN' => 1, 'HEALTHY_CANDIDATE' => 1],
            $source->skippedByState()
        );
    }

    public function test_pool_reserve_class_names_are_emitted_like_any_other(): void
    {
        $path = $this->fixture([
            'version' => 2,
            'updated_at' => '2099-01-01T01:00:00+00:00',
            'domains' => [
                'reserve.alpha-example.com' => $this->entry('HEALTHY', class: 'pool-reserve'),
            ],
        ]);

        $signals = iterator_to_array((new StateJsonSentinelSource($path))->fetchSignals(), false);
        $this->assertCount(1, $signals);
        $this->assertSame('reserve.alpha-example.com', $signals[0]->fqdn);
        $this->assertSame(SentinelSignal::VERDICT_HEALTHY, $signals[0]->verdict);
    }

    public function test_round_key_comes_from_evidence_round_ts_and_is_stable_across_rereads(): void
    {
        $path = $this->fixture([
            'version' => 2,
            'updated_at' => '2099-01-01T01:00:00+00:00',
            'domains' => [
                'fine.alpha-example.com' => $this->entry('HEALTHY', 'evidence-20990101.jsonl#1893456000'),
                'dead.alpha-example.com' => $this->entry('DNS_INJECTION_CONFIRMED', 'evidence-20990101.jsonl#1893456000'),
            ],
        ]);

        $first = iterator_to_array((new StateJsonSentinelSource($path))->fetchSignals(), false);
        $second = iterator_to_array((new StateJsonSentinelSource($path))->fetchSignals(), false);

        $this->assertCount(2, $first);
        foreach ($first as $i => $signal) {
            // Same round for every name observed in it, same key on re-read.
            $this->assertSame('sentinel:1893456000', $signal->roundKey);
            $this->assertSame($signal->roundKey, $second[$i]->roundKey);
            $this->assertSame($signal->fqdn, $second[$i]->fqdn);
            // observedAt is the round time carried by the evidence ts.
            $this->assertSame(1893456000, $signal->observedAt->getTimestamp());
        }
    }

    public function test_round_key_falls_back_to_file_timestamp_without_evidence_ref(): void
    {
        $path = $this->fixture([
            'version' => 2,
            'updated_at' => '2099-01-01T01:00:00+00:00',
            'domains' => [
                'fine.alpha-example.com' => $this->entry('HEALTHY', null),
            ],
        ]);

        $signals = iterator_to_array((new StateJsonSentinelSource($path))->fetchSignals(), false);
        $this->assertCount(1, $signals);
        $this->assertSame('sentinel:file:2099-01-01T01:00:00+00:00', $signals[0]->roundKey);
        $this->assertSame('2099-01-01T00:00:00+00:00', $signals[0]->observedAt->format('c'));
    }

    public function test_missing_or_malformed_state_file_fails_loudly(): void
    {
        $this->expectException(\RuntimeException::class);
        (new StateJsonSentinelSource('/nonexistent/sentinel-state.json'))->fetchSignals();
    }

    public function test_malformed_domains_map_fails_loudly(): void
    {
        $path = $this->fixture(['version' => 2, 'updated_at' => '2099-01-01T01:00:00+00:00']);
        $this->expectException(\RuntimeException::class);
        (new StateJsonSentinelSource($path))->fetchSignals();
    }
}

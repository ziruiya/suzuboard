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
        return $this->fixtureRaw((string) json_encode($payload));
    }

    private function fixtureRaw(string $contents): string
    {
        // F-TP-25-39: register BOTH files for cleanup — the tempnam base
        // file and the '.json' sibling actually written to.
        $base = tempnam(sys_get_temp_dir(), 'sentinel-state-');
        $path = $base . '.json';
        file_put_contents($path, $contents);
        $this->tmpFiles[] = $base;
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
        // F-P-28-21: observedAt is the round time itself (the file's
        // updated_at), not the name's own last_change — one round, one
        // key, one observation time for every name in it. (Expectation
        // changed from the pre-fix last_change value; see build report.)
        $this->assertSame('2099-01-01T01:00:00+00:00', $signals[0]->observedAt->format('c'));
    }

    public function test_fallback_round_shares_one_observed_at_across_names(): void
    {
        // F-P-28-21: names with different last_change values in the
        // same file round share the roundKey AND the observedAt.
        $a = $this->entry('HEALTHY', null);
        $b = $this->entry('DNS_ANOMALY', null);
        $b['last_change'] = '2098-12-31T23:00:00+00:00';
        $path = $this->fixture([
            'version' => 2,
            'updated_at' => '2099-01-01T01:00:00+00:00',
            'domains' => [
                'fine.alpha-example.com' => $a,
                'odd.alpha-example.com' => $b,
            ],
        ]);

        $signals = iterator_to_array((new StateJsonSentinelSource($path))->fetchSignals(), false);
        $this->assertCount(2, $signals);
        $this->assertSame($signals[0]->roundKey, $signals[1]->roundKey);
        $this->assertSame($signals[0]->observedAt->getTimestamp(), $signals[1]->observedAt->getTimestamp());
        $this->assertSame('2099-01-01T01:00:00+00:00', $signals[0]->observedAt->format('c'));
    }

    public function test_fallback_without_updated_at_does_not_collapse_rounds(): void
    {
        // F-P-28-21: with no top-level updated_at, the round key must
        // not be the old constant 'sentinel:file:unknown' — two names
        // whose observations changed at different times are different
        // rounds, and re-reading the same file reproduces the keys.
        $a = $this->entry('HEALTHY', null);
        $b = $this->entry('HEALTHY', null);
        $b['last_change'] = '2099-01-02T00:00:00+00:00';
        $path = $this->fixture([
            'version' => 2,
            'domains' => [
                'fine.alpha-example.com' => $a,
                'late.alpha-example.com' => $b,
            ],
        ]);

        $first = iterator_to_array((new StateJsonSentinelSource($path))->fetchSignals(), false);
        $second = iterator_to_array((new StateJsonSentinelSource($path))->fetchSignals(), false);
        $this->assertCount(2, $first);
        $this->assertNotSame($first[0]->roundKey, $first[1]->roundKey);
        $this->assertStringNotContainsString('unknown', $first[0]->roundKey . $first[1]->roundKey);
        foreach ($first as $i => $signal) {
            $this->assertSame($signal->roundKey, $second[$i]->roundKey);
        }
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

    public function test_syntactically_corrupt_json_fails_loudly(): void
    {
        // F-TP-25-40: a present-but-unparseable file is a different failure
        // branch from a missing domains key and must also fail loudly.
        $path = $this->fixtureRaw('{"version": 2, "domains": {broken json');
        try {
            (new StateJsonSentinelSource($path))->fetchSignals();
            $this->fail('corrupt JSON must fail loudly');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('malformed state file', $e->getMessage());
        }
    }
}

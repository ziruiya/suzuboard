<?php

namespace App\Services\Pool\Sentinel;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Production sentinel signal source: reads the domain-watch sentinel's
 * persisted state.json and maps each tracked name to a SentinelSignal.
 *
 * Mapping (on the per-name `state` field, per S2 model note section 6):
 *   DNS_INJECTION_CONFIRMED -> CONFIRMED
 *   DNS_ANOMALY             -> ANOMALOUS
 *   HEALTHY                 -> HEALTHY
 *   anything else           -> skipped (counted, see skippedCount())
 *
 * Round identity: the sentinel stamps every name it observed in a round
 * with the same `evidence_ref` ("evidence-YYYYMMDD.jsonl#<round ts>",
 * see sentinel-state.py). The round ts is the round's unique key, so
 * roundKey = "sentinel:<round ts>" and observedAt = that ts. Re-reading
 * the same state.json therefore reproduces the same roundKey and the
 * ingestor deduplicates on (label, round). A name carried over without
 * being observed in the latest round keeps its older evidence_ref, so
 * it replays its last *actual* observation round (a duplicate for the
 * ingestor) instead of fabricating a fresh verdict for the new round.
 * Names absent from `domains` are never emitted: no invented verdicts.
 *
 * Fallbacks, only when a name has no parseable evidence_ref:
 * the round is the file round, so roundKey derives from the top-level
 * `updated_at` and observedAt is that same `updated_at` for every name
 * in the round (one round, one key, one observation time — F-P-28-21).
 * When `updated_at` is missing, the name's own `last_change` takes
 * both roles; when neither exists, the roundKey is a hash of the
 * name's own entry, so distinct observations never collapse onto one
 * shared constant key. All stay stable across re-reads of the same
 * file.
 *
 * The `class` field is deliberately ignored: pool-reserve names are
 * emitted like any other name; what a signal means for a RESERVE label
 * is the registry's own policy, not the source's.
 */
final class StateJsonSentinelSource implements SentinelSignalSource
{
    /** @var array<string, string> sentinel state => registry verdict */
    private const STATE_TO_VERDICT = [
        'DNS_INJECTION_CONFIRMED' => SentinelSignal::VERDICT_CONFIRMED,
        'DNS_ANOMALY' => SentinelSignal::VERDICT_ANOMALOUS,
        'HEALTHY' => SentinelSignal::VERDICT_HEALTHY,
    ];

    private readonly string $statePath;

    private int $skippedCount = 0;

    /** @var array<string, int> sentinel state => skipped names */
    private array $skippedByState = [];

    private int $producedCount = 0;

    public function __construct(?string $statePath = null)
    {
        $statePath ??= config('pool.sentinel.state_path');
        if (! is_string($statePath) || $statePath === '') {
            throw new RuntimeException(
                'StateJsonSentinelSource: no state.json path configured '
                . '(pass a path or set pool.sentinel.state_path / POOL_SENTINEL_STATE_PATH).'
            );
        }
        $this->statePath = $statePath;
    }

    public function statePath(): string
    {
        return $this->statePath;
    }

    /** Names skipped on the last fetchSignals() because their state has no verdict mapping. */
    public function skippedCount(): int
    {
        return $this->skippedCount;
    }

    /** @return array<string, int> */
    public function skippedByState(): array
    {
        return $this->skippedByState;
    }

    /** Signals produced by the last fetchSignals(). */
    public function producedCount(): int
    {
        return $this->producedCount;
    }

    /** @return list<SentinelSignal> in observed-at order (fqdn tiebreak) */
    public function fetchSignals(): iterable
    {
        $this->skippedCount = 0;
        $this->skippedByState = [];
        $this->producedCount = 0;

        if (! is_readable($this->statePath)) {
            throw new RuntimeException("StateJsonSentinelSource: state file not readable: {$this->statePath}");
        }
        $raw = file_get_contents($this->statePath);
        if ($raw === false) {
            throw new RuntimeException("StateJsonSentinelSource: failed reading state file: {$this->statePath}");
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded) || ! isset($decoded['domains']) || ! is_array($decoded['domains'])) {
            throw new RuntimeException("StateJsonSentinelSource: malformed state file (no domains map): {$this->statePath}");
        }

        $updatedAt = isset($decoded['updated_at']) && is_string($decoded['updated_at'])
            ? $decoded['updated_at']
            : null;

        $signals = [];
        foreach ($decoded['domains'] as $fqdn => $entry) {
            if (! is_array($entry)) {
                $this->countSkip('(malformed-entry)');
                continue;
            }
            $state = $entry['state'] ?? null;
            $verdict = is_string($state) ? (self::STATE_TO_VERDICT[$state] ?? null) : null;
            if ($verdict === null) {
                $this->countSkip(is_string($state) && $state !== '' ? $state : '(missing-state)');
                continue;
            }

            [$roundKey, $observedAt] = $this->roundIdentity($entry, $updatedAt, (string) $fqdn);
            $signals[] = new SentinelSignal((string) $fqdn, $verdict, $roundKey, $observedAt);
        }

        usort($signals, static fn (SentinelSignal $a, SentinelSignal $b): int
            => [$a->observedAt->getTimestamp(), $a->fqdn] <=> [$b->observedAt->getTimestamp(), $b->fqdn]);

        $this->producedCount = count($signals);
        return $signals;
    }

    private function countSkip(string $state): void
    {
        $this->skippedCount++;
        $this->skippedByState[$state] = ($this->skippedByState[$state] ?? 0) + 1;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{0: string, 1: CarbonImmutable}
     */
    private function roundIdentity(array $entry, ?string $updatedAt, string $fqdn): array
    {
        $evidenceRef = $entry['evidence_ref'] ?? null;
        if (is_string($evidenceRef) && preg_match('/#(\d+)$/', $evidenceRef, $m) === 1) {
            $ts = (int) $m[1];
            return ['sentinel:' . $ts, CarbonImmutable::createFromTimestamp($ts, "UTC")];
        }

        // No evidence round stamp (F-P-28-21): the fallback round is
        // the file round. roundKey and observedAt must describe the
        // SAME round: key and time both come from the top-level
        // updated_at, so every name in the round shares one key AND
        // one observation time (previously each name reported its own
        // last_change under the shared file key, so one "round" had
        // as many observation times as names).
        if (is_string($updatedAt) && $updatedAt !== '') {
            return ['sentinel:file:' . $updatedAt, CarbonImmutable::parse($updatedAt)];
        }
        // No file timestamp either: fall back to the name's own last
        // change for both key and time. The previous constant
        // 'sentinel:file:unknown' key collapsed every later
        // observation of every such name onto the first round's
        // (label, round) dedup key, discarding them all as duplicates.
        $lastChange = $entry['last_change'] ?? null;
        if (is_string($lastChange) && $lastChange !== '') {
            return ['sentinel:file:' . $lastChange, CarbonImmutable::parse($lastChange)];
        }
        // No timestamp anywhere on the entry: key the round by a hash
        // of the name's own entry content — stable across re-reads of
        // the same file, distinct when the observation itself changes.
        $fingerprint = hash('sha256', $fqdn . '|' . (string) json_encode($entry));
        return ['sentinel:file:hash:' . $fingerprint, CarbonImmutable::now('UTC')];
    }
}

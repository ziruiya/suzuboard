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
 *
 * TRUST BOUNDARY (F-P-28-24): this file carries NO signature and NO
 * provenance check — its contents are trusted as retirement-driving
 * verdicts purely because the deployment restricts who can write
 * the configured path. Anything that can write to that path can
 * forge CONFIRMED verdicts and drive real labels into quarantine.
 * Deployments MUST keep the state path writable only by the
 * sentinel process itself; do not point this source at a shared or
 * upload-writable location.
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

        $decoded = $this->readStateFile();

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

            // F-P-28-22: a single name's bad timestamp must not lose
            // the whole round — skip that name (counted, like other
            // unusable entries) and keep the rest of the file's
            // signals. The F-P-28-21 round precedence below means a
            // bad last_change is otherwise never parsed when an
            // evidence stamp or the file's updated_at exists, so the
            // name's own timestamp is validated eagerly here: an
            // unparseable last_change makes the entry unusable data,
            // exactly like a malformed entry or an unmapped state.
            $lastChange = $entry['last_change'] ?? null;
            if (is_string($lastChange) && $lastChange !== '') {
                try {
                    CarbonImmutable::parse($lastChange);
                } catch (\Throwable) {
                    $this->countSkip('(bad-timestamp)');
                    continue;
                }
            }
            try {
                [$roundKey, $observedAt] = $this->roundIdentity($entry, $updatedAt, (string) $fqdn);
            } catch (\Throwable) {
                $this->countSkip('(bad-timestamp)');
                continue;
            }
            $signals[] = new SentinelSignal((string) $fqdn, $verdict, $roundKey, $observedAt);
        }

        usort($signals, static fn (SentinelSignal $a, SentinelSignal $b): int
            => [$a->observedAt->getTimestamp(), $a->fqdn] <=> [$b->observedAt->getTimestamp(), $b->fqdn]);

        $this->producedCount = count($signals);
        return $signals;
    }

    /**
     * Read and decode the state file under a shared lock, with one
     * retry (F-P-28-23): the sentinel rewrites the file in place, and
     * a reader that catches it mid-write would otherwise see torn
     * JSON and lose the whole round to a RuntimeException that is
     * indistinguishable from real corruption. LOCK_SH cooperates
     * with a writer holding LOCK_EX; if the decoded content is still
     * malformed after one re-read, it is reported as corruption.
     *
     * @return array<string, mixed>
     */
    private function readStateFile(): array
    {
        if (! is_readable($this->statePath)) {
            throw new RuntimeException("StateJsonSentinelSource: state file not readable: {$this->statePath}");
        }
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $handle = fopen($this->statePath, 'rb');
            if ($handle === false) {
                throw new RuntimeException("StateJsonSentinelSource: failed reading state file: {$this->statePath}");
            }
            try {
                flock($handle, LOCK_SH);
                $raw = stream_get_contents($handle);
            } finally {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
            if ($raw === false) {
                throw new RuntimeException("StateJsonSentinelSource: failed reading state file: {$this->statePath}");
            }
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && isset($decoded['domains']) && is_array($decoded['domains'])) {
                return $decoded;
            }
            if ($attempt === 0) {
                usleep(50000); // one brief retry against a mid-write read
            }
        }
        throw new RuntimeException("StateJsonSentinelSource: malformed state file (no domains map): {$this->statePath}");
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

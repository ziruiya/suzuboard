<?php

namespace App\Services\Relay;

use App\Models\RelayRule;
use App\Models\RelayRuleStat;
use App\Models\RelayTrafficBatch;
use App\Models\RelayTrafficConflict;
use App\Models\ServerMachine;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * SB-RELAY-01 traffic accounting. The agent reports immutable batches
 * (machine, rule, boot, seq); a batch is booked only when its ledger insert
 * succeeds against the UNIQUE keys, so replaying a batch — even ten times —
 * counts exactly once. Booked bytes are split across UTC day boundaries
 * into per-rule stats (record_type 'd' at the day boundary, 'm' at the
 * month boundary). Relay traffic NEVER touches v2_user.u/d.
 */
class RelayTrafficService
{
    public const DELETED_RULE_GRACE_SECONDS = 86400;

    /**
     * F-P-29-20: a single batch may span at most 7 days. ingest() used
     * to accept any period with end > start > 0, and bookIntoStats()
     * then expanded it into one pair of stat writes per UTC day inside
     * the ingest request — a multi-year (or int-saturating) period from
     * a faulty/hostile agent meant a huge number of segment writes in
     * one request. 7 days bounds the expansion to at most 8 day
     * segments while staying far above the agent's real reporting
     * cadence (minutes).
     */
    public const MAX_PERIOD_SECONDS = 604800;

    /**
     * F-P-29-20: period_end may lie at most 1 hour ahead of the panel
     * clock (agent/panel clock skew allowance). Unbounded future
     * periods would book traffic into days/months that have not
     * happened and poison the per-day stats those days later accrue.
     */
    public const MAX_PERIOD_FUTURE_SECONDS = 3600;

    /**
     * F-P-29-21: hard cap on batches per ingest request. Each batch
     * opens its own transaction, so an unbounded batches array makes
     * one request's processing time unbounded; batches beyond the cap
     * are rejected individually (reason batch_limit_exceeded), never
     * silently dropped. Construction value chosen by the builder,
     * pending chief-review confirmation: 1000.
     */
    public const MAX_BATCHES_PER_INGEST = 1000;
    /**
     * @param array $batches each: rule_code, boot_id, seq, period_start,
     *                        period_end, bytes_in, bytes_out, connections?
     * @return array{accepted:int, duplicates:int, rejected:int, rejected_batches:array}
     *
     * SB-ER-014 (panel half): every batch is judged independently and
     * the response now names each rejected batch (rule_code / boot_id
     * / seq / reason). The agent-side defect — one rejected batch
     * causing the whole pending queue to be dropped, including later
     * valid batches — can only be fixed in xboard-node (batch 4), but
     * it needs this per-batch verdict to drop exactly the rejected
     * batches and keep the rest; aggregate counts alone cannot say
     * WHICH batches died. The field is additive: older agents reading
     * only the counts are unaffected.
     */
    public function ingest(ServerMachine $machine, array $batches): array
    {
        $accepted = 0;
        $duplicates = 0;
        $rejected = 0;
        $rejectedBatches = [];

        foreach ($batches as $batchIndex => $batch) {
            if ($batchIndex >= self::MAX_BATCHES_PER_INGEST) {
                $rejected++;
                $rejectedBatches[] = [
                    'rule_code' => (string) ($batch['rule_code'] ?? ''),
                    'boot_id' => (string) ($batch['boot_id'] ?? ''),
                    'seq' => (int) ($batch['seq'] ?? -1),
                    'reason' => 'batch_limit_exceeded',
                ];
                continue;
            }
            $ruleCode = (string) ($batch['rule_code'] ?? '');
            $bootId = (string) ($batch['boot_id'] ?? '');
            $seq = (int) ($batch['seq'] ?? -1);
            $start = (int) ($batch['period_start'] ?? 0);
            $end = (int) ($batch['period_end'] ?? 0);
            if ($bootId === '' || $seq < 0 || $start <= 0 || $end <= $start) {
                $rejected++;
                $rejectedBatches[] = [
                    'rule_code' => $ruleCode,
                    'boot_id' => $bootId,
                    'seq' => $seq,
                    'reason' => 'invalid_batch',
                ];
                continue;
            }
            if ($end - $start > self::MAX_PERIOD_SECONDS) {
                $rejected++;
                $rejectedBatches[] = [
                    'rule_code' => $ruleCode,
                    'boot_id' => $bootId,
                    'seq' => $seq,
                    'reason' => 'period_too_long',
                ];
                continue;
            }
            $bytesIn = max(0, (int) ($batch['bytes_in'] ?? 0));
            $bytesOut = max(0, (int) ($batch['bytes_out'] ?? 0));

            $metering = [
                'rule_code' => $ruleCode, 'boot_id' => $bootId, 'seq' => $seq,
                'period_start' => $start, 'period_end' => $end,
                'bytes_in' => $bytesIn, 'bytes_out' => $bytesOut,
                'connections' => max(0, (int) ($batch['connections'] ?? 0)),
            ];
            // F-P-29-21: the digest is computed per batch and a batch
            // whose fields cannot be JSON-encoded (e.g. invalid UTF-8)
            // is rejected INDIVIDUALLY — the JsonException must not
            // escape ingest() and fail every other, valid batch in
            // the request with it (the class design is per-batch
            // independent judgement, SB-ER-014).
            try {
                $digest = self::digest($metering + $batch);
            } catch (\JsonException $e) {
                $rejected++;
                $rejectedBatches[] = [
                    'rule_code' => $ruleCode,
                    'boot_id' => $bootId,
                    'seq' => $seq,
                    'reason' => 'unencodable_batch',
                ];
                continue;
            }

            $booked = DB::transaction(function () use ($machine, $ruleCode, $bootId, $seq, $start, $end, $bytesIn, $bytesOut, $metering, $digest) {
                $rule = RelayRule::where('machine_id', $machine->id)->where('rule_code', $ruleCode)
                    ->lockForUpdate()->first();
                $deletedAt = null;
                if ($rule) {
                    $ruleId = (int) $rule->id;
                } else {
                    // F-D-03-10: several tombstones can now exist per
                    // (machine_id, rule_code) — one per deleted rule_id —
                    // so read the most recent deletion first.
                    $tombstone = DB::table('suzu_relay_rule_tombstones')
                        ->where('machine_id', $machine->id)->where('rule_code', $ruleCode)
                        ->orderByDesc('deleted_at')->orderByDesc('rule_id')
                        ->where('deleted_at', '>=', now()->timestamp - self::DELETED_RULE_GRACE_SECONDS)
                        ->lockForUpdate()->first();
                    if (!$tombstone) {
                        return null;
                    }
                    $ruleId = (int) $tombstone->rule_id;
                    $deletedAt = (int) $tombstone->deleted_at;
                }

                // F-P-29-20: future convergence, checked only after the
                // rule is known to exist so an unknown-rule batch keeps
                // its unknown_rule verdict regardless of its period.
                if ($end > now()->timestamp + self::MAX_PERIOD_FUTURE_SECONDS) {
                    return 'period_in_future';
                }

                $identity = ['machine_id' => $machine->id, 'rule_id' => $ruleId, 'boot_id' => $bootId, 'seq' => $seq];
                try {
                    // A savepoint keeps the outer transaction readable
                    // after a unique violation, including on PostgreSQL.
                    $receipt = DB::transaction(fn () => RelayTrafficBatch::create($identity + [
                        'batch_id' => $machine->id . ':' . $ruleId . ':' . $bootId . ':' . $seq,
                        'period_start' => $start,
                        'period_end' => $end,
                        'bytes_in' => $bytesIn,
                        'bytes_out' => $bytesOut,
                        'connections' => $metering['connections'],
                        'payload_digest' => $digest,
                        'rule_deleted_at' => $deletedAt,
                        'created_at' => now(),
                    ]));
                } catch (UniqueConstraintViolationException $e) {
                    if ($stored = RelayTrafficBatch::where($identity)->lockForUpdate()->first()) {
                        $this->observeConflict($stored, $metering, $digest);
                        return false;
                    }
                    throw $e;
                }
                if (!$receipt->exists) {
                    throw new \RuntimeException('Relay traffic receipt save was rejected');
                }
                $this->bookIntoStats($ruleId, $start, $end, $bytesIn, $bytesOut);
                return true;
            });

            if ($booked === null) {
                $rejected++;
                $rejectedBatches[] = [
                    'rule_code' => $ruleCode, 'boot_id' => $bootId, 'seq' => $seq, 'reason' => 'unknown_rule',
                ];
            } elseif ($booked === 'period_in_future') {
                $rejected++;
                $rejectedBatches[] = [
                    'rule_code' => $ruleCode, 'boot_id' => $bootId, 'seq' => $seq, 'reason' => 'period_in_future',
                ];
            } else {
                $booked ? $accepted++ : $duplicates++;
            }
        }

        return [
            'accepted' => $accepted,
            'duplicates' => $duplicates,
            'rejected' => $rejected,
            'rejected_batches' => $rejectedBatches,
        ];
    }

    private function observeConflict(RelayTrafficBatch $stored, array $metering, string $digest): void
    {
        $first = $stored->payload_digest;
        if ($first === null) {
            // Historical receipts only preserve metering fields. Compare
            // those fields without making assumptions about old extensions.
            $first = self::digest([
                'rule_code' => $metering['rule_code'], 'boot_id' => $stored->boot_id, 'seq' => (int) $stored->seq,
                'period_start' => (int) $stored->period_start, 'period_end' => (int) $stored->period_end,
                'bytes_in' => (int) $stored->bytes_in, 'bytes_out' => (int) $stored->bytes_out,
                'connections' => (int) $stored->connections,
            ]);
            $digest = self::digest($metering);
        }
        if ($first === $digest) {
            return;
        }

        // Callers hold the receipt row lock, serializing conflict counts.
        // F-D-03-14 (R2-P3-006): first_digest is part of the conflict
        // identity (unique widened by migration 2026_12_23_000303).
        $identity = ['receipt_id' => $stored->id, 'first_digest' => $first, 'conflicting_digest' => $digest];
        $context = [
            'machine_id' => $stored->machine_id, 'rule_id' => $stored->rule_id,
            'batch_id' => $stored->batch_id, 'first_digest' => $first,
        ];
        $conflict = RelayTrafficConflict::firstOrCreate($identity, $context);
        if (!$conflict->wasRecentlyCreated) {
            $conflict->increment('count');
        }

        DB::afterCommit(fn () => Log::warning('relay_traffic_batch_conflict', $context + $identity));
    }

    private static function digest(array $batch): string
    {
        return hash('sha256', json_encode(self::canonicalize($batch), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    private static function canonicalize(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as &$item) {
            if (is_array($item)) {
                $item = self::canonicalize($item);
            }
        }

        return $value;
    }

    /**
     * Split [start, end) at UTC day boundaries; each day segment books its
     * pro-rata share (last segment takes the remainder so totals are exact)
     * into the day row and the month row of that segment.
     */
    private function bookIntoStats(int $ruleId, int $start, int $end, int $bytesIn, int $bytesOut): void
    {
        $total = $end - $start;
        $segments = [];
        $cursor = $start;
        while ($cursor < $end) {
            $dayStart = (int) (floor($cursor / 86400) * 86400);
            $segEnd = min($end, $dayStart + 86400);
            $segments[] = [$dayStart, $cursor, $segEnd];
            $cursor = $segEnd;
        }

        $bookedIn = 0;
        $bookedOut = 0;
        foreach ($segments as $i => [$dayStart, $segStart, $segEnd]) {
            $isLast = $i === count($segments) - 1;
            $in = $isLast ? $bytesIn - $bookedIn : self::proRata($bytesIn, $segEnd - $segStart, $total);
            $out = $isLast ? $bytesOut - $bookedOut : self::proRata($bytesOut, $segEnd - $segStart, $total);
            $bookedIn += $in;
            $bookedOut += $out;
            $monthStart = (int) strtotime(gmdate('Y-m-01 00:00:00', $dayStart) . ' UTC');
            $this->addStat($ruleId, 'd', $dayStart, $in, $out);
            $this->addStat($ruleId, 'm', $monthStart, $in, $out);
        }
    }

    /**
     * F-P-29-20: floor(bytes * segLen / total) without ever forming the
     * bytes * segLen product, which overflows int to float for extreme
     * byte counts and silently corrupts the split. With bytes =
     * q*total + r: floor = q*segLen + floor(r*segLen/total), where
     * q*segLen <= bytes and r*segLen < total^2 (total is capped by
     * MAX_PERIOD_SECONDS), so neither term can overflow.
     */
    private static function proRata(int $bytes, int $segLen, int $total): int
    {
        return intdiv($bytes, $total) * $segLen + intdiv(($bytes % $total) * $segLen, $total);
    }

    private function addStat(int $ruleId, string $type, int $recordAt, int $in, int $out): void
    {
        if ($in === 0 && $out === 0) {
            return;
        }
        RelayRuleStat::firstOrCreate(
            ['rule_id' => $ruleId, 'record_type' => $type, 'record_at' => $recordAt],
            ['u' => 0, 'd' => 0]
        );
        $query = RelayRuleStat::where('rule_id', $ruleId)->where('record_type', $type)->where('record_at', $recordAt);
        if ($in > 0) {
            $query->increment('u', $in);
        }
        if ($out > 0) {
            RelayRuleStat::where('rule_id', $ruleId)->where('record_type', $type)->where('record_at', $recordAt)
                ->increment('d', $out);
        }
    }
}

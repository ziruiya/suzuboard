<?php

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GovUsageProjector
{
    // Change this to adjust both event and rebuild-source retention.
    public const RETENTION_SECONDS = 7 * 86400;

    private const CHUNK_SIZE = 50;
    public const MAX_BATCHES_PER_RUN = self::CHUNK_SIZE * 4;
    private const MAX_PRUNED_EVENTS_PER_RUN = self::MAX_BATCHES_PER_RUN * 1000;

    public function run(int $now, bool $rebuild = false): array
    {
        $summary = DB::transaction(function () use ($now, $rebuild) {
            $state = DB::table('suzu_gov_projection_state');
            $state->insertOrIgnore(['id' => 1]);
            // Write before scanning to serialize manual and scheduled runs,
            // including on SQLite. This update rolls back with the events.
            $state->where('id', 1)->update(['last_run_at' => $now]);
            $watermark = (int) $state->where('id', 1)->value('last_scanned_id');

            $sources = DB::table('suzu_gov_applied_batches');
            $checkpoints = DB::table('suzu_gov_projected_batches');
            $events = DB::table('suzu_gov_usage_events');
            $eligible = (clone $sources)->whereNotNull('accounted_at');
            if ($rebuild) {
                $events->delete();
                $checkpoints->delete();
                $watermark = 0;
                $eligible->where('id', '<=', (clone $sources)->whereNotNull('accounted_at')->max('id') ?? 0);
            }

            // The anti-join is authoritative. A lower ID certified after
            // the watermark passed it stays eligible until checkpointed.
            $pending = $eligible->whereNotExists(function ($query) {
                $query->select('source_id')->from('suzu_gov_projected_batches')
                    ->whereColumn('source_id', 'suzu_gov_applied_batches.id');
            })->orderBy('id');

            $cutoff = $now - self::RETENTION_SECONDS;
            $summary = ['rebuild' => $rebuild, 'scanned' => 0, 'inserted' => 0, 'missing_time' => 0, 'expired' => 0, 'raw_projected' => 0, 'raw_fallback' => 0];
            while ($rebuild || $summary['scanned'] < self::MAX_BATCHES_PER_RUN) {
                $rows = $pending->limit(self::CHUNK_SIZE)->get();
                foreach ($rows as $row) {
                    $summary['scanned']++;
                    $watermark = max($watermark, (int) $row->id);
                    if ($row->collected_to === null) {
                        $summary['missing_time']++;
                        Log::warning('governance usage: batch has no collection or receipt timestamp', [
                            'batch_identity' => $row->batch_identity,
                        ]);
                    } elseif ($row->collected_to < $cutoff) {
                        $summary['expired']++;
                    } else {
                        $summary['inserted'] += $this->projectBatch($row, $now, $summary);
                    }
                    $checkpoints->insert(['source_id' => $row->id]);
                }
                if ($rows->count() < self::CHUNK_SIZE) {
                    break;
                }
            }

            $summary['pruned_events'] = $events->where('collected_to', '<', $cutoff)
                ->orderBy('collected_to')->limit(self::MAX_PRUNED_EVENTS_PER_RUN)->delete();
            $summary['pruned_sources'] = $sources
                ->whereIn('id', $checkpoints->select('source_id'))
                ->whereNotExists(function ($query) {
                    $query->select('id')->from('suzu_gov_usage_events')
                        ->whereColumn('batch_identity', 'suzu_gov_applied_batches.batch_identity');
                })
                ->where(function ($query) use ($cutoff) {
                    $query->where('collected_to', '<', $cutoff)
                        ->orWhere(fn ($missing) => $missing->whereNull('collected_to')->where('accounted_at', '<', $cutoff));
                })
                ->orderBy('id')->limit(self::MAX_BATCHES_PER_RUN)->delete();

            $state->where('id', 1)->update([
                'last_scanned_id' => $watermark,
                'last_summary' => json_encode($summary, JSON_THROW_ON_ERROR),
            ]);

            return $summary;
        }, 3);

        Log::info('governance usage projection', $summary);

        return $summary;
    }

    private function projectBatch(object $batch, int $now, array &$summary): int
    {
        // Rule v2: event bytes are the batch's REAL (pre-multiplier)
        // bytes from the inbox payload; the applied deltas decide only
        // which users get an event. Batches without a usable payload
        // fall back to their applied deltas, counted as raw_fallback.
        // No per-batch log line for the fallback: it is an expected
        // legacy path (pre-inbox accounting), and the run summary's
        // raw_fallback counter - logged and persisted every run -
        // keeps it observable without spamming the log contract.
        $rawData = app(GovUsageService::class)->rawBatchData($batch->batch_identity);
        $events = [];
        foreach (json_decode($batch->applied_deltas, true, 512, JSON_THROW_ON_ERROR) as $userId => [$up, $down]) {
            if ($rawData !== null && isset($rawData[$userId]) && is_array($rawData[$userId])
                && isset($rawData[$userId][0], $rawData[$userId][1])) {
                [$up, $down] = [(int) $rawData[$userId][0], (int) $rawData[$userId][1]];
                $basis = GovUsageService::BASIS_RAW;
                $summary['raw_projected']++;
            } else {
                // Fallback amounts are stored for reporting continuity
                // but stamped unverified: enforcement never sums them
                // (rule v2 R2, GPT M-02).
                $basis = GovUsageService::BASIS_UNVERIFIED;
                $summary['raw_fallback']++;
            }
            $events[] = [
                'user_id' => $userId,
                'node_id' => $batch->node_id,
                // The inbox hash already encodes node, agent batch ID and
                // chunk sequence. Fetch is the only source, so no suffix.
                'batch_identity' => $batch->batch_identity,
                'collected_from' => $batch->collected_from ?? $batch->collected_to,
                'collected_to' => $batch->collected_to,
                'bytes_up' => $up,
                'bytes_down' => $down,
                'bytes_basis' => $basis,
                'accounted_at' => $batch->accounted_at,
                'projected_at' => $now,
            ];
        }

        $inserted = 0;
        foreach (array_chunk($events, 100) as $chunk) {
            $inserted += $this->insertChunkStrict($chunk);
        }

        return $inserted;
    }

    /**
     * G0-R1 (GPT M-02): strict event insertion. INSERT IGNORE is forbidden
     * here — on MySQL it silently downgrades data errors to warnings, which
     * would let a source be checkpointed while some of its events never
     * landed. A duplicate key is resolved per row: identical business
     * fields mean an idempotent replay (skip); any divergence, and any
     * non-duplicate write error, throws — the projector transaction rolls
     * back, so a checkpoint is only ever committed after every event of
     * the source is durably stored.
     */
    private function insertChunkStrict(array $chunk): int
    {
        try {
            DB::table('suzu_gov_usage_events')->insert($chunk);
            return count($chunk);
        } catch (QueryException $e) {
            if (!$this->isDuplicateKey($e)) {
                throw $e;
            }
        }

        $inserted = 0;
        foreach ($chunk as $row) {
            try {
                DB::table('suzu_gov_usage_events')->insert($row);
                $inserted++;
            } catch (QueryException $e) {
                if (!$this->isDuplicateKey($e)) {
                    throw $e;
                }
                $existing = DB::table('suzu_gov_usage_events')
                    ->where('batch_identity', $row['batch_identity'])
                    ->where('user_id', $row['user_id'])
                    ->first();
                if ($existing === null || !$this->sameBusinessFields($existing, $row)) {
                    throw new \RuntimeException(
                        'governance usage: conflicting existing event for batch '
                        . $row['batch_identity'] . ' user ' . $row['user_id']
                    );
                }
                // Identical replay: idempotent skip.
            }
        }

        return $inserted;
    }

    private function isDuplicateKey(QueryException $e): bool
    {
        if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
            return true; // MySQL ER_DUP_ENTRY
        }
        $message = $e->getMessage();
        return str_contains($message, 'Duplicate entry')
            || str_contains($message, 'UNIQUE constraint failed');
    }

    private function sameBusinessFields(object $existing, array $row): bool
    {
        foreach (['user_id', 'node_id', 'collected_from', 'collected_to', 'bytes_up', 'bytes_down', 'accounted_at'] as $field) {
            if ((int) $existing->{$field} !== (int) $row[$field]) {
                return false;
            }
        }
        return (string) $existing->batch_identity === (string) $row['batch_identity'];
    }
}

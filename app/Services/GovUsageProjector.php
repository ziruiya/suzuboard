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
        // D-P1-16: per-batch transactions. The previous implementation ran
        // the whole scan in ONE transaction, so a single batch whose
        // applied_deltas failed JSON_THROW_ON_ERROR decoding (or whose
        // event insert hit a strict conflict) rolled back every checkpoint
        // with it; the anti-join then reselected the same lowest-id bad
        // batch on the next run and the projection stalled forever. Now a
        // failing batch rolls back only itself and is quarantined in its
        // own transaction (dead-letter row + checkpoint), so later batches
        // in the same run — and every later run — proceed past it.
        $cutoff = $now - self::RETENTION_SECONDS;
        $summary = ['rebuild' => $rebuild, 'scanned' => 0, 'inserted' => 0, 'missing_time' => 0, 'expired' => 0, 'raw_projected' => 0, 'raw_fallback' => 0, 'dead_lettered' => 0];

        $sources = DB::table('suzu_gov_applied_batches');
        $checkpoints = DB::table('suzu_gov_projected_batches');

        $rebuildCap = null;
        DB::transaction(function () use ($now, $rebuild, $sources, &$rebuildCap) {
            DB::table('suzu_gov_projection_state')->insertOrIgnore(['id' => 1]);
            // F-P-21-06: on a rebuild, last_run_at must NOT be refreshed
            // here. The rebuild deletes every usage event below and then
            // re-projects the whole table; until that completes, the
            // freshness signal has to keep pointing at the previous
            // completed run, so GovSpeedEnforcementService::freshnessGate
            // goes stale (fail-closed) instead of certifying a half-empty
            // event table as fresh. last_run_at is stamped only in the
            // completion transaction at the end of run().
            if (!$rebuild) {
                DB::table('suzu_gov_projection_state')->where('id', 1)->update(['last_run_at' => $now]);
            }
            if ($rebuild) {
                DB::table('suzu_gov_usage_events')->delete();
                DB::table('suzu_gov_projected_batches')->delete();
                DB::table('suzu_gov_projection_dead_letters')->delete();
                $rebuildCap = (clone $sources)->whereNotNull('accounted_at')->max('id') ?? 0;
            }
        });
        $watermark = $rebuild ? 0 : (int) DB::table('suzu_gov_projection_state')->where('id', 1)->value('last_scanned_id');

        // The anti-join is authoritative. A lower ID certified after
        // the watermark passed it stays eligible until checkpointed.
        $pendingBase = (clone $sources)->whereNotNull('accounted_at')
            ->whereNotExists(function ($query) {
                $query->select('source_id')->from('suzu_gov_projected_batches')
                    ->whereColumn('source_id', 'suzu_gov_applied_batches.id');
            })
            ->when($rebuild, fn ($query) => $query->where('id', '<=', $rebuildCap))
            ->orderBy('id');

        // IDs handled in this run. missing_time batches are deliberately
        // NOT checkpointed (P2 #32: checkpointing them discarded their
        // usage forever if the timestamp arrived later); they stay
        // eligible for the next run, and this in-run set keeps the chunk
        // loop from reselected them inside the same run.
        $seen = [];
        while ($rebuild || $summary['scanned'] < self::MAX_BATCHES_PER_RUN) {
            $rows = (clone $pendingBase)
                ->when($seen !== [], fn ($query) => $query->whereNotIn('id', $seen))
                ->limit(self::CHUNK_SIZE)->get();
            foreach ($rows as $row) {
                $seen[] = (int) $row->id;
                $summary['scanned']++;
                $watermark = max($watermark, (int) $row->id);
                if ($row->collected_to === null) {
                    $summary['missing_time']++;
                    Log::warning('governance usage: batch has no collection or receipt timestamp', [
                        'batch_identity' => $row->batch_identity,
                    ]);
                    continue;
                }
                if ($row->collected_to < $cutoff) {
                    $summary['expired']++;
                    $checkpoints->insertOrIgnore(['source_id' => $row->id]);
                    continue;
                }
                $rawProjectedBefore = $summary['raw_projected'];
                $rawFallbackBefore = $summary['raw_fallback'];
                try {
                    $summary['inserted'] += DB::transaction(function () use ($row, $now, $checkpoints, &$summary) {
                        $inserted = $this->projectBatch($row, $now, $summary);
                        $checkpoints->insert(['source_id' => $row->id]);

                        return $inserted;
                    });
                } catch (QueryException $e) {
                    // Write-path QueryExceptions keep the GPT M-02 contract:
                    // they abort the run uncheckpointed and retry once the
                    // failure clears — a transient write error must not
                    // permanently discard a good batch. (QueryException must
                    // be caught before RuntimeException: PDOException, its
                    // ancestor, extends RuntimeException.)
                    throw $e;
                } catch (\JsonException|\RuntimeException $e) {
                    // Deterministic poison only: undecodable applied_deltas
                    // (JsonException) and insertChunkStrict's divergent-
                    // duplicate conflict (RuntimeException) can never
                    // succeed on retry, so they are quarantined.
                    // Undo the in-memory counters of the rolled-back batch,
                    // then quarantine it in a SEPARATE transaction: the
                    // dead-letter row and its checkpoint must survive even
                    // though the batch's own transaction did not.
                    $summary['raw_projected'] = $rawProjectedBefore;
                    $summary['raw_fallback'] = $rawFallbackBefore;
                    DB::transaction(function () use ($row, $now, $e, $checkpoints) {
                        DB::table('suzu_gov_projection_dead_letters')->insertOrIgnore([
                            'source_id' => $row->id,
                            'batch_identity' => $row->batch_identity,
                            'error' => substr($e->getMessage(), 0, 1000),
                            'failed_at' => $now,
                        ]);
                        $checkpoints->insertOrIgnore(['source_id' => $row->id]);
                    });
                    $summary['dead_lettered']++;
                    Log::error('governance usage: batch quarantined to dead letters', [
                        'batch_identity' => $row->batch_identity,
                        'source_id' => (int) $row->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
            if ($rows->count() < self::CHUNK_SIZE) {
                break;
            }
        }

        DB::transaction(function () use ($now, $rebuild, $cutoff, $watermark, &$summary, $sources, $checkpoints) {
            $summary['pruned_events'] = DB::table('suzu_gov_usage_events')->where('collected_to', '<', $cutoff)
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

            $stateUpdate = [
                'last_scanned_id' => $watermark,
                'last_summary' => json_encode($summary, JSON_THROW_ON_ERROR),
            ];
            if ($rebuild) {
                // F-P-21-06: the rebuild has completed and the event
                // table is whole again - only now may freshness be
                // stamped for this run.
                $stateUpdate['last_run_at'] = $now;
            }
            DB::table('suzu_gov_projection_state')->where('id', 1)->update($stateUpdate);
        });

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
        $usageService = app(GovUsageService::class);
        $rawData = $usageService->rawBatchData($batch->batch_identity);
        $events = [];
        foreach (json_decode($batch->applied_deltas, true, 512, JSON_THROW_ON_ERROR) as $userId => $delta) {
            // F-P-21-07: validate the fallback delta with the same
            // strictness GovUsageService::rawUserBytes applies to
            // the raw path (a two-element list of integral,
            // non-negative, bounded numerics). The old destructuring
            // accepted any shape silently: a malformed delta raised
            // PHP warnings and landed null bytes in the event row
            // (or, under strict mode, rolled the whole batch back
            // without the dead-letter quarantine). A malformed delta
            // is deterministic poison: throwing RuntimeException
            // routes the batch through run()'s dead-letter path.
            if (!is_array($delta) || count($delta) !== 2 || !is_numeric($delta[0] ?? null) || !is_numeric($delta[1] ?? null)) {
                throw new \RuntimeException('governance usage: malformed applied delta for batch '
                    . $batch->batch_identity . ' user ' . $userId);
            }
            [$up, $down] = [$delta[0] + 0, $delta[1] + 0];
            if ($up != floor($up) || $down != floor($down) || $up < 0 || $down < 0
                || $up > \App\Services\UserService::MAX_TRAFFIC_DELTA || $down > \App\Services\UserService::MAX_TRAFFIC_DELTA) {
                throw new \RuntimeException('governance usage: out-of-contract applied delta for batch '
                    . $batch->batch_identity . ' user ' . $userId);
            }
            $up = (int) $up;
            $down = (int) $down;
            $rawBytes = $rawData !== null ? $usageService->rawUserBytes($rawData, (int) $userId) : null;
            if ($rawBytes !== null) {
                [$up, $down] = $rawBytes;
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
     * non-duplicate write error, throws — the per-batch transaction rolls
     * back, so a checkpoint is only ever committed after every event of
     * the source is durably stored. (D-P1-16: the caller quarantines the
     * batch to the dead-letter table instead of stalling the whole run.)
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
        // F-P-21-08: PostgreSQL unique_violation (SQLSTATE 23505),
        // aligned with GovSpeedEnforcementService::isDuplicateKey —
        // without it a PG deployment would treat a real duplicate
        // key as a generic write error and abort the whole run.
        if ((string) $e->getCode() === '23505') {
            return true; // PostgreSQL unique_violation
        }
        $message = $e->getMessage();
        return str_contains($message, 'Duplicate entry')
            || str_contains($message, 'UNIQUE constraint failed');
    }

    private function sameBusinessFields(object $existing, array $row): bool
    {
        // F-P-21-09: bytes_basis is a business field - it decides
        // whether enforcement counts these bytes at all (BASIS_RAW vs
        // BASIS_UNVERIFIED), so a replay diverging on it is a conflict
        // under the insertChunkStrict contract, not an identical replay.
        foreach (['user_id', 'node_id', 'collected_from', 'collected_to', 'bytes_up', 'bytes_down', 'bytes_basis', 'accounted_at'] as $field) {
            if ((int) $existing->{$field} !== (int) $row[$field]) {
                return false;
            }
        }
        return (string) $existing->batch_identity === (string) $row['batch_identity'];
    }
}

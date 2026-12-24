<?php

namespace App\Services\Log3;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema as DatabaseSchema;

class RetentionPurge
{
    /**
     * LOG-3-owned per-user record stores purged by age, keyed by table with
     * the UTC timestamp column that ages the record. Evidence slices/rows are
     * handled separately below (ceiling force-expiry via log3:cleanup), and
     * the LOG-2 forensic stores already run a stricter 3-day retention in
     * App\Services\Log1\Retention, so they are not touched here.
     */
    private const STORES = [
        'log3_ambiguous_entries' => 'created_at',
        'log3_signal_events' => 'window_start_utc',
    ];

    public function days(): int
    {
        // F-P-23-10: a destructive job must fail loudly on an illegal retention
        // value instead of silently clamping it to a near-total 1-day purge.
        $days = (int) config('log3.retention_days', 7);
        if ($days < 1) {
            throw new \InvalidArgumentException("log3.retention_days must be >= 1, got {$days}.");
        }

        return $days;
    }

    public function cutoff(CarbonImmutable $now, ?int $days = null): CarbonImmutable
    {
        return $now->subDays($days ?? $this->days());
    }

    /**
     * Delete every LOG-3 per-user record older than the retention window.
     * A record exactly at the cutoff is exactly retention_days old and is
     * kept; anything strictly older is deleted. Idempotent: a second run
     * over the same state deletes nothing. Every run writes one audit row
     * to log3_access_audit with per-store counts and the cutoff.
     */
    public function purge(CarbonImmutable $now, ?int $days = null, ?callable $output = null): array
    {
        if ($days !== null && $days < 1) {
            throw new \InvalidArgumentException("retention days must be >= 1, got {$days}.");
        }
        $days = $days ?? $this->days();
        $cutoff = $this->cutoff($now, $days);
        $cutoffString = $cutoff->toDateTimeString();
        $batch = max(100, (int) config('log3.retention_batch', 5000));
        $result = [
            'retention_days' => $days,
            'cutoff_utc' => $cutoffString,
            'deleted' => [],
            'evidence_force_expired_slices' => 0,
            'evidence_rows_under_expired' => 0,
            'reconcile' => null,
        ];

        foreach (self::STORES as $table => $column) {
            $deleted = 0;
            if (DatabaseSchema::hasTable($table)) {
                $deleted = $this->deleteInBatches($table, $column, $cutoffString, $batch);
            }
            $result['deleted'][$table] = $deleted;
            if ($output) {
                $output("{$table} cutoff={$cutoffString} deleted={$deleted}");
            }
        }

        // Freeze commands are pull metadata that names the pulled users.
        // Purge a command only once its window is beyond retention AND no
        // live evidence slice produced by it still exists; a surviving slice
        // means the pull is still inside its own evidence lifecycle. A
        // soft-deleted slice (workbench deleteSlice) no longer holds any
        // evidence, so it must not keep the command alive: the guard only
        // counts slices with deleted_at null, matching forceExpireEvidence.
        $deleted = 0;
        if (DatabaseSchema::hasTable('log3_freeze_commands')) {
            $deleted = $this->deleteInBatches('log3_freeze_commands', 'window_end_utc', $cutoffString, $batch,
                function ($query) {
                    $query->whereNotExists(function ($sub) {
                        $sub->selectRaw('1')->from('log3_evidence_slices')
                            ->whereColumn('log3_evidence_slices.command_id', 'log3_freeze_commands.id')
                            ->whereNull('log3_evidence_slices.deleted_at');
                    });
                });
        }
        $result['deleted']['log3_freeze_commands'] = $deleted;
        if ($output) {
            $output("log3_freeze_commands cutoff={$cutoffString} deleted={$deleted}");
        }

        // Evidence ceiling: slices normally die via expires_at (receipt +
        // log3.evidence_ttl_hours) and log3:cleanup. A slice whose record
        // window already ended before the cutoff must never outlive the
        // retention ceiling (e.g. after a manual expiry extension), so
        // force its expiry to now and let the audited cleanup remove the
        // rows and the slice itself.
        if (DatabaseSchema::hasTable('log3_evidence_slices')) {
            [$expired, $rows] = $this->forceExpireEvidence($now, $cutoffString, $batch);
            $result['evidence_force_expired_slices'] = $expired;
            $result['evidence_rows_under_expired'] = $rows;
            if ($output) {
                $output("log3_evidence_slices force_expired={$expired} rows_under_expired={$rows}");
            }
        }

        // BrowseLog (design v2 SS7): same retention key, same round.
        // Order is load-bearing: facts first, then the ingest ledger
        // with a cutoff a further 24h back (a late re-push or repair
        // re-export must still find its fingerprint row, or it would
        // double-apply), then orphan destinations, then stale staging.
        $reconcileError = null;
        if (DatabaseSchema::hasTable('browse_facts')) {
            $browse = $this->purgeBrowse($now, $cutoff, $batch, $output);
            $result['deleted'] += $browse['deleted'];
            try {
                $result['reconcile'] = app(BrowseReconcile::class)
                    ->reconcile($now, $browse['stage_orphans']);
            } catch (\Throwable $e) {
                // The deletions above have already happened. A reconcile
                // failure must not skip the audit row: record the failure,
                // audit and log first, then rethrow so the caller still
                // sees the run as failed.
                $reconcileError = $e;
                $result['reconcile_error'] = $e->getMessage();
            }
        }

        $this->audit($now, $result);

        Log::info('LOG3 retention purge', [
            'event' => 'log3.retention.purge',
            'retention_days' => $days,
            'cutoff_utc' => $cutoffString,
            'deleted' => $result['deleted'],
            'evidence_force_expired_slices' => $result['evidence_force_expired_slices'],
            'evidence_rows_under_expired' => $result['evidence_rows_under_expired'],
            'reconcile_gap_count' => $result['reconcile']['gap_count'] ?? null,
            'reconcile_error' => $result['reconcile_error'] ?? null,
        ]);

        if ($reconcileError) {
            throw $reconcileError;
        }

        return $result;
    }

    private function deleteInBatches(string $table, string $column, string $cutoffString, int $batch, ?callable $scope = null): int
    {
        $deleted = 0;
        while (true) {
            $query = DB::table($table)->where($column, '<', $cutoffString);
            if ($scope) {
                $scope($query);
            }
            $ids = $query->orderBy('id')->limit($batch)->pluck('id');
            if ($ids->isEmpty()) {
                break;
            }
            // Re-apply the selection scope to the delete itself: a guard
            // evaluated only at selection time (e.g. "no live evidence
            // slice") can be invalidated by a concurrent insert between
            // selection and deletion, so the delete must re-check it.
            $delete = DB::table($table)->whereIn('id', $ids);
            if ($scope) {
                $scope($delete);
            }
            $deleted += $delete->delete();
            if ($ids->count() < $batch) {
                break;
            }
        }

        return $deleted;
    }

    private function forceExpireEvidence(CarbonImmutable $now, string $cutoffString, int $batch): array
    {
        $expired = 0;
        $rows = 0;
        $nowString = $now->toDateTimeString();
        while (true) {
            $slices = DB::table('log3_evidence_slices')
                ->where('window_end_utc', '<', $cutoffString)
                ->whereNull('deleted_at')
                ->where(function ($query) use ($nowString) {
                    $query->whereNull('expires_at')->orWhere('expires_at', '>', $nowString);
                })
                ->orderBy('id')->limit($batch)->get(['id', 'row_count']);
            if ($slices->isEmpty()) {
                break;
            }
            DB::table('log3_evidence_slices')->whereIn('id', $slices->pluck('id'))
                ->update(['expires_at' => $nowString]);
            $expired += $slices->count();
            $rows += (int) $slices->sum('row_count');
            if ($slices->count() < $batch) {
                break;
            }
        }

        return [$expired, $rows];
    }

    /**
     * BrowseLog purge (design v2 SS7). browse_facts is keyed by hour
     * bucket, so deletion walks whole expired hours (bounded per round
     * iteration); the ingest ledger follows with its own wider cutoff;
     * destinations left unreferenced after the fact sweep are removed;
     * staging sessions that never completed within 72h are orphans.
     *
     * @return array{deleted: array<string,int>, stage_orphans: list<array{node_id:int, hour_ts:int}>}
     */
    private function purgeBrowse(CarbonImmutable $now, CarbonImmutable $cutoff, int $batch, ?callable $output): array
    {
        $cutoffEpoch = $cutoff->timestamp;
        $deleted = [
            'browse_facts' => 0,
            'browse_ingest_log' => 0,
            'browse_dests' => 0,
            'browse_stage_rows' => 0,
            'browse_stage_parts' => 0,
        ];

        while (true) {
            $hours = DB::table('browse_facts')->where('hour_ts', '<', $cutoffEpoch)
                ->distinct()->orderBy('hour_ts')->limit(24)->pluck('hour_ts');
            if ($hours->isEmpty()) {
                break;
            }
            foreach ($hours as $hour) {
                $deleted['browse_facts'] += DB::table('browse_facts')
                    ->where('hour_ts', (int) $hour)->delete();
            }
        }
        if ($output) {
            $output("browse_facts cutoff_epoch={$cutoffEpoch} deleted={$deleted['browse_facts']}");
        }

        // The fingerprint ledger outlives its facts by a further 24h so
        // a late duplicate/repair re-push still dedupes (SS7 order rule).
        $ledgerCutoff = $cutoffEpoch - 86400;
        while (true) {
            $tuples = DB::table('browse_ingest_log')->where('hour_ts', '<', $ledgerCutoff)
                ->orderBy('hour_ts')->limit($batch)->get(['node_id', 'hour_ts']);
            if ($tuples->isEmpty()) {
                break;
            }
            foreach ($tuples->chunk(500) as $chunk) {
                $deleted['browse_ingest_log'] += DB::table('browse_ingest_log')
                    ->where(function ($query) use ($chunk): void {
                        foreach ($chunk as $tuple) {
                            $query->orWhere(function ($inner) use ($tuple): void {
                                $inner->where('node_id', (int) $tuple->node_id)
                                    ->where('hour_ts', (int) $tuple->hour_ts);
                            });
                        }
                    })->delete();
            }
            if ($tuples->count() < $batch) {
                break;
            }
        }
        if ($output) {
            $output("browse_ingest_log cutoff_epoch={$ledgerCutoff} deleted={$deleted['browse_ingest_log']}");
        }

        // Orphan destinations (safe only because ingest applies the
        // dictionary row and its first fact row in one transaction).
        while (true) {
            $ids = DB::table('browse_dests')
                ->leftJoin('browse_facts', 'browse_facts.dest_id', '=', 'browse_dests.id')
                ->whereNull('browse_facts.dest_id')
                ->limit($batch)->pluck('browse_dests.id');
            if ($ids->isEmpty()) {
                break;
            }
            // F-P-23-08: re-check the orphan guard inside the DELETE itself so a
            // fact inserted after selection cannot lose its destination row.
            $deleted['browse_dests'] += DB::table('browse_dests')->whereIn('id', $ids)
                ->whereNotExists(function ($sub): void {
                    $sub->selectRaw('1')->from('browse_facts')
                        ->whereColumn('browse_facts.dest_id', 'browse_dests.id');
                })->delete();
            if ($ids->count() < $batch) {
                break;
            }
        }
        if ($output) {
            $output("browse_dests orphans deleted={$deleted['browse_dests']}");
        }

        // Staging orphans: parts that never assembled within 72h.
        // F-P-23-11: walk orphan keys in $batch-sized rounds like every other
        // section instead of loading the whole orphan set at once.
        $stageOrphans = [];
        $stageThreshold = $now->timestamp - 72 * 3600;
        while (true) {
            $orphanKeys = DB::table('browse_stage_parts')->where('received_at', '<', $stageThreshold)
                ->distinct()->orderBy('node_id')->orderBy('hour_ts')->limit($batch)->get(['node_id', 'hour_ts']);
            if ($orphanKeys->isEmpty()) {
                break;
            }
            foreach ($orphanKeys as $key) {
                $stageOrphans[] = ['node_id' => (int) $key->node_id, 'hour_ts' => (int) $key->hour_ts];
                $deleted['browse_stage_rows'] += DB::table('browse_stage_rows')
                    ->where('node_id', (int) $key->node_id)->where('hour_ts', (int) $key->hour_ts)->delete();
                $deleted['browse_stage_parts'] += DB::table('browse_stage_parts')
                    ->where('node_id', (int) $key->node_id)->where('hour_ts', (int) $key->hour_ts)->delete();
            }
            if ($orphanKeys->count() < $batch) {
                break;
            }
        }
        if ($output) {
            $output("browse_stage orphans=" . count($stageOrphans)
                . " rows={$deleted['browse_stage_rows']} parts={$deleted['browse_stage_parts']}");
        }

        return ['deleted' => $deleted, 'stage_orphans' => $stageOrphans];
    }

    private function audit(CarbonImmutable $now, array $result): void
    {
        if (!DatabaseSchema::hasTable('log3_access_audit')) {
            return;
        }
        // The audit action enum (migration 000003) has no retention-specific
        // value; 'cleanup' is its automatic-removal action, and actor_id
        // namespaces this purge from the slice cleanup in log3:cleanup.
        DB::table('log3_access_audit')->insert([
            'actor_type' => 'system',
            'actor_id' => 'log3:purge-retention',
            'action' => 'cleanup',
            'target_type' => 'retention',
            'target_id' => $result['cutoff_utc'],
            'scope' => json_encode([
                'retention_days' => $result['retention_days'],
                'cutoff_utc' => $result['cutoff_utc'],
                'deleted' => $result['deleted'],
                'evidence_force_expired_slices' => $result['evidence_force_expired_slices'],
                'evidence_rows_under_expired' => $result['evidence_rows_under_expired'],
                'reconcile' => $result['reconcile'] ?? null,
                'reconcile_error' => $result['reconcile_error'] ?? null,
            ], JSON_THROW_ON_ERROR),
            'reason' => "Automatic retention purge (max {$result['retention_days']} days)",
            'created_at' => $now->toDateTimeString(),
        ]);
    }
}

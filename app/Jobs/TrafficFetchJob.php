<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\TrafficBatchGuard;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TrafficFetchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    protected $data;
    protected $server;
    protected $protocol;
    protected $timestamp;
    protected $batchHash;
    protected $batchId;
    protected $contentHash;
    protected $collectedFrom;
    protected $collectedTo;
    // SB-AUD-022: retries are safe now — the batch claim inside the
    // transaction makes processing idempotent, so a failed attempt can
    // be retried instead of silently dropping or double-counting.
    public $tries = 3;
    public $timeout = 20;

    public function backoff(): array
    {
        return [1, 5, 10];
    }

    public function __construct(array $server, array $data, $protocol, int $timestamp, ?string $batchHash = null, ?string $batchId = null, ?string $contentHash = null, ?int $collectedFrom = null, ?int $collectedTo = null)
    {
        $this->onQueue('traffic_fetch');
        $this->server = $server;
        $this->data = $data;
        $this->protocol = $protocol;
        $this->timestamp = $timestamp;
        $this->batchHash = $batchHash;
        $this->batchId = $batchId;
        $this->contentHash = $contentHash;
        $this->collectedFrom = $collectedFrom;
        $this->collectedTo = $collectedTo;
    }

    public function handle(): void
    {
        $data = $this->data;
        // Canonical lock order so concurrent batches touching the same
        // users queue on the row locks instead of deadlocking.
        ksort($data);
        $userIds = array_keys($data);

        DB::transaction(function () use ($data, $userIds) {
            if (!TrafficBatchGuard::claimForProcessor(
                $this->batchHash,
                (int) ($this->server['id'] ?? 0),
                TrafficBatchGuard::PROCESSOR_FETCH,
                $this->batchId,
                $this->contentHash
            )) {
                return false;
            }

            // SB-TA-004: period attribution. A batch whose collection
            // window closed at or before the user's last traffic reset
            // belongs to the previous quota period and must not charge
            // the new one — regardless of when this job happens to run.
            // A window straddling the reset cannot be split (deltas are
            // window aggregates), so it is charged whole to the current
            // period and logged; see the batch-2 lab report.
            //
            // SB-TA-B02: the attribution decision and the u/d updates
            // happen in THIS transaction, and last_reset_at is re-read
            // here under lockForUpdate — never from a value read
            // earlier without a lock. The previous implementation
            // plucked last_reset_at with a plain select: a reset that
            // committed after that read but before the increments was
            // invisible to the decision, and the old period's traffic
            // landed in the new period. With the rows locked (in
            // ascending id order — the same order this job and
            // TrafficResetService::performReset serialize on), a
            // concurrent reset either commits before this read (and is
            // seen) or waits until this transaction commits (and then
            // resets the counters including this batch's charge). Both
            // orders are correct.
            $inbox = null;
            if ($this->batchId !== null && $this->batchHash !== null && Schema::hasTable('suzu_gov_applied_batches')) {
                $inbox = DB::table('suzu_traffic_batches')
                    ->where('batch_hash', $this->batchHash)
                    ->where('processor', TrafficBatchGuard::PROCESSOR_INBOX)
                    ->first(['receipt_hash']);
            }
            $captureApplied = $inbox !== null;

            $before = collect();
            if (($captureApplied || $this->collectedTo !== null) && !empty($userIds)) {
                $columns = $captureApplied ? ['id', 'last_reset_at', 'u', 'd'] : ['id', 'last_reset_at'];
                $before = User::whereIn('id', $userIds)->orderBy('id')->lockForUpdate()->get($columns)->keyBy('id');
            }

            $skipUids = [];
            if ($this->collectedTo !== null && !empty($userIds)) {
                foreach ($userIds as $uid) {
                    $resetAt = (int) ($before->get($uid)->last_reset_at ?? 0);
                    if ($resetAt > 0 && $this->collectedTo <= $resetAt) {
                        $skipUids[] = $uid;
                    } elseif ($resetAt > 0 && $this->collectedFrom !== null && $this->collectedFrom < $resetAt) {
                        \Illuminate\Support\Facades\Log::info('traffic batch straddles user reset; charged to current period', [
                            'server_id' => (int) ($this->server['id'] ?? 0),
                            'batch_id' => $this->batchId,
                            'user_id' => $uid,
                            'reset_at' => $resetAt,
                        ]);
                    }
                }
                if (!empty($skipUids)) {
                    \Illuminate\Support\Facades\Log::info('traffic batch belongs to previous quota period; skipped', [
                        'server_id' => (int) ($this->server['id'] ?? 0),
                        'batch_id' => $this->batchId,
                        'user_ids' => $skipUids,
                        'collected_to' => $this->collectedTo,
                    ]);
                }
            }

            $appliedIds = [];
            foreach ($data as $uid => $v) {
                if (in_array($uid, $skipUids, true) || ($captureApplied && !$before->has($uid))) {
                    continue;
                }
                User::where('id', $uid)
                    ->incrementEach(
                        [
                            // R2-P3-056 (F-P-12-21): truncate to int like
                            // StatUserJob does, so the booked counters and
                            // the statistics side share one rounding rule
                            // instead of drifting by fractional amounts
                            // depending on the driver's float handling.
                            'u' => intval($v[0] * $this->server['rate']),
                            'd' => intval($v[1] * $this->server['rate']),
                        ],
                        ['t' => time()]
                    );
                if ($captureApplied) {
                    $appliedIds[] = $uid;
                }
            }

            if ($captureApplied) {
                // Read back the counters under the same locks to preserve
                // the database's integer accounting and the node rate.
                $applied = [];
                $afterRows = User::whereIn('id', $appliedIds)->orderBy('id')->lockForUpdate()->get(['id', 'u', 'd']);
                foreach ($afterRows as $after) {
                    $previous = $before->get($after->id);
                    $applied[$after->id] = [
                        (int) $after->u - (int) $previous->u,
                        (int) $after->d - (int) $previous->d,
                    ];
                }
                DB::table('suzu_gov_applied_batches')->insert([
                    'batch_identity' => $this->batchHash,
                    'receipt_hash' => $inbox->receipt_hash,
                    'node_id' => (int) ($this->server['id'] ?? 0),
                    'collected_from' => $this->collectedFrom,
                    'collected_to' => $this->collectedTo ?? $this->timestamp,
                    // G0-R1 (GPT M-01): the fact of accounting is certified
                    // HERE, inside the accounting transaction. This row only
                    // exists if the counter updates and the fetch claim
                    // commit with it, so a non-null accounted_at means the
                    // usage really was booked — regardless of whether the
                    // statistics processors later complete or the inbox row
                    // ends UNRECOVERABLE. Governance eligibility must never
                    // depend on statistics completion again.
                    'accounted_at' => time(),
                    'applied_deltas' => json_encode($applied, JSON_THROW_ON_ERROR),
                ]);
            }

            // SB-TA-006: the over-quota check event is persisted HERE,
            // inside the quota transaction. The previous shape wrote
            // the user ids to a Redis set only after this transaction
            // committed; a failed write (or a worker dying in between)
            // lost the signal permanently, because a retry of this job
            // short-circuits on the batch claim above and never
            // re-attempted the write. Inside the transaction the event
            // exists exactly when the increments exist.
            // R2-P3-056 (F-P-12-22): only users actually charged in this
            // transaction belong in the over-quota check set. Previously
            // every id in the batch was recorded — including previous-
            // period skips and (under captureApplied) ids with no user
            // row — so the check set disagreed with the booked set.
            $chargedIds = array_values(array_filter($userIds, function ($uid) use ($skipUids, $captureApplied, $before) {
                if (in_array($uid, $skipUids, true)) {
                    return false;
                }
                if ($captureApplied && !$before->has($uid)) {
                    return false;
                }
                return true;
            }));
            if (!empty($chargedIds)) {
                \App\Models\TrafficPendingCheck::recordForUsers($chargedIds);
            }

            return true;
        });

        if ($this->batchId !== null) {
            // SB-TA-B01: this processor's claim is committed; flip the
            // durable inbox row to 'processed' if the other two
            // processors have claimed the batch as well.
            TrafficBatchGuard::noteBatchProcessed($this->batchHash, (int) ($this->server['id'] ?? 0));
        }
    }
}

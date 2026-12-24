<?php


namespace App\Jobs;

use App\Models\StatUser;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StatUserJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected array $data;
    protected array $server;
    protected string $protocol;
    protected string $recordType;
    protected ?string $batchHash;
    protected ?string $batchId;
    protected ?string $contentHash;
    protected ?int $timestamp;

    public $tries = 3;
    public $timeout = 60;
    public $maxExceptions = 3;

    /**
     * R2-P3-056 (F-P-12-20): the server rate with an explicit default.
     * Every stat path below read the rate bare; a server
     * array without a rate key failed the whole batch (rollback, retries
     * exhausted, the batch's user stats lost). A missing rate now means
     * the unscaled rate 1 — the same meaning as a rate of 1 in the
     * counters — and the gap is logged so it stays visible.
     */
    protected function serverRate(): float
    {
        $rate = $this->server['rate'] ?? null;
        if ($rate === null) {
            Log::warning('StatUserJob: server rate missing, defaulting to 1', [
                'server_id' => (int) ($this->server['id'] ?? 0),
            ]);
            return 1.0;
        }
        return (float) $rate;
    }

    /**
     * Calculate the number of seconds to wait before retrying the job.
     */
    public function backoff(): array
    {
        return [1, 5, 10];
    }

    /**
     * Create a new job instance.
     */
    public function __construct(array $server, array $data, string $protocol, string $recordType = 'd', ?string $batchHash = null, ?string $batchId = null, ?string $contentHash = null, ?int $timestamp = null)
    {
        $this->onQueue('stat');
        $this->data = $data;
        $this->server = $server;
        $this->protocol = $protocol;
        $this->recordType = $recordType;
        $this->batchHash = $batchHash;
        $this->batchId = $batchId;
        $this->contentHash = $contentHash;
        $this->timestamp = $timestamp;
    }

    public function handle(): void
    {
        // SB-TA-007: the stat bucket is derived from the batch's
        // receipt timestamp (the same immutable value the dispatcher
        // hands to StatServerJob and TrafficFetchJob), never from this
        // worker's execution clock. Previously a batch received before
        // midnight but executed after it landed in the next day's
        // bucket — and the user/server pair could even split across
        // days when only one of the two jobs crossed midnight.
        $bucketTs = $this->timestamp ?? time();
        $recordAt = $this->recordType === 'm'
            ? strtotime(date('Y-m-01', $bucketTs))
            : strtotime(date('Y-m-d', $bucketTs));

        // SB-AUD-022: the whole chunk runs in one transaction together
        // with the batch claim. Previously each user's upsert committed
        // independently, so a retry after a mid-chunk failure re-added
        // the users that had already been written (double counting);
        // now a failure rolls back everything including the claim and
        // the retry counts the batch exactly once.
        DB::transaction(function () use ($recordAt) {
            if (!\App\Services\TrafficBatchGuard::claimForProcessor(
                $this->batchHash,
                (int) ($this->server['id'] ?? 0),
                \App\Services\TrafficBatchGuard::PROCESSOR_STAT_USER,
                $this->batchId,
                $this->contentHash
            )) {
                return;
            }

            foreach ($this->data as $uid => $v) {
                try {
                    $this->processUserStat($uid, $v, $recordAt);
                } catch (\Exception $e) {
                    Log::error('StatUserJob failed for user ' . $uid . ': ' . $e->getMessage());
                    throw $e;
                }
                // PATCH 08: mirror browser-plugin (type=http) node traffic into v2_stat_plugin
                if (($this->server['type'] ?? null) === 'http') {
                    try {
                        $this->processPluginStat((int) $uid, $v, $recordAt);
                    } catch (\Exception $e) {
                        // R2-P3-056 (F-P-12-19): the mirror write is part
                        // of this batch's accounting. Swallowing its
                        // failure while the outer transaction committed
                        // and the batch was marked processed left
                        // v2_stat_plugin permanently missing this batch
                        // with no retry or compensation. Rethrow so the
                        // whole chunk (claim included) rolls back and the
                        // job retry re-runs the batch exactly once.
                        Log::error('StatPlugin mirror failed for user ' . $uid . ': ' . $e->getMessage());
                        throw $e;
                    }
                }
            }
        });

        if ($this->batchId !== null) {
            // SB-TA-B01: see TrafficFetchJob — inbox completion tracking.
            \App\Services\TrafficBatchGuard::noteBatchProcessed($this->batchHash, (int) ($this->server['id'] ?? 0));
        }
    }

    protected function processPluginStat(int $uid, array $v, int $recordAt): void
    {
        DB::table('v2_stat_plugin')->upsert(
            [
                'user_id' => $uid,
                'server_id' => (int) ($this->server['id'] ?? 0),
                'record_at' => $recordAt,
                'record_type' => $this->recordType,
                'u' => intval($v[0] * $this->serverRate()),
                'd' => intval($v[1] * $this->serverRate()),
                'created_at' => time(),
                'updated_at' => time(),
            ],
            ['user_id', 'server_id', 'record_at', 'record_type'],
            [
                'u' => DB::raw("u + VALUES(u)"),
                'd' => DB::raw("d + VALUES(d)"),
                'updated_at' => time(),
            ]
        );
    }

    protected function processUserStat(int $uid, array $v, int $recordAt): void
    {
        $driver = config('database.default');
        if ($driver === 'sqlite') {
            $this->processUserStatForSqlite($uid, $v, $recordAt);
        } elseif ($driver === 'pgsql') {
            $this->processUserStatForPostgres($uid, $v, $recordAt);
        } else {
            $this->processUserStatForOtherDatabases($uid, $v, $recordAt);
        }
    }

    protected function processUserStatForSqlite(int $uid, array $v, int $recordAt): void
    {
        DB::transaction(function () use ($uid, $v, $recordAt) {
            $existingRecord = StatUser::where([
                'user_id' => $uid,
                'server_rate' => $this->serverRate(),
                'record_at' => $recordAt,
                'record_type' => $this->recordType,
            ])->first();

            if ($existingRecord) {
                $existingRecord->update([
                    'u' => $existingRecord->u + intval($v[0] * $this->serverRate()),
                    'd' => $existingRecord->d + intval($v[1] * $this->serverRate()),
                    'updated_at' => time(),
                ]);
            } else {
                StatUser::create([
                    'user_id' => $uid,
                    'server_rate' => $this->serverRate(),
                    'record_at' => $recordAt,
                    'record_type' => $this->recordType,
                    'u' => intval($v[0] * $this->serverRate()),
                    'd' => intval($v[1] * $this->serverRate()),
                    'created_at' => time(),
                    'updated_at' => time(),
                ]);
            }
        }, 3);
    }

    protected function processUserStatForOtherDatabases(int $uid, array $v, int $recordAt): void
    {
        StatUser::upsert(
            [
                'user_id' => $uid,
                'server_rate' => $this->serverRate(),
                'record_at' => $recordAt,
                'record_type' => $this->recordType,
                'u' => intval($v[0] * $this->serverRate()),
                'd' => intval($v[1] * $this->serverRate()),
                'created_at' => time(),
                'updated_at' => time(),
            ],
            ['user_id', 'server_rate', 'record_at', 'record_type'],
            [
                'u' => DB::raw("u + VALUES(u)"),
                'd' => DB::raw("d + VALUES(d)"),
                'updated_at' => time(),
            ]
        );
    }

    /**
     * PostgreSQL upsert with arithmetic increments using ON CONFLICT ... DO UPDATE
     */
    protected function processUserStatForPostgres(int $uid, array $v, int $recordAt): void
    {
        $table = (new StatUser())->getTable();
        $now = time();
        $u = intval($v[0] * $this->serverRate());
        $d = intval($v[1] * $this->serverRate());

        $sql = "INSERT INTO {$table} (user_id, server_rate, record_at, record_type, u, d, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ON CONFLICT (user_id, server_rate, record_at, record_type)
                DO UPDATE SET
                    u = {$table}.u + EXCLUDED.u,
                    d = {$table}.d + EXCLUDED.d,
                    updated_at = EXCLUDED.updated_at";

        DB::statement($sql, [
            $uid,
            $this->serverRate(),
            $recordAt,
            $this->recordType,
            $u,
            $d,
            $now,
            $now,
        ]);
    }
}
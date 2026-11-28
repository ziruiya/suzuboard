<?php

namespace Tests\Feature\Traffic;

use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Jobs\TrafficFetchJob;
use App\Models\Server;
use App\Services\GovUsageProjector;
use App\Services\GovUsageService;
use App\Services\TrafficBatchGuard;
use App\Services\UserService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class GovUsageProjectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_projects_each_users_inbox_totals_and_is_idempotent(): void
    {
        $now = now()->timestamp;
        $alice = $this->user();
        $bob = $this->user();
        $one = $this->node();
        $two = $this->node();
        $this->receive($one, 'first', [$alice => [13, 21], $bob => [3, 7]], $now - 100);
        $this->receive($two, 'second', [$alice => [17, 31], $bob => [11, 9]], $now - 40);

        $expected = [];
        foreach ($this->inbox()->get() as $row) {
            $this->assertSame(TrafficBatchGuard::STATUS_PROCESSED, $row->status);
            foreach (json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR)['data'] as $uid => [$up, $down]) {
                $expected[$uid][] = [$up, $down];
            }
        }
        $this->artisan('suzu:gov-project')->assertSuccessful();
        foreach ($expected as $uid => $deltas) {
            $this->assertUsage($uid, $now, array_sum(array_column($deltas, 0)), array_sum(array_column($deltas, 1)), count($deltas));
        }
        $this->artisan('suzu:gov-usage', ['user_id' => $alice])
            ->expectsOutput('{"bytes_up":30,"bytes_down":52,"bytes_total":82,"event_count":2}')
            ->assertSuccessful();
        $booked = $this->eventFacts();
        $this->assertCount(4, $booked);
        $this->assertEqualsCanonicalizing([$one->id, $two->id], DB::table('suzu_gov_usage_events')->distinct()->pluck('node_id')->all());
        $this->artisan('suzu:gov-project')->assertSuccessful();
        $this->assertSame($booked, $this->eventFacts());
        $this->assertUsage($bob, $now, 14, 16, 2);
    }

    public function test_only_projects_actual_increments_and_recovers_a_rolled_back_late_batch(): void
    {
        $this->skipTriggerSavepointArtifactOnMysql();
        Queue::fake();
        $now = now()->timestamp;
        $alice = $this->user();
        $reset = $this->user($now - 20);
        $missing = 999999;
        $node = $this->node(2);
        $late = $this->receive($node, 'late', [$alice => [10, 20], $reset => [31, 32], $missing => [4, 5]], $now - 20);
        $newer = $this->receive($node, 'newer', [$alice => [1, 2]], $now - 10);

        // Run the statistics first so fetch would complete the inbox if
        // its transaction succeeded.
        $this->job(StatUserJob::class, 0)->handle();
        $this->job(StatServerJob::class, 0)->handle();
        $this->forceInsertFailure('suzu_gov_applied_batches', 'gov_reject_applied', 'forced accounting rollback');
        try {
            $this->job(TrafficFetchJob::class, 0)->handle();
            $this->fail('Expected accounting to roll back');
        } catch (QueryException $e) {
            $this->assertStringContainsString('forced accounting rollback', $e->getMessage());
        } finally {
            $this->dropInsertFailure('gov_reject_applied');
        }
        $this->assertSame(0, (int) DB::table('v2_user')->where('id', $alice)->value('u'));
        $this->assertDatabaseMissing('suzu_traffic_batches', ['batch_hash' => $late, 'processor' => TrafficBatchGuard::PROCESSOR_FETCH]);
        $this->assertDatabaseMissing('suzu_gov_applied_batches', ['batch_identity' => $late]);

        $this->job(TrafficFetchJob::class, 1)->handle();
        // G0-R1 (GPT M-01): accounting is certified inside the fetch
        // transaction, so the batch is governance-eligible immediately —
        // statistics completion is no longer a gate and must not delay or
        // erase booked usage.
        $newerApplied = DB::table('suzu_gov_applied_batches')->where('batch_identity', $newer)->first();
        $this->assertNotNull($newerApplied->accounted_at);
        $this->artisan('suzu:gov-project')->assertSuccessful();
        $this->assertUsage($alice, $now, 2, 4, 1);
        $this->assertSame(TrafficBatchGuard::STATUS_RECEIVED, $this->inbox()->where('batch_hash', $late)->value('status'));

        $this->job(TrafficFetchJob::class, 0)->handle();
        $completed = $this->inbox()->where('batch_hash', $late)->first();
        $this->assertSame(TrafficBatchGuard::STATUS_PROCESSED, $completed->status);
        $this->assertSame([10, 20], json_decode($completed->payload, true)['data'][$alice]);
        $this->artisan('suzu:gov-project')->assertSuccessful();
        $this->artisan('suzu:gov-project')->assertSuccessful();
        $this->assertUsage($alice, $now, 22, 44, 2);
        $this->assertUsage($reset, $now, 0, 0, 0);
        $this->assertUsage($missing, $now, 0, 0, 0);
        $lateAccountedAt = DB::table('suzu_gov_applied_batches')->where('batch_identity', $late)->value('accounted_at');
        $this->assertNotNull($lateAccountedAt);
        $this->assertDatabaseHas('suzu_gov_usage_events', [
            'batch_identity' => $late, 'accounted_at' => $lateAccountedAt,
            'user_id' => $alice, 'bytes_up' => 20, 'bytes_down' => 40,
        ]);
    }

    public function test_committed_accounting_survives_unrecoverable_and_converges(): void
    {
        Queue::fake();
        $now = now()->timestamp;
        $user = $this->user();
        $node = $this->node();
        $late = $this->receive($node, 'prior', [$user => [2, 3]], $now);
        $next = $this->receive($node, 'next', [$user => [5, 7]], $now);
        $isolated = $this->receive($node, 'isolated', [$user => [11, 13]], $now);
        for ($index = 0; $index < 3; $index++) {
            $this->job(TrafficFetchJob::class, $index)->handle();
        }
        // The isolated batch's accounting COMMITTED; only its statistics
        // processing failed, stranding the inbox row as UNRECOVERABLE.
        $this->inbox()->where('batch_hash', $isolated)->update(['status' => TrafficBatchGuard::STATUS_UNRECOVERABLE]);
        foreach ([1, 2] as $index) {
            $this->job(StatUserJob::class, $index)->handle();
            $this->job(StatServerJob::class, $index)->handle();
        }

        // G0-R1 (GPT M-01): booked usage must not disappear because the
        // statistics chain failed. All three batches project — including
        // the UNRECOVERABLE one and the low-ID 'prior' batch whose
        // statistics never ran at all.
        $this->artisan('suzu:gov-project')->assertSuccessful();
        $this->assertUsage($user, $now, 18, 23, 3);
        $this->assertDatabaseHas('suzu_gov_usage_events', ['batch_identity' => $isolated]);

        // G0-R1 (GPT M-03): abnormal sources converge. Once past the
        // retention window their events and sources are pruned like any
        // other batch; an isolated inbox row must not pin its applied
        // source (or the dedup records ResetLog protects for it) forever.
        app(GovUsageProjector::class)->run($now + GovUsageProjector::RETENTION_SECONDS + 60);
        $this->assertSame(0, DB::table('suzu_gov_usage_events')->count());
        $this->assertDatabaseMissing('suzu_gov_applied_batches', ['batch_identity' => $isolated]);
        $this->assertDatabaseMissing('suzu_gov_applied_batches', ['batch_identity' => $late]);
        $this->assertDatabaseMissing('suzu_gov_applied_batches', ['batch_identity' => $next]);
    }

    public function test_conflicting_existing_event_fails_loudly_and_rolls_back(): void
    {
        $now = now()->timestamp;
        $identity = hash('sha256', 'conflict-source');
        // A pre-existing event for the same (batch, user) with DIFFERENT
        // bytes: the truth layer is inconsistent, so projection must fail
        // loudly instead of silently skipping or overwriting (GPT M-02).
        DB::table('suzu_gov_usage_events')->insert([
            'user_id' => 42, 'node_id' => 1, 'batch_identity' => $identity,
            'collected_from' => $now - 10, 'collected_to' => $now,
            'bytes_up' => 3, 'bytes_down' => 999, 'accounted_at' => $now, 'projected_at' => $now,
        ]);
        $this->applied('conflict-source', $now, [42 => [3, 5]]);
        try {
            app(GovUsageProjector::class)->run($now);
            $this->fail('Expected conflicting event to abort projection');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('conflicting existing event', $e->getMessage());
        }
        $sourceId = DB::table('suzu_gov_applied_batches')->where('batch_identity', $identity)->value('id');
        $this->assertDatabaseMissing('suzu_gov_projected_batches', ['source_id' => $sourceId]);
        $this->assertSame(999, (int) DB::table('suzu_gov_usage_events')->where('batch_identity', $identity)->value('bytes_down'));
    }

    public function test_write_error_is_not_swallowed_and_source_stays_pending(): void
    {
        $this->skipTriggerSavepointArtifactOnMysql();
        $now = now()->timestamp;
        $this->applied('write-error', $now, [42 => [3, 5]]);
        $identity = hash('sha256', 'write-error');
        $this->forceInsertFailure('suzu_gov_usage_events', 'gov_reject_event');
        try {
            app(GovUsageProjector::class)->run($now);
            $this->fail('Expected write failure to abort projection');
        } catch (QueryException $e) {
            $this->assertStringContainsString('forced insert failure', $e->getMessage());
        } finally {
            $this->dropInsertFailure('gov_reject_event');
        }
        // No checkpoint was committed, so the source is still pending and
        // projects normally once the failure clears (GPT M-02).
        $sourceId = DB::table('suzu_gov_applied_batches')->where('batch_identity', $identity)->value('id');
        $this->assertDatabaseMissing('suzu_gov_projected_batches', ['source_id' => $sourceId]);
        $this->assertSame(0, DB::table('suzu_gov_usage_events')->count());
        $summary = app(GovUsageProjector::class)->run($now);
        $this->assertSame(1, $summary['inserted']);
        $this->assertUsage(42, $now, 3, 5, 1);
    }

    public function test_bounded_projection_resumes_after_cursor_and_checkpoint_loss(): void
    {
        $now = now()->timestamp;
        $limit = GovUsageProjector::MAX_BATCHES_PER_RUN;
        for ($index = 0; $index <= $limit; $index++) {
            $this->applied('batch-' . $index, $now, [42 => [3, 5]]);
        }
        $projector = app(GovUsageProjector::class);
        $this->assertSame($limit, $projector->run($now)['scanned']);
        $this->assertUsage(42, $now, 3 * $limit, 5 * $limit, $limit);

        DB::table('suzu_gov_projection_state')->delete();
        DB::table('suzu_gov_projected_batches')->delete();
        $this->assertSame(0, $projector->run($now)['inserted']);
        $this->assertSame(1, $projector->run($now)['inserted']);
        $this->assertUsage(42, $now, 3 * ($limit + 1), 5 * ($limit + 1), $limit + 1);

        $onceCompleted = $this->eventFacts();
        $this->artisan('suzu:gov-project', ['--rebuild' => true])->assertSuccessful();
        $this->assertSame($onceCompleted, $this->eventFacts());
    }

    public function test_window_boundaries_retention_timestamp_fallback_and_rebuild(): void
    {
        $now = now()->timestamp;
        $user = $this->user();
        $node = $this->node();
        $start = $now - GovUsageProjector::RETENTION_SECONDS;
        $fallback = $this->receive($node, 'fallback', [$user => [1, 3]], null);
        $receipt = $this->inbox()->where('batch_hash', $fallback)->first();
        $timestamp = json_decode($receipt->payload, true)['timestamp'];
        $this->assertDatabaseHas('suzu_gov_applied_batches', ['batch_identity' => $fallback, 'collected_to' => $timestamp]);
        // Keep the receipt-fallback event on the lower window boundary to
        // make the fixture independent of the suite's time of day.
        $asOf = $timestamp + 86400;
        $this->applied('first-inside', $asOf - 86399, [$user => [7, 11]]);
        $this->applied('upper-edge', $asOf, [$user => [13, 17]]);
        $this->applied('future', $asOf + 1, [$user => [19, 23]]);
        $this->applied('no-time', null, [$user => [100, 100]]);
        $this->applied('expire', $start, [$user => [99, 99]]);
        Log::spy();

        $projector = app(GovUsageProjector::class);
        $summary = $projector->run($now);
        $this->assertSame(1, $summary['missing_time']);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message) => str_contains($message, 'no collection or receipt timestamp'));
        $this->assertUsage($user, $asOf, 20, 28, 2);
        $this->assertSame(1, $projector->run($now + 1)['pruned_events']);
        $this->assertDatabaseMissing('suzu_gov_applied_batches', ['batch_identity' => hash('sha256', 'expire')]);

        DB::table('suzu_traffic_batches')->update(['created_at' => time() - 172801]);
        $this->artisan('reset:log')->assertSuccessful();
        $this->assertFalse($this->inbox()->exists());
        $this->assertDatabaseHas('suzu_traffic_batches', ['batch_hash' => $receipt->receipt_hash]);
        $this->assertDatabaseHas('suzu_traffic_batches', [
            'batch_hash' => $fallback, 'processor' => TrafficBatchGuard::PROCESSOR_FETCH,
        ]);
        $this->receive($node, 'fallback', [$user => [1, 3]], null);
        $this->assertFalse($this->inbox()->exists());
        $this->assertSame(1, (int) DB::table('v2_user')->where('id', $user)->value('u'));

        $expected = $this->eventFacts();
        $this->travelTo(now()->setTimestamp($now + 1));
        $this->artisan('suzu:gov-project', ['--rebuild' => true])->assertSuccessful();
        $this->assertSame($expected, $this->eventFacts());
        $this->assertUsage($user, $asOf, 20, 28, 2);

        $projector->run($asOf + GovUsageProjector::RETENTION_SECONDS + 2);
        $this->artisan('reset:log')->assertSuccessful();
        $this->assertDatabaseMissing('suzu_traffic_batches', ['batch_hash' => $receipt->receipt_hash]);
        $this->assertDatabaseMissing('suzu_traffic_batches', ['batch_hash' => $fallback]);
    }

    private function assertUsage(int $user, int $now, int $up, int $down, int $count): void
    {
        $this->assertSame(
            ['bytes_up' => $up, 'bytes_down' => $down, 'bytes_total' => $up + $down, 'event_count' => $count],
            app(GovUsageService::class)->rolling24Hours($user, $now),
        );
    }

    private function eventFacts(): array
    {
        return DB::table('suzu_gov_usage_events')->orderBy('batch_identity')->orderBy('user_id')
            ->get(['user_id', 'node_id', 'batch_identity', 'collected_from', 'collected_to', 'bytes_up', 'bytes_down', 'accounted_at'])
            ->map(fn ($row) => (array) $row)->all();
    }

    private function user(?int $resetAt = null): int
    {
        return DB::table('v2_user')->insertGetId([
            'email' => uniqid('gov-') . '@example.com',
            'password' => 'fixture',
            'uuid' => fake()->uuid(),
            'token' => bin2hex(random_bytes(16)),
            'last_reset_at' => $resetAt,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    private function node(int $rate = 1): Server
    {
        return Server::create([
            'name' => 'Governance fixture node',
            'type' => 'vless',
            'host' => 'gov.example.test',
            'port' => '443',
            'server_port' => 443,
            'group_ids' => [],
            'show' => 1,
            'enabled' => true,
            'rate' => $rate,
        ]);
    }

    private function inbox()
    {
        return DB::table('suzu_traffic_batches')->where('processor', TrafficBatchGuard::PROCESSOR_INBOX);
    }

    private function receive(Server $node, string $batchId, array $data, ?int $to): string
    {
        app(UserService::class)->trafficFetch($node, 'vless', $data, [
            'batch_id' => $batchId,
            'collected_from' => $to === null ? null : $to - 10,
            'collected_to' => $to,
        ]);
        return TrafficBatchGuard::keyForBatchId($node->id, $batchId, 0);
    }

    private function applied(string $key, ?int $to, array $data): void
    {
        DB::table('suzu_gov_applied_batches')->insert([
            'batch_identity' => hash('sha256', $key),
            'node_id' => 1,
            'collected_to' => $to,
            'accounted_at' => time(),
            'applied_deltas' => json_encode($data, JSON_THROW_ON_ERROR),
        ]);
    }

    private function skipTriggerSavepointArtifactOnMysql(): void
    {
        // On MySQL, a SIGNAL raised inside a trigger releases the
        // RefreshDatabase savepoints (SAVEPOINT transN does not exist),
        // which is a test-harness artifact, not product behavior: in
        // production these transactions run at level 1 with no outer
        // savepoint. The affected paths are verified on MySQL by the
        // standalone level-1 evidence run, and in full here on SQLite.
        if (DB::connection()->getDriverName() === 'mysql') {
            $this->markTestSkipped('MySQL RefreshDatabase savepoint artifact; covered by the level-1 MySQL evidence run.');
        }
    }

    private function forceInsertFailure(string $table, string $name, string $message = 'forced insert failure'): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            // Single-statement body: PDO cannot ship a BEGIN...END block
            // (its inner semicolons split the statement server-side).
            DB::unprepared("CREATE TRIGGER {$name} BEFORE INSERT ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}'");
        } else {
            DB::unprepared("CREATE TRIGGER {$name} BEFORE INSERT ON {$table} BEGIN SELECT RAISE(ABORT, '{$message}'); END");
        }
    }

    private function dropInsertFailure(string $name): void
    {
        DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
    }

    private function job(string $class, int $index): object
    {
        return Queue::pushed($class)->values()->get($index);
    }
}

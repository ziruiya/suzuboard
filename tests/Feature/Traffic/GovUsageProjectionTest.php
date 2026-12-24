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
use Illuminate\Support\Facades\Artisan;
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
        // F-TP-22-15: decode the JSON payload and assert each field, so
        // a legitimate serialization change (key order, spacing, extra
        // fields) does not produce a false failure.
        $exitCode = Artisan::call('suzu:gov-usage', ['user_id' => $alice]);
        $this->assertSame(0, $exitCode);
        $report = json_decode(trim(Artisan::output()), true);
        $this->assertSame(
            ['bytes_up' => 30, 'bytes_down' => 52, 'bytes_total' => 82, 'event_count' => 2],
            array_intersect_key($report ?? [], array_flip(['bytes_up', 'bytes_down', 'bytes_total', 'event_count']))
        );
        $booked = $this->eventFacts();
        $this->assertCount(4, $booked);
        $this->assertEqualsCanonicalizing([$one->id, $two->id], DB::table('suzu_gov_usage_events')->distinct()->pluck('node_id')->all());
        $this->artisan('suzu:gov-project')->assertSuccessful();
        $this->assertSame($booked, $this->eventFacts());
        $this->assertUsage($bob, $now, 14, 16, 2);
    }

    public function test_only_projects_actual_increments_and_recovers_a_rolled_back_late_batch(): void
    {
        $this->runAtProductionTransactionLevelOnMysql(
            fn () => $this->assertOnlyProjectsActualIncrementsAndRecoversARolledBackLateBatch()
        );
    }

    private function assertOnlyProjectsActualIncrementsAndRecoversARolledBackLateBatch(): void
    {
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
        $this->assertUsage($alice, $now, 1, 2, 1);
        $this->assertSame(TrafficBatchGuard::STATUS_RECEIVED, $this->inbox()->where('batch_hash', $late)->value('status'));

        $this->job(TrafficFetchJob::class, 0)->handle();
        $completed = $this->inbox()->where('batch_hash', $late)->first();
        $this->assertSame(TrafficBatchGuard::STATUS_PROCESSED, $completed->status);
        $this->assertSame([10, 20], json_decode($completed->payload, true)['data'][$alice]);
        $this->artisan('suzu:gov-project')->assertSuccessful();
        $this->artisan('suzu:gov-project')->assertSuccessful();
        $this->assertUsage($alice, $now, 11, 22, 2);
        $this->assertUsage($reset, $now, 0, 0, 0);
        $this->assertUsage($missing, $now, 0, 0, 0);
        $lateAccountedAt = DB::table('suzu_gov_applied_batches')->where('batch_identity', $late)->value('accounted_at');
        $this->assertNotNull($lateAccountedAt);
        $this->assertDatabaseHas('suzu_gov_usage_events', [
            'batch_identity' => $late, 'accounted_at' => $lateAccountedAt,
            'user_id' => $alice, 'bytes_up' => 10, 'bytes_down' => 20,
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

    public function test_conflicting_existing_event_is_dead_lettered_and_never_overwritten(): void
    {
        $now = now()->timestamp;
        $identity = hash('sha256', 'conflict-source');
        // A pre-existing event for the same (batch, user) with DIFFERENT
        // bytes: the truth layer is inconsistent, so the batch must never
        // be silently skipped or overwritten (GPT M-02). D-P1-16 changes
        // the failure mode: aborting the whole run let one such batch
        // poison the projection forever, so the batch is now quarantined
        // to the dead-letter table (with an error log) instead - still
        // loud, still never overwritten, but no longer blocking every
        // other batch. Write-path errors keep the abort contract (next
        // test).
        DB::table('suzu_gov_usage_events')->insert([
            'user_id' => 42, 'node_id' => 1, 'batch_identity' => $identity,
            'collected_from' => $now - 10, 'collected_to' => $now,
            'bytes_up' => 3, 'bytes_down' => 999, 'accounted_at' => $now, 'projected_at' => $now,
        ]);
        $this->applied('conflict-source', $now, [42 => [3, 5]]);
        $summary = app(GovUsageProjector::class)->run($now);
        $this->assertSame(1, $summary['dead_lettered']);
        $this->assertSame(0, $summary['inserted']);
        $sourceId = DB::table('suzu_gov_applied_batches')->where('batch_identity', $identity)->value('id');
        $this->assertDatabaseHas('suzu_gov_projection_dead_letters', ['source_id' => $sourceId]);
        $this->assertDatabaseHas('suzu_gov_projected_batches', ['source_id' => $sourceId]);
        $this->assertSame(999, (int) DB::table('suzu_gov_usage_events')->where('batch_identity', $identity)->value('bytes_down'));
        // Quarantined batches are never reselected.
        $this->assertSame(0, app(GovUsageProjector::class)->run($now)['scanned']);
    }

    public function test_write_error_is_not_swallowed_and_source_stays_pending(): void
    {
        $this->runAtProductionTransactionLevelOnMysql(
            fn () => $this->assertWriteErrorIsNotSwallowedAndSourceStaysPending()
        );
    }

    private function assertWriteErrorIsNotSwallowedAndSourceStaysPending(): void
    {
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
        // F-TP-22-17: at-least-once — the contract is that the missing-time
        // warning is emitted, not that the projector's internal call count
        // is exactly one; extra same-class warnings must not fail here.
        Log::shouldHaveReceived('warning')->atLeast()->once()->withArgs(fn ($message) => str_contains($message, 'no collection or receipt timestamp'));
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

    /** Rule v2: a rate-3 batch projects its real bytes, not the billed deltas. */
    public function test_projects_real_bytes_not_rate_multiplied_deltas(): void
    {
        $now = now()->timestamp;
        $user = $this->user();
        $node = $this->node(3);
        $this->receive($node, 'raw-1', [$user => [100, 200]], $now - 30);

        $summary = app(GovUsageProjector::class)->run($now);
        $this->assertSame(1, $summary['raw_projected']);
        $this->assertSame(0, $summary['raw_fallback']);
        // Billing still charges the multiplied amounts (300/600)...
        $this->assertSame(300, (int) DB::table('v2_user')->where('id', $user)->value('u'));
        $this->assertSame(600, (int) DB::table('v2_user')->where('id', $user)->value('d'));
        // ...but governance usage is the real traffic (100/200).
        $this->assertUsage($user, $now, 100, 200, 1);
        // Payload-sourced events are stamped verified-raw (R2, GPT M-02).
        $this->assertSame(GovUsageService::BASIS_RAW, (int) DB::table('suzu_gov_usage_events')->where('user_id', $user)->value('bytes_basis'));
        $this->assertSame(300, app(GovUsageService::class)->rolling24HoursVerified($user, $now)['bytes_total']);
    }

    /** Rule v2: without an inbox payload the projector falls back to the applied deltas. */
    public function test_batch_without_inbox_payload_falls_back_to_applied_deltas(): void
    {
        $now = now()->timestamp;
        $user = $this->user();
        $this->applied('orphan', $now - 30, [$user => [50, 60]]);

        $summary = app(GovUsageProjector::class)->run($now);
        $this->assertSame(0, $summary['raw_projected']);
        $this->assertSame(1, $summary['raw_fallback']);
        $this->assertUsage($user, $now, 50, 60, 1);
        // R2 (GPT M-02): fallback amounts stay on the books for reporting
        // but are stamped unverified, so the enforcement-grade total is 0.
        $this->assertSame(GovUsageService::BASIS_UNVERIFIED, (int) DB::table('suzu_gov_usage_events')->where('user_id', $user)->value('bytes_basis'));
        $this->assertSame(0, app(GovUsageService::class)->rolling24HoursVerified($user, $now)['bytes_total']);
    }

    /** Rule v2 backfill: multiplied events are rewritten to raw bytes in place, idempotently. */
    public function test_raw_backfill_rewrites_window_events_from_payload(): void
    {
        $now = now()->timestamp;
        $user = $this->user();
        $node = $this->node(2);
        $identity = $this->receive($node, 'backfill-1', [$user => [70, 30]], $now - 30);
        // Simulate a pre-v2 event: billed (multiplied) bytes in place.
        DB::table('suzu_gov_usage_events')->insert([
            'user_id' => $user, 'node_id' => $node->id, 'batch_identity' => $identity,
            'collected_from' => $now - 40, 'collected_to' => $now - 30,
            'bytes_up' => 140, 'bytes_down' => 60, 'accounted_at' => $now, 'projected_at' => $now,
        ]);

        $this->artisan('suzu:gov-raw-backfill', ['--hours' => 1])->assertSuccessful();
        $row = DB::table('suzu_gov_usage_events')->where('batch_identity', $identity)->first();
        $this->assertSame(70, (int) $row->bytes_up);
        $this->assertSame(30, (int) $row->bytes_down);
        // The rewrite also verifies the event for enforcement (R2, M-02).
        $this->assertSame(GovUsageService::BASIS_RAW, (int) $row->bytes_basis);
        // Second run is a no-op (values already raw).
        $this->artisan('suzu:gov-raw-backfill', ['--hours' => 1])->assertSuccessful();
        $row = DB::table('suzu_gov_usage_events')->where('batch_identity', $identity)->first();
        $this->assertSame(70, (int) $row->bytes_up);
        $this->assertSame(30, (int) $row->bytes_down);
    }

    /** R2/M-04: a user missing from the payload falls back (unverified); the batchmate present in it projects raw. */
    public function test_payload_missing_user_falls_back_while_batchmate_uses_raw(): void
    {
        $now = now()->timestamp;
        $userA = $this->user();
        $userB = $this->user();
        $node = $this->node(2);
        $identity = $this->receive($node, 'partial-1', [$userA => [10, 20]], $now - 30);
        // The accounting applied deltas also carry user B, whom the
        // payload never mentioned: B's membership stands (SB-TA-004) but
        // B's amounts are unverified.
        DB::table('suzu_gov_applied_batches')->where('batch_identity', $identity)
            ->update(['applied_deltas' => json_encode([$userA => [20, 40], $userB => [50, 60]], JSON_THROW_ON_ERROR)]);

        $summary = app(GovUsageProjector::class)->run($now);
        $this->assertSame(1, $summary['raw_projected']);
        $this->assertSame(1, $summary['raw_fallback']);
        $eventA = DB::table('suzu_gov_usage_events')->where('user_id', $userA)->first();
        $this->assertSame([10, 20, GovUsageService::BASIS_RAW], [(int) $eventA->bytes_up, (int) $eventA->bytes_down, (int) $eventA->bytes_basis]);
        $eventB = DB::table('suzu_gov_usage_events')->where('user_id', $userB)->first();
        $this->assertSame([50, 60, GovUsageService::BASIS_UNVERIFIED], [(int) $eventB->bytes_up, (int) $eventB->bytes_down, (int) $eventB->bytes_basis]);
    }

    /** R2/M-04: payload bytes of exactly zero are data, not a missing payload. */
    public function test_payload_zero_bytes_count_as_raw_not_fallback(): void
    {
        $now = now()->timestamp;
        $user = $this->user();
        DB::table('suzu_traffic_batches')->insert([
            'batch_hash' => hash('sha256', 'zero-key'), 'server_id' => 1,
            'processor' => TrafficBatchGuard::PROCESSOR_INBOX,
            'payload' => json_encode(['data' => [$user => [0, 0]]], JSON_THROW_ON_ERROR),
            'created_at' => $now,
        ]);
        $this->applied('zero-key', $now - 30, [$user => [0, 0]]);

        $summary = app(GovUsageProjector::class)->run($now);
        $this->assertSame(1, $summary['raw_projected']);
        $this->assertSame(0, $summary['raw_fallback']);
        $event = DB::table('suzu_gov_usage_events')->where('user_id', $user)->first();
        $this->assertSame(GovUsageService::BASIS_RAW, (int) $event->bytes_basis);
    }

    /** R2/M-04: a corrupt payload degrades to the counted fallback, never to an exception. */
    public function test_corrupt_payload_falls_back_without_error(): void
    {
        $now = now()->timestamp;
        $user = $this->user();
        DB::table('suzu_traffic_batches')->insert([
            'batch_hash' => hash('sha256', 'corrupt-key'), 'server_id' => 1,
            'processor' => TrafficBatchGuard::PROCESSOR_INBOX,
            'payload' => '{not-json',
            'created_at' => $now,
        ]);
        $this->applied('corrupt-key', $now - 30, [$user => [50, 60]]);

        $summary = app(GovUsageProjector::class)->run($now);
        $this->assertSame(0, $summary['raw_projected']);
        $this->assertSame(1, $summary['raw_fallback']);
        $event = DB::table('suzu_gov_usage_events')->where('user_id', $user)->first();
        $this->assertSame(GovUsageService::BASIS_UNVERIFIED, (int) $event->bytes_basis);
    }

    /** R2/M-04: a payload user with no applied delta gets no event (membership comes from accounting). */
    public function test_payload_extra_user_creates_no_event(): void
    {
        $now = now()->timestamp;
        $userA = $this->user();
        $userC = $this->user();
        DB::table('suzu_traffic_batches')->insert([
            'batch_hash' => hash('sha256', 'extra-key'), 'server_id' => 1,
            'processor' => TrafficBatchGuard::PROCESSOR_INBOX,
            'payload' => json_encode(['data' => [$userA => [10, 20], $userC => [999, 999]]], JSON_THROW_ON_ERROR),
            'created_at' => $now,
        ]);
        $this->applied('extra-key', $now - 30, [$userA => [10, 20]]);

        app(GovUsageProjector::class)->run($now);
        $this->assertSame(1, DB::table('suzu_gov_usage_events')->count());
        $this->assertDatabaseMissing('suzu_gov_usage_events', ['user_id' => $userC]);
    }

    /** R2/M-04: --dry-run performs zero writes (proven by query log over all write verbs, total row count and full snapshot, not just values). */
    public function test_backfill_dry_run_performs_no_writes(): void
    {
        $now = now()->timestamp;
        $user = $this->user();
        $node = $this->node(2);
        $identity = $this->receive($node, 'dryrun-1', [$user => [70, 30]], $now - 30);
        DB::table('suzu_gov_usage_events')->insert([
            'user_id' => $user, 'node_id' => $node->id, 'batch_identity' => $identity,
            'collected_from' => $now - 40, 'collected_to' => $now - 30,
            'bytes_up' => 140, 'bytes_down' => 60, 'accounted_at' => $now, 'projected_at' => $now,
        ]);

        $countBefore = DB::table('suzu_gov_usage_events')->count();
        $factsBefore = $this->eventFacts();
        $writes = $this->countEventWrites(function () {
            $this->artisan('suzu:gov-raw-backfill', ['--hours' => 1, '--dry-run' => true])->assertSuccessful();
        });
        // F-TP-22-18: the oracle must see every write verb (INSERT/DELETE/
        // REPLACE included), not only UPDATE, and the total row count plus
        // the full event snapshot must be unchanged — not just the target row.
        $this->assertSame(0, $writes);
        $this->assertSame($countBefore, DB::table('suzu_gov_usage_events')->count());
        $this->assertSame($factsBefore, $this->eventFacts());
        $row = DB::table('suzu_gov_usage_events')->where('batch_identity', $identity)->first();
        $this->assertSame([140, 60, GovUsageService::BASIS_UNVERIFIED], [(int) $row->bytes_up, (int) $row->bytes_down, (int) $row->bytes_basis]);
    }

    /** R2/M-04: once converged, a second backfill run executes no UPDATE at all. */
    public function test_backfill_second_run_executes_no_update(): void
    {
        $now = now()->timestamp;
        $user = $this->user();
        $node = $this->node(2);
        $identity = $this->receive($node, 'idem-1', [$user => [70, 30]], $now - 30);
        DB::table('suzu_gov_usage_events')->insert([
            'user_id' => $user, 'node_id' => $node->id, 'batch_identity' => $identity,
            'collected_from' => $now - 40, 'collected_to' => $now - 30,
            'bytes_up' => 140, 'bytes_down' => 60, 'accounted_at' => $now, 'projected_at' => $now,
        ]);

        $this->artisan('suzu:gov-raw-backfill', ['--hours' => 1])->assertSuccessful();
        $updates = $this->countEventUpdates(function () {
            $this->artisan('suzu:gov-raw-backfill', ['--hours' => 1])->assertSuccessful();
        });
        $this->assertSame(0, $updates);
    }

    /** R2/M-04: events outside the backfill window are left byte-for-byte untouched. */
    public function test_backfill_ignores_events_outside_the_window(): void
    {
        $now = now()->timestamp;
        $user = $this->user();
        $node = $this->node(2);
        $old = $now - 49 * 3600;
        $identity = $this->receive($node, 'old-1', [$user => [70, 30]], $old);
        DB::table('suzu_gov_usage_events')->insert([
            'user_id' => $user, 'node_id' => $node->id, 'batch_identity' => $identity,
            'collected_from' => $old - 10, 'collected_to' => $old,
            'bytes_up' => 140, 'bytes_down' => 60, 'accounted_at' => $now, 'projected_at' => $now,
        ]);

        $this->artisan('suzu:gov-raw-backfill', ['--hours' => 48])->assertSuccessful();
        $row = DB::table('suzu_gov_usage_events')->where('batch_identity', $identity)->first();
        $this->assertSame([140, 60, GovUsageService::BASIS_UNVERIFIED], [(int) $row->bytes_up, (int) $row->bytes_down, (int) $row->bytes_basis]);
    }

    /** R2/M-04: amounts already equal to the payload only gain the verified stamp. */
    public function test_backfill_stamps_verified_when_amounts_already_raw(): void
    {
        $now = now()->timestamp;
        $user = $this->user();
        $node = $this->node(2);
        $identity = $this->receive($node, 'stamp-1', [$user => [70, 30]], $now - 30);
        DB::table('suzu_gov_usage_events')->insert([
            'user_id' => $user, 'node_id' => $node->id, 'batch_identity' => $identity,
            'collected_from' => $now - 40, 'collected_to' => $now - 30,
            'bytes_up' => 70, 'bytes_down' => 30, 'accounted_at' => $now, 'projected_at' => $now,
        ]);

        Artisan::call('suzu:gov-raw-backfill', ['--hours' => 1]);
        $report = json_decode(trim(Artisan::output()), true);
        $this->assertSame(0, $report['updated']);
        $this->assertSame(1, $report['verified']);
        $row = DB::table('suzu_gov_usage_events')->where('batch_identity', $identity)->first();
        $this->assertSame(GovUsageService::BASIS_RAW, (int) $row->bytes_basis);
    }

    /** R2/M-04: an interrupted backfill (half the events already rewritten) converges on re-run. */
    public function test_backfill_converges_a_partially_rewritten_window(): void
    {
        $now = now()->timestamp;
        $user = $this->user();
        $node = $this->node(2);
        $done = $this->receive($node, 'resume-done', [$user => [70, 30]], $now - 30);
        $pending = $this->receive($node, 'resume-pending', [$user => [70, 30]], $now - 30);
        DB::table('suzu_gov_usage_events')->insert([
            'user_id' => $user, 'node_id' => $node->id, 'batch_identity' => $done,
            'collected_from' => $now - 40, 'collected_to' => $now - 30,
            'bytes_up' => 70, 'bytes_down' => 30, 'bytes_basis' => GovUsageService::BASIS_RAW,
            'accounted_at' => $now, 'projected_at' => $now,
        ]);
        DB::table('suzu_gov_usage_events')->insert([
            'user_id' => $user, 'node_id' => $node->id, 'batch_identity' => $pending,
            'collected_from' => $now - 40, 'collected_to' => $now - 30,
            'bytes_up' => 140, 'bytes_down' => 60, 'accounted_at' => $now, 'projected_at' => $now,
        ]);

        Artisan::call('suzu:gov-raw-backfill', ['--hours' => 1]);
        $report = json_decode(trim(Artisan::output()), true);
        $this->assertSame(1, $report['updated']);
        $this->assertSame(1, $report['unchanged']);
        foreach (DB::table('suzu_gov_usage_events')->get() as $row) {
            $this->assertSame([70, 30, GovUsageService::BASIS_RAW], [(int) $row->bytes_up, (int) $row->bytes_down, (int) $row->bytes_basis]);
        }
    }

    /**
     * R3/M-02-R1: valid JSON with invalid byte VALUES (wrong type,
     * negative, fractional, out of range) must never earn BASIS_RAW.
     * Each shape degrades to the unverified fallback without throwing.
     */
    public function test_invalid_payload_byte_values_never_become_raw(): void
    {
        $now = now()->timestamp;
        $shapes = [
            ['invalid', 100], [true, 100], [[1], 100], [-100, 100],
            [1.5, 100], [null, 100], ['99999999999999999999', 100], [100],
        ];
        foreach ($shapes as $i => $shape) {
            $user = $this->user();
            DB::table('suzu_traffic_batches')->insert([
                'batch_hash' => hash('sha256', 'invalid-' . $i), 'server_id' => 1,
                'processor' => TrafficBatchGuard::PROCESSOR_INBOX,
                'payload' => json_encode(['data' => [$user => $shape]], JSON_THROW_ON_ERROR),
                'created_at' => $now,
            ]);
            $this->applied('invalid-' . $i, $now - 30, [$user => [50, 60]]);

            $summary = app(GovUsageProjector::class)->run($now);
            $this->assertSame(0, $summary['raw_projected'], "shape {$i} must not project raw");
            $event = DB::table('suzu_gov_usage_events')->where('user_id', $user)->first();
            $this->assertNotNull($event, "shape {$i} still gets a fallback event");
            $this->assertSame([50, 60, GovUsageService::BASIS_UNVERIFIED], [(int) $event->bytes_up, (int) $event->bytes_down, (int) $event->bytes_basis], "shape {$i}");
        }
    }

    /** R3/M-02-R1: one invalid user must not block the valid batchmate. */
    public function test_mixed_batch_valid_and_invalid_users(): void
    {
        $now = now()->timestamp;
        $valid = $this->user();
        $invalid = $this->user();
        DB::table('suzu_traffic_batches')->insert([
            'batch_hash' => hash('sha256', 'mixed-key'), 'server_id' => 1,
            'processor' => TrafficBatchGuard::PROCESSOR_INBOX,
            'payload' => json_encode(['data' => [$valid => [100, 200], $invalid => ['bad', 100]]], JSON_THROW_ON_ERROR),
            'created_at' => $now,
        ]);
        $this->applied('mixed-key', $now - 30, [$valid => [100, 200], $invalid => [50, 60]]);

        $summary = app(GovUsageProjector::class)->run($now);
        $this->assertSame(1, $summary['raw_projected']);
        $this->assertSame(1, $summary['raw_fallback']);
        $eventValid = DB::table('suzu_gov_usage_events')->where('user_id', $valid)->first();
        $this->assertSame([100, 200, GovUsageService::BASIS_RAW], [(int) $eventValid->bytes_up, (int) $eventValid->bytes_down, (int) $eventValid->bytes_basis]);
        $eventInvalid = DB::table('suzu_gov_usage_events')->where('user_id', $invalid)->first();
        $this->assertSame([50, 60, GovUsageService::BASIS_UNVERIFIED], [(int) $eventInvalid->bytes_up, (int) $eventInvalid->bytes_down, (int) $eventInvalid->bytes_basis]);
    }

    /** R3/M-02-R1: numeric strings are a legitimate protocol representation (ingest parity). */
    public function test_numeric_string_payload_bytes_are_raw(): void
    {
        $now = now()->timestamp;
        $user = $this->user();
        DB::table('suzu_traffic_batches')->insert([
            'batch_hash' => hash('sha256', 'numstr-key'), 'server_id' => 1,
            'processor' => TrafficBatchGuard::PROCESSOR_INBOX,
            'payload' => json_encode(['data' => [$user => ['100', '200']]], JSON_THROW_ON_ERROR),
            'created_at' => $now,
        ]);
        $this->applied('numstr-key', $now - 30, [$user => [100, 200]]);

        $summary = app(GovUsageProjector::class)->run($now);
        $this->assertSame(1, $summary['raw_projected']);
        $event = DB::table('suzu_gov_usage_events')->where('user_id', $user)->first();
        $this->assertSame([100, 200, GovUsageService::BASIS_RAW], [(int) $event->bytes_up, (int) $event->bytes_down, (int) $event->bytes_basis]);
    }

    /** R3/M-02-R1: backfill skips present-but-invalid payload values and still fixes the valid batchmate. */
    public function test_backfill_skips_invalid_payload_values(): void
    {
        $now = now()->timestamp;
        $valid = $this->user();
        $invalid = $this->user();
        $identity = hash('sha256', 'bf-inv-key');
        DB::table('suzu_traffic_batches')->insert([
            'batch_hash' => $identity, 'server_id' => 1,
            'processor' => TrafficBatchGuard::PROCESSOR_INBOX,
            'payload' => json_encode(['data' => [$valid => [70, 30], $invalid => ['bad', 5]]], JSON_THROW_ON_ERROR),
            'created_at' => $now,
        ]);
        foreach ([[$valid, 140, 60], [$invalid, 100, 100]] as [$uid, $up, $down]) {
            DB::table('suzu_gov_usage_events')->insert([
                'user_id' => $uid, 'node_id' => 1, 'batch_identity' => $identity,
                'collected_from' => $now - 40, 'collected_to' => $now - 30,
                'bytes_up' => $up, 'bytes_down' => $down, 'accounted_at' => $now, 'projected_at' => $now,
            ]);
        }

        Artisan::call('suzu:gov-raw-backfill', ['--hours' => 1]);
        $report = json_decode(trim(Artisan::output()), true);
        $this->assertSame(1, $report['updated']);
        $this->assertSame(1, $report['skipped_invalid']);
        $rowValid = DB::table('suzu_gov_usage_events')->where('user_id', $valid)->first();
        $this->assertSame([70, 30, GovUsageService::BASIS_RAW], [(int) $rowValid->bytes_up, (int) $rowValid->bytes_down, (int) $rowValid->bytes_basis]);
        $rowInvalid = DB::table('suzu_gov_usage_events')->where('user_id', $invalid)->first();
        $this->assertSame([100, 100, GovUsageService::BASIS_UNVERIFIED], [(int) $rowInvalid->bytes_up, (int) $rowInvalid->bytes_down, (int) $rowInvalid->bytes_basis]);
    }

    /**
     * F-TP-22-20: the node report path is exercised through its real
     * HTTP entry (UniProxy push, 'server' middleware) — a forged
     * server_token must be rejected before anything is booked, and a
     * valid report must land in the user's booked usage.
     */
    public function test_http_push_rejects_forged_server_token_and_books_valid_report(): void
    {
        Queue::fake();
        admin_setting(['server_token' => 'server-token']);
        $user = $this->user();
        $node = $this->node();
        $url = "/api/v1/server/UniProxy/push?node_id={$node->id}&node_type=vless";

        $this->postJson($url . '&token=forged-token', [$user => [10, 20]])->assertStatus(422);
        Queue::assertNothingPushed();
        $this->assertSame(0, (int) DB::table('v2_user')->where('id', $user)->value('u'));
        $this->assertSame(0, (int) DB::table('v2_user')->where('id', $user)->value('d'));

        $this->postJson($url . '&token=server-token', [$user => [10, 20]])->assertOk();
        $this->job(TrafficFetchJob::class, 0)->handle();
        $this->assertSame(10, (int) DB::table('v2_user')->where('id', $user)->value('u'));
        $this->assertSame(20, (int) DB::table('v2_user')->where('id', $user)->value('d'));
    }

    private function countEventUpdates(callable $run): int
    {
        $updates = 0;
        DB::listen(function ($query) use (&$updates) {
            if (str_starts_with(strtolower(ltrim($query->sql)), 'update')
                && str_contains($query->sql, 'suzu_gov_usage_events')) {
                $updates++;
            }
        });
        $run();

        return $updates;
    }

    private function countEventWrites(callable $run): int
    {
        $writes = 0;
        DB::listen(function ($query) use (&$writes) {
            $sql = strtolower(ltrim($query->sql));
            foreach (['insert', 'update', 'delete', 'replace'] as $verb) {
                if (str_starts_with($sql, $verb) && str_contains($sql, 'suzu_gov_usage_events')) {
                    $writes++;
                    break;
                }
            }
        });
        $run();

        return $writes;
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
            'password' => bcrypt('fixture'),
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

    public function test_bad_batch_between_good_batches_is_dead_lettered_and_projection_continues(): void
    {
        // D-P1-16: one undecodable batch must not poison the projection.
        $now = now()->timestamp;
        $user = $this->user();
        $this->applied('good-before', $now - 60, [$user => [7, 11]]);
        DB::table('suzu_gov_applied_batches')->insert([
            'batch_identity' => hash('sha256', 'bad-json'),
            'node_id' => 1,
            'collected_to' => $now - 50,
            'accounted_at' => $now,
            'applied_deltas' => '{"broken": ',
        ]);
        $this->applied('good-after', $now - 40, [$user => [13, 17]]);

        $projector = app(GovUsageProjector::class);
        $summary = $projector->run($now);

        $this->assertSame(3, $summary['scanned']);
        $this->assertSame(2, $summary['inserted']);
        $this->assertSame(1, $summary['dead_lettered']);
        $badId = DB::table('suzu_gov_applied_batches')->where('batch_identity', hash('sha256', 'bad-json'))->value('id');
        $this->assertDatabaseHas('suzu_gov_projection_dead_letters', ['source_id' => $badId]);
        // The quarantine checkpoint survives: all three batches are
        // checkpointed, so the bad one is never reselected.
        $this->assertSame(3, DB::table('suzu_gov_projected_batches')->count());
        $this->assertSame(2, DB::table('suzu_gov_usage_events')->count());

        $second = $projector->run($now);
        $this->assertSame(0, $second['scanned']);
        $this->assertSame(0, $second['dead_lettered']);
    }

    public function test_missing_time_batch_keeps_eligibility_until_timestamp_arrives(): void
    {
        // P2 #32 (same root as D-P1-16): a skipped batch must not be
        // checkpointed into oblivion; once its timestamp lands it projects.
        $now = now()->timestamp;
        $user = $this->user();
        $this->applied('late-time', null, [$user => [5, 6]]);

        $projector = app(GovUsageProjector::class);
        $first = $projector->run($now);
        $this->assertSame(1, $first['missing_time']);
        $this->assertSame(0, $first['inserted']);
        $this->assertSame(0, DB::table('suzu_gov_projected_batches')->count());

        DB::table('suzu_gov_applied_batches')
            ->where('batch_identity', hash('sha256', 'late-time'))
            ->update(['collected_to' => $now - 10]);
        $second = $projector->run($now);
        $this->assertSame(1, $second['inserted']);
        $this->assertSame(1, DB::table('suzu_gov_projected_batches')->count());
    }


    public function test_rebuild_failure_does_not_stamp_freshness_and_completion_does(): void
    {
        // F-P-21-06: freshness (last_run_at) must stay bound to the last
        // COMPLETED run while a rebuild is in flight. A rebuild that
        // dies midway - after the event table was already emptied -
        // must leave the previous last_run_at untouched, so the
        // enforcement freshness gate goes stale (fail-closed) instead
        // of certifying a half-empty event table as fresh.
        $now = now()->timestamp;
        $user = $this->user();
        $this->applied('freshness-1', $now - 30, [$user => [3, 5]]);
        DB::table('suzu_gov_projection_state')->insert([
            'id' => 1, 'last_scanned_id' => 0, 'last_run_at' => $now - 10000,
        ]);

        $this->forceInsertFailure('suzu_gov_usage_events', 'gov_reject_events_freshness');
        try {
            app(GovUsageProjector::class)->run($now, true);
            $this->fail('Expected the forced insert failure to abort the rebuild');
        } catch (QueryException $e) {
            $this->assertStringContainsString('forced insert failure', $e->getMessage());
        } finally {
            $this->dropInsertFailure('gov_reject_events_freshness');
        }
        $this->assertSame(
            $now - 10000,
            (int) DB::table('suzu_gov_projection_state')->where('id', 1)->value('last_run_at')
        );

        // A rebuild that completes stamps freshness at completion.
        app(GovUsageProjector::class)->run($now, true);
        $this->assertSame(
            $now,
            (int) DB::table('suzu_gov_projection_state')->where('id', 1)->value('last_run_at')
        );
        $this->assertSame(1, DB::table('suzu_gov_usage_events')->count());
    }

    public function test_replay_with_divergent_bytes_basis_is_dead_lettered_not_silently_skipped(): void
    {
        // F-P-21-09: bytes_basis decides whether enforcement counts
        // these bytes at all, so an existing event that matches on
        // every other business field but diverges on bytes_basis is a
        // conflict under the insertChunkStrict contract - it must be
        // quarantined (dead-lettered), never silently treated as an
        // identical replay.
        $now = now()->timestamp;
        $user = $this->user();
        $this->applied('basis-clash', $now - 30, [$user => [140, 60]]);
        $identity = hash('sha256', 'basis-clash');
        $accountedAt = DB::table('suzu_gov_applied_batches')
            ->where('batch_identity', $identity)->value('accounted_at');
        // The projector fallback would stamp BASIS_UNVERIFIED for this
        // batch (no inbox payload); the pre-existing event claims RAW.
        DB::table('suzu_gov_usage_events')->insert([
            'user_id' => $user, 'node_id' => 1, 'batch_identity' => $identity,
            'collected_from' => $now - 30, 'collected_to' => $now - 30,
            'bytes_up' => 140, 'bytes_down' => 60,
            'bytes_basis' => GovUsageService::BASIS_RAW,
            'accounted_at' => $accountedAt, 'projected_at' => $now,
        ]);

        $summary = app(GovUsageProjector::class)->run($now);

        $this->assertSame(1, $summary['dead_lettered']);
        $this->assertSame(0, $summary['inserted']);
        // The conflicting row is left untouched, not overwritten.
        $this->assertSame(
            GovUsageService::BASIS_RAW,
            (int) DB::table('suzu_gov_usage_events')
                ->where('batch_identity', $identity)->value('bytes_basis')
        );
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

    /**
     * DB-09 (F-TP-22-16): on MySQL, a SIGNAL raised inside a trigger
     * releases the RefreshDatabase savepoints (SAVEPOINT transN does
     * not exist), which is a test-harness artifact, not product
     * behavior: in production these transactions run at level 1 with
     * no outer savepoint. These cases used to be skipped outright on
     * the production driver, citing a standalone evidence run that was
     * not part of the suite. Instead, on MySQL the case now leaves the
     * harness transaction, runs at production transaction level 1
     * in-suite, then wipes its fixture tables and re-enters the harness
     * transaction so RefreshDatabase teardown still observes exactly
     * one open transaction. On SQLite the case runs as before.
     */
    private function runAtProductionTransactionLevelOnMysql(callable $body): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $body();

            return;
        }

        DB::commit();
        try {
            $body();
        } finally {
            $this->wipeAllTablesExceptMigrations();
            DB::beginTransaction();
        }
    }

    private function wipeAllTablesExceptMigrations(): void
    {
        $tables = DB::select(
            "SELECT table_name AS name FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'"
        );
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($tables as $table) {
                if ($table->name !== 'migrations') {
                    DB::unprepared("TRUNCATE TABLE `{$table->name}`");
                }
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS = 1');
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

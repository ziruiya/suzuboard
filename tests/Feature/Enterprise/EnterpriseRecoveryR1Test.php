<?php

namespace Tests\Feature\Enterprise;

use App\Models\EnterpriseInventoryConfig;
use App\Models\EnterpriseInventoryKit;
use App\Models\EnterpriseInventoryLog;
use App\Models\EnterpriseRecoveryAttempt;
use App\Models\EnterpriseRecoveryBatch;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\Enterprise\EnterpriseInventoryHealthService;
use App\Services\Enterprise\EnterpriseInventoryService;
use App\Services\Enterprise\EnterpriseKitBuilderService;
use App\Services\Enterprise\EnterpriseKitRecoveryService;
use App\Services\Enterprise\EnterpriseReplenishmentService;
use App\Services\OrderService;

/**
 * ENT-R1 acceptance: quarantine sources, the recovery state machine
 * (QUARANTINED -> VERIFYING -> READY), round spacing/cooldown rules,
 * the frozen-whitelist batch registration, assignment exclusion for
 * VERIFYING kits, dual stock metrics, and the status-write guard.
 */
class EnterpriseRecoveryR1Test extends EnterpriseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // F-P-19-19: batch registration is closed by default; this suite
        // exercises the registration entry itself, so it opts in
        // explicitly (no batch-id allowlist restriction).
        config(['suzu_enterprise.recovery_batch_registration_enabled' => true]);
    }

    private function purchaseAndPay(User $user, ?string $purposeCode = 'JP_TIKTOK'): Order
    {
        $order = OrderService::createFromRequest(
            $user,
            $this->enterprisePlan,
            Plan::PERIOD_MONTHLY,
            null,
            $purposeCode
        );
        // DB-07: pay through the shared reconciled-evidence fixture
        // (see Tests\Support\PaysOrderWithReconciledEvidence for the
        // exact scope this shortcut does and does not cover).
        return $this->payOrderWithReconciledEvidence($order);
    }

    /** Build a READY kit, then fail it three times so health quarantines it. */
    private function quarantinedByHealthKit(): EnterpriseInventoryKit
    {
        config(['suzu_enterprise.health_verify_backoff_seconds' => [0, 0, 0]]);
        $kit = $this->buildReadyKit();
        $this->probe->healthy = false;
        $health = app(EnterpriseInventoryHealthService::class);
        $health->verifyKit($kit->fresh(), 'full');
        $health->verifyKit($kit->fresh(), 'full');
        $health->verifyKit($kit->fresh(), 'full');
        $this->probe->healthy = true;
        $kit = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_QUARANTINED, $kit->status);
        return $kit;
    }

    public function test_health_quarantine_stamps_health_failure_source(): void
    {
        $kit = $this->quarantinedByHealthKit();
        $this->assertSame(EnterpriseInventoryKit::SOURCE_HEALTH_FAILURE, $kit->quarantine_source);
        $this->assertSame(EnterpriseInventoryKit::SOURCE_HEALTH_FAILURE, $kit->quarantine_original_source);
    }

    public function test_original_source_survives_reassessment(): void
    {
        $kit = $this->quarantinedByHealthKit();
        app(EnterpriseInventoryService::class)->markQuarantineSource($kit, EnterpriseInventoryKit::SOURCE_UNKNOWN, 're-assessed by reviewer');
        $kit = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::SOURCE_UNKNOWN, $kit->quarantine_source);
        $this->assertSame(EnterpriseInventoryKit::SOURCE_HEALTH_FAILURE, $kit->quarantine_original_source);
    }

    public function test_recovery_happy_path_three_rounds_with_spacing(): void
    {
        $kit = $this->quarantinedByHealthKit();
        $recovery = app(EnterpriseKitRecoveryService::class);

        $recovery->startRecovery($kit);
        $kit = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_VERIFYING, $kit->status);
        $this->assertNotNull($kit->recovery_episode_id);

        $first = $recovery->runRound($kit);
        $this->assertSame('round_passed', $first['outcome']);
        $this->assertSame(1, $first['round_no']);

        // Spacing: an immediate second round must be refused.
        try {
            $recovery->runRound($kit->fresh());
            $this->fail('second round inside the interval must be rejected');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('must start at least', $e->getMessage());
        }

        $this->travel(5)->minutes();
        $second = $recovery->runRound($kit->fresh());
        $this->assertSame('round_passed', $second['outcome']);

        $this->travel(5)->minutes();
        $third = $recovery->runRound($kit->fresh());
        $this->assertSame('completed', $third['outcome']);

        $kit = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_READY, $kit->status);
        $this->assertNull($kit->recovery_episode_id);
        $attempts = EnterpriseRecoveryAttempt::where('kit_id', $kit->id)->orderBy('round_no')->get();
        $this->assertCount(3, $attempts);
        foreach ($attempts as $attempt) {
            $this->assertSame(EnterpriseRecoveryAttempt::OUTCOME_PASS, $attempt->outcome);
            $this->assertNotEmpty($attempt->checks_ref);
            $this->assertNotNull($attempt->finished_at);
        }
    }

    public function test_recovery_failed_round_quarantines_with_cooldown(): void
    {
        $kit = $this->quarantinedByHealthKit();
        $recovery = app(EnterpriseKitRecoveryService::class);
        $recovery->startRecovery($kit);
        $recovery->runRound($kit->fresh());

        $this->travel(5)->minutes();
        $this->probe->healthy = false;
        config(['suzu_enterprise.health_verify_backoff_seconds' => [0, 0, 0]]);
        $failed = $recovery->runRound($kit->fresh());
        $this->probe->healthy = true;
        $this->assertSame('failed', $failed['outcome']);

        $kit = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_QUARANTINED, $kit->status);
        $this->assertNull($kit->recovery_episode_id);
        $this->assertNotNull($kit->recovery_cooldown_until);
        $this->assertTrue($kit->recovery_cooldown_until->isFuture());

        // Cooldown refuses a new episode; after it elapses recovery opens.
        try {
            $recovery->startRecovery($kit);
            $this->fail('start during cooldown must be rejected');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('cooldown', $e->getMessage());
        }
        $this->travel(61)->minutes();
        $recovery->startRecovery($kit->fresh());
        $this->assertSame(EnterpriseInventoryKit::STATUS_VERIFYING, $kit->fresh()->status);
    }

    public function test_manual_source_kit_cannot_use_fast_recovery(): void
    {
        $kit = $this->buildReadyKit();
        $inventory = app(EnterpriseInventoryService::class);
        $inventory->transition($kit, EnterpriseInventoryKit::STATUS_QUARANTINED, 'kit.revoked', 'manual revocation by admin');
        $inventory->markQuarantineSource($kit->fresh(), EnterpriseInventoryKit::SOURCE_MANUAL, 'manual revocation by admin');

        try {
            app(EnterpriseKitRecoveryService::class)->startRecovery($kit->fresh());
            $this->fail('MANUAL kits must not enter the fast recovery channel');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('HEALTH_FAILURE', $e->getMessage());
        }
        $this->assertSame(EnterpriseInventoryKit::STATUS_QUARANTINED, $kit->fresh()->status);
    }

    public function test_general_transition_cannot_open_recovery_channel(): void
    {
        $kit = $this->quarantinedByHealthKit();
        try {
            app(EnterpriseInventoryService::class)->transition($kit, EnterpriseInventoryKit::STATUS_VERIFYING, 'kit.illegal', 'direct attempt');
            $this->fail('general transition QUARANTINED -> VERIFYING must be rejected');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('recovery', $e->getMessage());
        }
        $this->assertSame(EnterpriseInventoryKit::STATUS_QUARANTINED, $kit->fresh()->status);
    }

    public function test_direct_status_write_is_rejected_by_model_guard(): void
    {
        $kit = $this->buildReadyKit();
        $kit->status = EnterpriseInventoryKit::STATUS_QUARANTINED;
        try {
            $kit->save();
            $this->fail('direct status writes must be rejected');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('ENT-R1 guard', $e->getMessage());
        }
        $this->assertSame(EnterpriseInventoryKit::STATUS_READY, $kit->fresh()->status);
    }

    public function test_verifying_kit_in_recovery_is_never_assigned(): void
    {
        $kit = $this->quarantinedByHealthKit();
        app(EnterpriseKitRecoveryService::class)->startRecovery($kit);
        $this->assertSame(EnterpriseInventoryKit::STATUS_VERIFYING, $kit->fresh()->status);

        $user = $this->makeUser();
        $this->purchaseAndPay($user);

        $this->assertNull($user->fresh()->enterprise_kit_id);
        $this->assertSame(EnterpriseInventoryKit::STATUS_VERIFYING, $kit->fresh()->status);
    }

    public function test_batch_registration_is_whitelist_bounded_and_idempotent(): void
    {
        $kitA = $this->quarantinedByHealthKit();
        $kitB = $this->quarantinedByHealthKit();
        $recovery = app(EnterpriseKitRecoveryService::class);
        $evidence = [$kitA->id => 'aws-entry-collapse-review#1', $kitB->id => 'aws-entry-collapse-review#2'];

        $results = $recovery->registerBatch('ENT-R1-TEST-BATCH', [$kitA->id, $kitB->id], $evidence, 7);
        $byKit = collect($results)->keyBy('kit_id');
        $this->assertSame('registered', $byKit[$kitA->id]['outcome']);
        $this->assertSame('registered', $byKit[$kitB->id]['outcome']);
        $this->assertSame(EnterpriseInventoryKit::STATUS_QUARANTINED, $byKit[$kitA->id]['original_status']);
        $this->assertSame('ENT-R1-TEST-BATCH', $kitA->fresh()->recovery_batch_id);
        $this->assertTrue(EnterpriseRecoveryBatch::where('batch_id', 'ENT-R1-TEST-BATCH')->exists());

        $stampLogs = EnterpriseInventoryLog::where('event', 'kit.quarantine_source')->count();
        $again = $recovery->registerBatch('ENT-R1-TEST-BATCH', [$kitA->id, $kitB->id], $evidence, 7);
        $this->assertSame($results, $again);
        $this->assertSame($stampLogs, EnterpriseInventoryLog::where('event', 'kit.quarantine_source')->count(), 'idempotent re-run must not re-stamp');

        try {
            $recovery->registerBatch('ENT-R1-OTHER', [99], [], 7);
            $this->fail('kit ids outside the frozen whitelist must be rejected');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('whitelist', $e->getMessage());
        }
    }

    public function test_metrics_separate_ready_from_in_flight_and_gap_blocks_duplicate_shells(): void
    {
        EnterpriseInventoryConfig::where('purpose_id', $this->purpose->id)->update(['target_level' => 2]);
        $ready = $this->buildReadyKit();
        $recovering = $this->quarantinedByHealthKit();
        app(EnterpriseKitRecoveryService::class)->startRecovery($recovering);

        $inventory = app(EnterpriseInventoryService::class);
        $metrics = $inventory->stockMetrics($this->purpose->id);
        $this->assertSame(2, $metrics['target_level']);
        $this->assertSame(1, $metrics['ready_level']);
        $this->assertSame(1, $metrics['in_flight_count']);
        $this->assertSame(2, $metrics['active_stock_count']);
        $this->assertSame(0, $inventory->replenishmentGap($this->purpose->id));

        $kitCount = EnterpriseInventoryKit::where('purpose_id', $this->purpose->id)->count();
        $built = app(EnterpriseReplenishmentService::class)->replenishIfNeeded($this->purpose);
        $this->assertNull($built, 'an in-flight recovery must not trigger a duplicate shell');
        $this->assertSame($kitCount, EnterpriseInventoryKit::where('purpose_id', $this->purpose->id)->count());
        $this->assertSame(EnterpriseInventoryKit::STATUS_READY, $ready->fresh()->status);
    }

    public function test_rebuild_kit_destructive_path_unchanged(): void
    {
        $kit = $this->quarantinedByHealthKit();
        $this->registerRulePair();
        $oldServerIds = \App\Models\EnterpriseInventoryNode::where('kit_id', $kit->id)
            ->pluck('server_id')->map(fn ($v) => (int) $v)->all();
        $serverCountBefore = \App\Models\Server::count();
        $rebuilt = app(EnterpriseKitBuilderService::class)->rebuildKit($kit->fresh());
        // Destructive rebuild, pinned exactly (not merely "not
        // QUARANTINED"): the kit verifies READY again, its node pair is
        // re-bound to freshly created servers (the quarantined nodes'
        // servers are replaced, never reused), and the kit's rules
        // rotate — the old pair DISABLED, a fresh pair IN_USE.
        $this->assertSame(EnterpriseInventoryKit::STATUS_READY, $rebuilt->fresh()->status);
        $nodesAfter = \App\Models\EnterpriseInventoryNode::where('kit_id', $kit->id)->get();
        $this->assertCount(2, $nodesAfter);
        $this->assertSame(['backup', 'primary'], $nodesAfter->pluck('node_role')->sort()->values()->all());
        foreach ($nodesAfter as $node) {
            $this->assertNotNull($node->server_id);
            $this->assertNotContains((int) $node->server_id, $oldServerIds, 'rebuild must bind fresh servers, not the quarantined ones');
        }
        $this->assertSame($serverCountBefore + 2, \App\Models\Server::count());
        $rulesAfter = \App\Models\EnterpriseInventoryRule::where('kit_id', $kit->id)->get();
        $this->assertSame(2, $rulesAfter->where('status', 'DISABLED')->count(), 'the rebuild disables the old rule pair');
        $this->assertSame(2, $rulesAfter->where('status', 'IN_USE')->count(), 'the rebuild installs a fresh IN_USE rule pair');
        $this->assertTrue(
            EnterpriseInventoryLog::where('kit_id', $kit->id)->where('event', 'kit.rebuild')->exists()
        );
    }

    /** A QUARANTINED kit whose source was never stamped (null). */
    private function unstampedQuarantinedKit(): EnterpriseInventoryKit
    {
        $kit = $this->buildReadyKit();
        app(EnterpriseInventoryService::class)->transition($kit, EnterpriseInventoryKit::STATUS_QUARANTINED, 'kit.quarantined', 'entry down');
        $kit = $kit->fresh();
        $this->assertNull($kit->quarantine_source);
        return $kit;
    }

    public function test_exception_round_fails_episode_and_streak_restarts_next_episode(): void
    {
        $kit = $this->quarantinedByHealthKit();
        $recovery = app(EnterpriseKitRecoveryService::class);
        $recovery->startRecovery($kit);
        $first = $recovery->runRound($kit->fresh());
        $this->assertSame('round_passed', $first['outcome']);

        // Round 2: the verification itself explodes (GPT counterexample:
        // PASS + exception + PASS must never release the kit).
        $mockHealth = \Mockery::mock(EnterpriseInventoryHealthService::class);
        $mockHealth->shouldReceive('probeKit')->andThrow(new \RuntimeException('probe layer exploded'));
        $throwing = new EnterpriseKitRecoveryService(app(EnterpriseInventoryService::class), $mockHealth);
        $this->travel(5)->minutes();
        $failed = $throwing->runRound($kit->fresh());
        $this->assertSame('failed', $failed['outcome']);

        $kit = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_QUARANTINED, $kit->status);
        $this->assertNull($kit->recovery_episode_id);
        $this->assertTrue($kit->recovery_cooldown_until->isFuture());
        $attempts = EnterpriseRecoveryAttempt::where('kit_id', $kit->id)->orderBy('round_no')->get();
        $this->assertCount(2, $attempts);
        $this->assertSame(EnterpriseRecoveryAttempt::OUTCOME_FAIL, $attempts[1]->outcome);
        $this->assertStringContainsString('verification exception', (string) $attempts[1]->checks_ref);

        // Next episode: two PASSes are only a streak of two — the kit
        // must still be VERIFYING; the third consecutive PASS releases.
        $this->travel(61)->minutes();
        $recovery->startRecovery($kit->fresh());
        $recovery->runRound($kit->fresh());
        $this->travel(5)->minutes();
        $second = $recovery->runRound($kit->fresh());
        $this->assertSame('round_passed', $second['outcome']);
        $this->assertSame(EnterpriseInventoryKit::STATUS_VERIFYING, $kit->fresh()->status);
        $this->travel(5)->minutes();
        $third = $recovery->runRound($kit->fresh());
        $this->assertSame('completed', $third['outcome']);
        $this->assertSame(EnterpriseInventoryKit::STATUS_READY, $kit->fresh()->status);
    }

    public function test_orphaned_pending_attempt_is_finalized_as_interruption(): void
    {
        $kit = $this->quarantinedByHealthKit();
        $recovery = app(EnterpriseKitRecoveryService::class);
        $recovery->startRecovery($kit);
        $kit = $kit->fresh();
        // Simulate a process killed mid-round: a PENDING attempt that
        // was never finalized.
        $orphan = EnterpriseRecoveryAttempt::create([
            'kit_id' => $kit->id,
            'episode_id' => $kit->recovery_episode_id,
            'round_no' => 1,
            'started_at' => now(),
            'outcome' => EnterpriseRecoveryAttempt::OUTCOME_PENDING,
        ]);

        $result = $recovery->runRound($kit);
        $this->assertSame('interrupted', $result['outcome']);
        $kit = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_QUARANTINED, $kit->status);
        $this->assertNull($kit->recovery_episode_id);
        $this->assertTrue($kit->recovery_cooldown_until->isFuture());
        $orphan = $orphan->fresh();
        $this->assertSame(EnterpriseRecoveryAttempt::OUTCOME_FAIL, $orphan->outcome);
        $this->assertStringContainsString('interrupted', (string) $orphan->checks_ref);
        $this->assertNotNull($orphan->finished_at);
    }

    public function test_stale_probe_result_is_discarded_when_episode_moves_on(): void
    {
        $kit = $this->quarantinedByHealthKit();
        $recovery = app(EnterpriseKitRecoveryService::class);
        $recovery->startRecovery($kit);

        // During the (long) probe, another actor supersedes the
        // episode and quarantines the kit. The PASS that comes back
        // afterwards is stale and must be discarded, never applied.
        $mockHealth = \Mockery::mock(EnterpriseInventoryHealthService::class);
        $mockHealth->shouldReceive('probeKit')->andReturnUsing(function ($k) {
            EnterpriseInventoryKit::withoutStatusGuard(function () use ($k) {
                $fresh = $k->fresh();
                $fresh->recovery_episode_id = null;
                $fresh->status = EnterpriseInventoryKit::STATUS_QUARANTINED;
                $fresh->save();
            });
            return ['ok' => true, 'checks' => [['name' => 'fake', 'ok' => true, 'detail' => 'pass']]];
        });
        $stale = new EnterpriseKitRecoveryService(app(EnterpriseInventoryService::class), $mockHealth);
        $result = $stale->runRound($kit->fresh());
        $this->assertSame('stale_discarded', $result['outcome']);

        $kit = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_QUARANTINED, $kit->status);
        $this->assertNull($kit->recovery_episode_id);
        $attempt = EnterpriseRecoveryAttempt::where('kit_id', $kit->id)->first();
        // R2-P3-063 (F-P-19-20): a stale-discarded round produced no health fact, so it finalizes DEFERRED (streak-invisible), not FAIL.
        $this->assertSame(EnterpriseRecoveryAttempt::OUTCOME_DEFERRED, $attempt->outcome);
        $this->assertStringContainsString('stale', (string) $attempt->checks_ref);
    }

    public function test_episode_kit_refuses_general_transition_in_every_direction(): void
    {
        $kit = $this->quarantinedByHealthKit();
        app(EnterpriseKitRecoveryService::class)->startRecovery($kit);
        $inventory = app(EnterpriseInventoryService::class);
        foreach ([EnterpriseInventoryKit::STATUS_BUILDING, EnterpriseInventoryKit::STATUS_READY, EnterpriseInventoryKit::STATUS_QUARANTINED, EnterpriseInventoryKit::STATUS_RETIRED, EnterpriseInventoryKit::STATUS_HELD] as $target) {
            try {
                $inventory->transition($kit->fresh(), $target, 'kit.illegal', 'episode bypass attempt');
                $this->fail("general transition VERIFYING -> {$target} during an episode must be rejected");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('recovery episode', $e->getMessage());
            }
        }
        $this->assertSame(EnterpriseInventoryKit::STATUS_VERIFYING, $kit->fresh()->status);

        // The destructive rebuild path refuses before any side effect.
        try {
            app(EnterpriseKitBuilderService::class)->rebuildKit($kit->fresh());
            $this->fail('rebuild of an episode kit must be rejected');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('QUARANTINED', $e->getMessage());
        }
        $this->assertSame(EnterpriseInventoryKit::STATUS_VERIFYING, $kit->fresh()->status);
    }

    public function test_patrol_verification_never_promotes_episode_kit(): void
    {
        $kit = $this->quarantinedByHealthKit();
        app(EnterpriseKitRecoveryService::class)->startRecovery($kit);
        $health = app(EnterpriseInventoryHealthService::class);
        // Patrol-style verification with transitions managed: three
        // full passes in the health log must not promote the kit —
        // only the recovery service's own rounds may.
        $health->verifyKit($kit->fresh(), 'full');
        $health->verifyKit($kit->fresh(), 'full');
        $health->verifyKit($kit->fresh(), 'full');
        $kit = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_VERIFYING, $kit->status);
        $this->assertNotNull($kit->recovery_episode_id);
    }

    public function test_batch_registration_refuses_missing_or_blank_evidence(): void
    {
        $kitA = $this->unstampedQuarantinedKit();
        $kitB = $this->unstampedQuarantinedKit();
        $recovery = app(EnterpriseKitRecoveryService::class);

        try {
            $recovery->registerBatch('ENT-R1-NOEVID', [$kitA->id, $kitB->id], [$kitA->id => 'review#1'], 7);
            $this->fail('a kit without evidence must refuse the batch');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('evidence', $e->getMessage());
        }
        try {
            $recovery->registerBatch('ENT-R1-BLANK', [$kitA->id], [$kitA->id => '   '], 7);
            $this->fail('blank evidence must refuse the batch');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('evidence', $e->getMessage());
        }
        $this->assertNull($kitA->fresh()->quarantine_source);
        $this->assertNull($kitA->fresh()->recovery_batch_id);
        $this->assertFalse(EnterpriseRecoveryBatch::whereIn('batch_id', ['ENT-R1-NOEVID', 'ENT-R1-BLANK'])->exists());
    }

    public function test_batch_registration_rolls_back_everything_on_mid_batch_failure(): void
    {
        $kitA = $this->unstampedQuarantinedKit();
        $kitB = $this->unstampedQuarantinedKit();
        $inventory = new class extends EnterpriseInventoryService {
            public int $failKitId = 0;

            public function stampQuarantineSource(EnterpriseInventoryKit $kit, string $source, ?string $detail = null, string $actorType = EnterpriseInventoryLog::ACTOR_SYSTEM, ?int $actorId = null): void
            {
                if ((int) $kit->id === $this->failKitId) {
                    throw new \RuntimeException('boom mid-batch');
                }
                parent::stampQuarantineSource($kit, $source, $detail, $actorType, $actorId);
            }
        };
        $inventory->failKitId = (int) $kitB->id;
        $recovery = new EnterpriseKitRecoveryService($inventory, app(EnterpriseInventoryHealthService::class));
        $evidence = [$kitA->id => 'review#A', $kitB->id => 'review#B'];
        try {
            $recovery->registerBatch('ENT-R1-ROLLBACK', [$kitA->id, $kitB->id], $evidence, 7);
            $this->fail('mid-batch failure must propagate');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom mid-batch', $e->getMessage());
        }
        $this->assertNull($kitA->fresh()->quarantine_source, 'kit A stamp must be rolled back with the batch');
        $this->assertNull($kitA->fresh()->recovery_batch_id);
        $this->assertFalse(EnterpriseRecoveryBatch::where('batch_id', 'ENT-R1-ROLLBACK')->exists());
        $this->assertSame(0, EnterpriseInventoryLog::where('event', 'kit.quarantine_source')->count());
    }

    public function test_batch_dry_run_computes_outcomes_without_writing(): void
    {
        $kit = $this->unstampedQuarantinedKit();
        $recovery = app(EnterpriseKitRecoveryService::class);
        $results = $recovery->registerBatch('ENT-R1-DRY', [$kit->id], [$kit->id => 'review#dry'], 7, dryRun: true);
        $this->assertSame('registered', $results[0]['outcome']);
        $this->assertNull($kit->fresh()->quarantine_source);
        $this->assertNull($kit->fresh()->recovery_batch_id);
        $this->assertFalse(EnterpriseRecoveryBatch::where('batch_id', 'ENT-R1-DRY')->exists());

        $real = $recovery->registerBatch('ENT-R1-DRY', [$kit->id], [$kit->id => 'review#dry'], 7);
        $this->assertSame('registered', $real[0]['outcome']);
        $this->assertSame(EnterpriseInventoryKit::SOURCE_HEALTH_FAILURE, $kit->fresh()->quarantine_source);
    }

    public function test_batch_registration_skips_assigned_kit(): void
    {
        $kit = $this->unstampedQuarantinedKit();
        $kit->current_user_id = 12345;
        $kit->save();
        $recovery = app(EnterpriseKitRecoveryService::class);
        $results = $recovery->registerBatch('ENT-R1-ASSIGNED', [$kit->id], [$kit->id => 'review#assigned'], 7);
        $this->assertSame('skipped_assigned', $results[0]['outcome']);
        $kit = $kit->fresh();
        $this->assertNull($kit->quarantine_source, 'an assigned kit must not be stamped');
        $this->assertNull($kit->recovery_batch_id, 'an assigned kit must not gain batch attribution');
    }

    public function test_stale_round_writes_no_health_truth_but_committed_round_does(): void
    {
        $kit = $this->quarantinedByHealthKit();
        $recovery = app(EnterpriseKitRecoveryService::class);
        $recovery->startRecovery($kit);
        $kit = $kit->fresh();
        $probeAtBefore = $kit->last_probe_at?->toDateTimeString();
        $failCountBefore = (int) $kit->health_fail_count;
        $healthLogsBefore = EnterpriseInventoryLog::where('kit_id', $kit->id)->where('event', 'like', 'health.%')->count();

        // Stale: the episode is superseded mid-probe; the returning
        // PASS must leave the kit's health record untouched.
        $mockHealth = \Mockery::mock(EnterpriseInventoryHealthService::class);
        $mockHealth->shouldReceive('probeKit')->andReturnUsing(function ($k) {
            EnterpriseInventoryKit::withoutStatusGuard(function () use ($k) {
                $fresh = $k->fresh();
                $fresh->recovery_episode_id = null;
                $fresh->status = EnterpriseInventoryKit::STATUS_QUARANTINED;
                $fresh->save();
            });
            return ['ok' => true, 'checks' => [['name' => 'fake', 'ok' => true, 'detail' => 'pass']]];
        });
        $stale = new EnterpriseKitRecoveryService(app(EnterpriseInventoryService::class), $mockHealth);
        $result = $stale->runRound($kit);
        $this->assertSame('stale_discarded', $result['outcome']);
        $kit = $kit->fresh();
        $this->assertSame($probeAtBefore, $kit->last_probe_at?->toDateTimeString(), 'stale round must not move last_probe_at');
        $this->assertSame($failCountBefore, (int) $kit->health_fail_count, 'stale round must not move the fail counter');
        $this->assertSame($healthLogsBefore, EnterpriseInventoryLog::where('kit_id', $kit->id)->where('event', 'like', 'health.%')->count(), 'stale round must not write health logs');

        // Committed: a fresh episode's passing round writes its
        // health truth under the recovery event names.
        $kit2 = $this->quarantinedByHealthKit();
        $recovery->startRecovery($kit2);
        $passed = $recovery->runRound($kit2->fresh());
        $this->assertSame('round_passed', $passed['outcome']);
        $this->assertTrue(
            EnterpriseInventoryLog::where('kit_id', $kit2->id)->where('event', 'health.full.recovery_pass')->exists(),
            'a committed round writes its health truth'
        );
        $this->assertNotNull($kit2->fresh()->last_probe_ok_at);
    }

    public function test_round_commit_failure_injection_rolls_back_everything(): void
    {
        $kit = $this->quarantinedByHealthKit();
        $inventory = new class extends EnterpriseInventoryService {
            public function transitionInLock(EnterpriseInventoryKit $kit, string $to, string $event, ?string $detail = null, string $actorType = EnterpriseInventoryLog::ACTOR_SYSTEM, ?int $actorId = null, bool $recovery = false): EnterpriseInventoryKit
            {
                if ($to === EnterpriseInventoryKit::STATUS_READY) {
                    throw new \RuntimeException('injected failure during promotion commit');
                }
                return parent::transitionInLock($kit, $to, $event, $detail, $actorType, $actorId, $recovery);
            }
        };
        $recovery = new EnterpriseKitRecoveryService($inventory, app(EnterpriseInventoryHealthService::class));
        $recovery->startRecovery($kit);
        $episodeId = $kit->fresh()->recovery_episode_id;
        $recovery->runRound($kit->fresh());
        $this->travel(5)->minutes();
        $recovery->runRound($kit->fresh());
        $this->travel(5)->minutes();
        try {
            $recovery->runRound($kit->fresh());
            $this->fail('the injected commit failure must propagate');
        } catch (\RuntimeException $e) {
            $this->assertSame('injected failure during promotion commit', $e->getMessage());
        }
        $kit = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_VERIFYING, $kit->status, 'kit must not become READY when the commit fails');
        $this->assertSame($episodeId, $kit->recovery_episode_id, 'the episode must survive a failed commit');
        $attempt3 = EnterpriseRecoveryAttempt::where('kit_id', $kit->id)->where('round_no', 3)->first();
        $this->assertSame(EnterpriseRecoveryAttempt::OUTCOME_PENDING, $attempt3->outcome, 'the attempt must not be finalized as PASS when the commit rolls back');

        // Aftermath is coherent: the next run finalizes the orphaned
        // attempt as an interruption instead of counting it.
        $after = app(EnterpriseKitRecoveryService::class)->runRound($kit);
        $this->assertSame('interrupted', $after['outcome']);
        $this->assertSame(EnterpriseInventoryKit::STATUS_QUARANTINED, $kit->fresh()->status);
    }

    public function test_interrupted_finalization_does_not_override_assignment(): void
    {
        $kit = $this->quarantinedByHealthKit();
        $recovery = app(EnterpriseKitRecoveryService::class);
        $recovery->startRecovery($kit);
        $kit = $kit->fresh();
        EnterpriseRecoveryAttempt::create([
            'kit_id' => $kit->id,
            'episode_id' => $kit->recovery_episode_id,
            'round_no' => 1,
            'started_at' => now(),
            'outcome' => EnterpriseRecoveryAttempt::OUTCOME_PENDING,
        ]);
        // Another actor takes the kit over (assignment appears) while
        // the orphaned attempt is still pending.
        EnterpriseInventoryKit::withoutStatusGuard(function () use ($kit) {
            $fresh = $kit->fresh();
            $fresh->current_user_id = 999;
            $fresh->save();
        });
        $result = $recovery->runRound($kit->fresh());
        $this->assertSame('interrupted', $result['outcome']);
        $kit = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_VERIFYING, $kit->status, 'interruption must not quarantine a kit whose state moved on');
        $this->assertNotNull($kit->recovery_episode_id, 'interruption must not clear an episode it no longer owns');
        $this->assertNull($kit->recovery_cooldown_until);
        $attempt = EnterpriseRecoveryAttempt::where('kit_id', $kit->id)->first();
        $this->assertSame(EnterpriseRecoveryAttempt::OUTCOME_FAIL, $attempt->outcome, 'the orphaned attempt itself is still finalized');
    }

    public function test_dry_run_is_truly_read_only(): void
    {
        $assigned = $this->unstampedQuarantinedKit();
        $assigned->current_user_id = 777;
        $assigned->save();
        $clean = $this->unstampedQuarantinedKit();
        $logsBefore = EnterpriseInventoryLog::count();
        $recovery = app(EnterpriseKitRecoveryService::class);
        $results = $recovery->registerBatch('ENT-R1-DRY2', [$clean->id, $assigned->id], [$clean->id => 'review#clean', $assigned->id => 'review#assigned'], 7, dryRun: true);
        $outcomes = collect($results)->keyBy('kit_id')->map(fn($r) => $r['outcome']);
        $this->assertSame('registered', $outcomes[$clean->id]);
        $this->assertSame('skipped_assigned', $outcomes[$assigned->id]);
        $this->assertSame($logsBefore, EnterpriseInventoryLog::count(), 'dry-run must not write any log rows');
        $this->assertFalse(EnterpriseRecoveryBatch::where('batch_id', 'ENT-R1-DRY2')->exists());
        $this->assertNull($clean->fresh()->quarantine_source);
        $this->assertNull($clean->fresh()->recovery_batch_id);
    }

    public function test_stale_probe_failure_never_overwrites_manual_quarantine(): void
    {
        config(['suzu_enterprise.health_verify_backoff_seconds' => [0, 0, 0]]);
        $kit = $this->buildReadyKit();
        $health = app(EnterpriseInventoryHealthService::class);
        $this->probe->healthy = false;
        $health->verifyKit($kit->fresh(), 'full');
        $health->verifyKit($kit->fresh(), 'full');
        $kit = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_READY, $kit->status);
        $this->assertSame(2, (int) $kit->health_fail_count);

        // An admin quarantines the kit manually while a third probe
        // is still in flight.
        app(EnterpriseInventoryService::class)->quarantineWithSource(
            $kit, 'kit.revoked', 'manual revocation by admin',
            EnterpriseInventoryKit::SOURCE_MANUAL, EnterpriseInventoryLog::ACTOR_ADMIN, 7
        );

        // The stale third failure now returns. Its verdict was formed
        // against the old READY state; it must not re-quarantine the
        // kit as a health failure nor touch the MANUAL source.
        $health->verifyKit($kit->fresh(), 'full');
        $kit = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_QUARANTINED, $kit->status);
        $this->assertSame(EnterpriseInventoryKit::SOURCE_MANUAL, $kit->quarantine_source);
        $this->assertSame(EnterpriseInventoryKit::SOURCE_MANUAL, $kit->quarantine_original_source);
    }

    public function test_stale_verifying_probe_never_promotes_episode_kit(): void
    {
        config(['suzu_enterprise.health_verify_backoff_seconds' => [0, 0, 0]]);
        $kit = $this->buildReadyKit();
        $inventory = app(EnterpriseInventoryService::class);
        $health = app(EnterpriseInventoryHealthService::class);
        // Arrange a build-flow VERIFYING kit (the state a kit sits in
        // while patrol probes verify it) via a direct status write —
        // the READY -> VERIFYING edge is not part of the state machine.
        EnterpriseInventoryKit::withoutStatusGuard(function () use ($kit) {
            $fresh = $kit->fresh();
            $fresh->status = EnterpriseInventoryKit::STATUS_VERIFYING;
            $fresh->save();
        });
        // The instance a slow patrol probe would still be holding:
        // VERIFYING, no episode.
        $staleKit = $kit->fresh();

        // Meanwhile the kit is health-quarantined and enters a
        // recovery episode.
        $inventory->transition($kit->fresh(), EnterpriseInventoryKit::STATUS_QUARANTINED, 'kit.quarantined', 'three consecutive health check failures');
        $inventory->markQuarantineSource($kit->fresh(), EnterpriseInventoryKit::SOURCE_HEALTH_FAILURE, 'three consecutive health check failures');
        app(EnterpriseKitRecoveryService::class)->startRecovery($kit->fresh());
        $episodeId = $kit->fresh()->recovery_episode_id;
        $this->assertNotNull($episodeId);

        // The stale probe now returns three passes in a row. Patrol
        // must record them as evidence only: no promotion, no
        // exception, episode untouched.
        $this->probe->healthy = true;
        $health->verifyKit($staleKit, 'full');
        $health->verifyKit($staleKit, 'full');
        $health->verifyKit($staleKit, 'full');
        $kit = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_VERIFYING, $kit->status);
        $this->assertSame($episodeId, $kit->recovery_episode_id);
    }

    public function test_replenish_lock_blocks_concurrent_build_for_same_purpose(): void
    {
        EnterpriseInventoryConfig::where('purpose_id', $this->purpose->id)->update(['target_level' => 1]);
        $this->registerRulePair();

        // DB-06: concurrency is simulated behaviourally — a builder whose
        // buildKit() re-enters replenishIfNeeded() for the same purpose
        // while the outer call is mid-build. The inner call must be refused
        // by whatever mutual-exclusion the service actually uses; the test
        // no longer copies the internal lock name 'enterprise-replenish-{id}'.
        $innerResult = 'not-called';
        $replenishment = null;
        $this->mock(\App\Services\Enterprise\EnterpriseKitBuilderService::class, function ($mock) use (&$innerResult, &$replenishment) {
            $mock->shouldReceive('buildKit')->once()->andReturnUsing(function ($purpose) use (&$innerResult, &$replenishment) {
                $innerResult = $replenishment->replenishIfNeeded($purpose);
                $group = new \App\Models\ServerGroup();
                $group->name = '[STOCK] ENT-REENTRANT';
                $group->save();
                return \App\Models\EnterpriseInventoryKit::create([
                    'purpose_id' => $purpose->id, 'stock_group_id' => $group->id,
                    'sequence' => 1, 'status' => \App\Models\EnterpriseInventoryKit::STATUS_BUILDING,
                    'build_reason' => 'replenish',
                ]);
            });
        });
        $replenishment = app(EnterpriseReplenishmentService::class);

        $built = $replenishment->replenishIfNeeded($this->purpose);
        $this->assertNotNull($built);
        $this->assertNull($innerResult, 're-entrant replenish during a build must be refused (mutex held)');
        $this->assertSame(1, EnterpriseInventoryKit::where('purpose_id', $this->purpose->id)->count());
        // Gap is now covered (in-flight BUILDING kit): no second shell.
        $this->assertNull($replenishment->replenishIfNeeded($this->purpose));
        $this->assertSame(1, EnterpriseInventoryKit::where('purpose_id', $this->purpose->id)->count());
    }
}

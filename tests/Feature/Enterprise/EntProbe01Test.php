<?php

namespace Tests\Feature\Enterprise;

use App\Jobs\EnterpriseDeliveryVerifyJob;
use App\Models\EnterpriseInventoryAlert;
use App\Models\EnterpriseInventoryKit;
use App\Models\EnterpriseInventoryLog;
use App\Models\EnterpriseOrderIntent;
use App\Models\EnterpriseRecoveryAttempt;
use App\Services\Enterprise\EnterpriseInventoryHealthService;
use App\Services\Enterprise\EnterpriseInventoryService;
use App\Services\Enterprise\EnterpriseKitRecoveryService;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Mockery;

/**
 * ENT-PROBE-01 (ENT-R4 prerequisite, P1): probe-identity lock
 * contention is an infrastructure DEFERRAL, never a health result.
 *
 * In ENT-R3, concurrent recovery drivers recorded four probe_lock
 * FAILs against kits whose checks had never executed: the patrol
 * three-strike counter, the recovery FAIL path (episode closed +
 * cooldown) and the delivery job's failure budget all treated "the
 * probe could not start" as "the kit is unhealthy". GPT's ruling:
 * keep the mutex, classify contention as wait/defer/infrastructure,
 * count it as neither PASS nor FAIL, bypass no cooldown, audit
 * everything.
 */
class EntProbe01Test extends EnterpriseTestCase
{
    private mixed $realCacheRoot = null;

    /**
     * Make the probe lock ('enterprise-probe-user') time out immediately.
     *
     * F-TP-03-05: this used to Mockery-replace the Cache facade's lock()
     * method wholesale, which hard-coupled the fixture to the facade's
     * method set — any extra Cache::get/put on the probed path would have
     * died with a mock expectation error and masked a real regression.
     * The contention now lives at the cache STORE layer: a decorator
     * delegates every store operation (get/put/forget/...) and every
     * other lock to the real store untouched, and only lock acquisition
     * for the probe lock returns the timing-out lock.
     */
    private function fakeProbeLockContention(): void
    {        // Capture the real cache manager before the facade
        // root is swapped, so restoreRealCache() can put the
        // genuine manager back (restore point kept from the
        // previous fixture form).
        $this->realCacheRoot ??= Cache::getFacadeRoot();
        $timeoutLock = Mockery::mock(Lock::class);
        $timeoutLock->shouldReceive('block')->andThrow(new LockTimeoutException('probe lock busy (test)'));
        $timeoutLock->shouldReceive('release')->andReturnTrue();
        $timeoutLock->shouldReceive('forceRelease');
        $timeoutLock->shouldReceive('owner')->andReturn('probe-contention-fixture');

        $store = new class(Cache::getStore(), $timeoutLock) implements \Illuminate\Contracts\Cache\Store, \Illuminate\Contracts\Cache\LockProvider {
            public function __construct(private object $inner, private object $timeoutLock)
            {
            }

            public function get($key)
            {
                return $this->inner->get($key);
            }

            public function many(array $keys)
            {
                return $this->inner->many($keys);
            }

            public function put($key, $value, $seconds)
            {
                return $this->inner->put($key, $value, $seconds);
            }

            public function putMany(array $values, $seconds)
            {
                return $this->inner->putMany($values, $seconds);
            }

            public function increment($key, $value = 1)
            {
                return $this->inner->increment($key, $value);
            }

            public function decrement($key, $value = 1)
            {
                return $this->inner->decrement($key, $value);
            }

            public function forever($key, $value)
            {
                return $this->inner->forever($key, $value);
            }

            public function forget($key)
            {
                return $this->inner->forget($key);
            }

            public function flush()
            {
                return $this->inner->flush();
            }

            public function getPrefix()
            {
                return $this->inner->getPrefix();
            }

            public function lock($name, $seconds = 0, $owner = null)
            {
                if ($name === 'enterprise-probe-user') {
                    return $this->timeoutLock;
                }
                return $this->inner->lock($name, $seconds, $owner);
            }

            public function restoreLock($name, $owner)
            {
                return $this->inner->restoreLock($name, $owner);
            }
        };
        Cache::swap(new \Illuminate\Cache\Repository($store));
    }

    /**
     * Undo fakeProbeLockContention(): put the real cache manager back
     * behind the Cache facade so later probes in the same test run
     * against the real store again.
     */
    private function restoreRealCache(): void
    {
        Cache::swap($this->realCacheRoot);
    }

    /** Build a READY kit, then fail it three times so health quarantines it (same recipe as the R1 suite). */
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

    public function test_probe_kit_classifies_lock_contention_as_deferred(): void
    {
        $kit = $this->buildReadyKit();
        $this->fakeProbeLockContention();

        $result = app(EnterpriseInventoryHealthService::class)->probeKit($kit->fresh(), 'full');

        $this->assertFalse($result['ok']);
        $this->assertTrue($result['deferred'] ?? false);
        $lockChecks = collect($result['checks'])->where('name', 'probe_lock')->values();
        $this->assertCount(1, $lockChecks);
        $this->assertSame('infrastructure', $lockChecks[0]['classification'] ?? null);
        $this->assertTrue(
            EnterpriseInventoryLog::where('kit_id', $kit->id)->where('event', 'health.probe_deferred')->exists(),
            'contention must be audited on the kit log'
        );
    }

    public function test_patrol_verify_deferred_writes_no_health_truth(): void
    {
        $kit = $this->buildReadyKit();
        $before = $kit->fresh();
        $failLogsBefore = EnterpriseInventoryLog::where('kit_id', $kit->id)->where('event', 'health.full.fail')->count();
        $this->fakeProbeLockContention();

        $result = app(EnterpriseInventoryHealthService::class)->verifyKit($kit->fresh(), 'full');

        $this->assertFalse($result['ok']);
        $this->assertTrue($result['deferred'] ?? false);
        $after = $kit->fresh();
        // No health truth moved: fail counter, probe timestamps and
        // status are exactly as before, and no pass/fail log landed —
        // three deferred patrols in a row must never quarantine.
        $this->assertSame(0, (int) $after->health_fail_count);
        $this->assertSame(
            $before->last_probe_at?->toDateTimeString(),
            $after->last_probe_at?->toDateTimeString()
        );
        $this->assertSame(EnterpriseInventoryKit::STATUS_READY, $after->status);
        $this->assertSame(
            $failLogsBefore,
            EnterpriseInventoryLog::where('kit_id', $kit->id)->where('event', 'health.full.fail')->count()
        );
        $this->assertTrue(
            EnterpriseInventoryLog::where('kit_id', $kit->id)->where('event', 'health.full.deferred')->exists()
        );
    }

    public function test_recovery_round_deferred_keeps_episode_open_and_streak_intact(): void
    {
        $kit = $this->quarantinedByHealthKit();
        $recovery = app(EnterpriseKitRecoveryService::class);
        $recovery->startRecovery($kit);
        $episodeId = $kit->fresh()->recovery_episode_id;
        $this->assertNotNull($episodeId);

        // Round 1: the probe is deferred by lock contention. The
        // deferred result is produced by the REAL health service
        // (F-TP-03-06): the recovery service consumes the actual
        // probeKit() return shape, not a hand-written copy of it, so a
        // contract drift in probeKit() fails this test instead of
        // passing against a stale fixture shape.
        $this->fakeProbeLockContention();
        $deferredRecovery = new EnterpriseKitRecoveryService(
            app(EnterpriseInventoryService::class),
            app(EnterpriseInventoryHealthService::class)
        );
        $out = $deferredRecovery->runRound($kit->fresh());
        $this->restoreRealCache();
        $this->assertSame('deferred', $out['outcome']);

        $kitNow = $kit->fresh();
        $this->assertSame(EnterpriseInventoryKit::STATUS_VERIFYING, $kitNow->status);
        $this->assertSame($episodeId, $kitNow->recovery_episode_id);
        $this->assertNull($kitNow->recovery_cooldown_until);
        $attempt = EnterpriseRecoveryAttempt::where('kit_id', $kit->id)->orderBy('round_no')->first();
        $this->assertSame(EnterpriseRecoveryAttempt::OUTCOME_DEFERRED, $attempt->outcome);
        $this->assertNotNull($attempt->finished_at);

        // Rounds 2–4 with the real (healthy) probe: three PASSes must
        // complete the episode — the DEFERRED round neither counts as
        // a pass nor breaks the streak.
        foreach ([2, 3, 4] as $round) {
            $this->travel(5)->minutes();
            $res = $recovery->runRound($kit->fresh());
            $this->assertSame($round < 4 ? 'round_passed' : 'completed', $res['outcome'], "round {$round}");
        }
        $this->assertSame(EnterpriseInventoryKit::STATUS_READY, $kit->fresh()->status);
        $outcomes = EnterpriseRecoveryAttempt::where('kit_id', $kit->id)->orderBy('round_no')->pluck('outcome')->all();
        $this->assertSame(
            [EnterpriseRecoveryAttempt::OUTCOME_DEFERRED, EnterpriseRecoveryAttempt::OUTCOME_PASS, EnterpriseRecoveryAttempt::OUTCOME_PASS, EnterpriseRecoveryAttempt::OUTCOME_PASS],
            $outcomes
        );
    }

    public function test_verify_delivery_deferred_is_not_a_delivery_failure(): void
    {
        $kit = $this->buildReadyKit();
        $this->fakeProbeLockContention();

        $result = app(EnterpriseInventoryHealthService::class)->verifyDelivery($kit->fresh());

        $this->assertFalse($result['ok']);
        $this->assertTrue($result['deferred'] ?? false);
        $this->assertTrue(
            EnterpriseInventoryLog::where('kit_id', $kit->id)->where('event', 'delivery.probe_deferred')->exists()
        );
        $this->assertFalse(
            EnterpriseInventoryLog::where('kit_id', $kit->id)->where('event', 'delivery.verify.fail')->exists()
        );
    }

    public function test_delivery_job_requeues_deferred_without_consuming_attempt_budget(): void
    {
        Queue::fake();
        $kit = $this->buildReadyKit();
        $user = $this->makeUser();
        $intent = EnterpriseOrderIntent::create([
            'user_id' => $user->id,
            'purpose_id' => $kit->purpose_id,
            'kit_id' => $kit->id,
            'status' => EnterpriseOrderIntent::STATUS_RESERVED,
        ]);
        // Real verifyDelivery() under lock contention produces the
        // deferred result the job consumes (F-TP-03-06).
        $this->fakeProbeLockContention();

        $deadlineWindow = (int) config('suzu_enterprise.delivery_verify_defer_deadline_seconds', 3600);
        $before = time();
        (new EnterpriseDeliveryVerifyJob($kit->id, $intent->id, 1))->handle(app(EnterpriseInventoryHealthService::class));
        $after = time();

        // Same attempt re-queued (attempt stays 1), intent untouched,
        // no exhaustion alert. R4-M02: the deferral counter and the
        // wall-clock deadline travel with the re-queued job.
        // F-TP-03-07: the deadline must be the anchor created at this
        // first deferral — now + the configured window, within the
        // wall-clock bounds of this handle() call. A job that re-anchored
        // the deadline to an arbitrary future time (silently resetting
        // the deferral budget) would fall outside this window.
        Queue::assertPushed(EnterpriseDeliveryVerifyJob::class, function ($job) use ($before, $after, $deadlineWindow) {
            return $job->attempt === 1 && $job->deferrals === 1
                && $job->deferDeadline !== null
                && $job->deferDeadline >= $before + $deadlineWindow
                && $job->deferDeadline <= $after + $deadlineWindow;
        });
        $this->assertSame(EnterpriseOrderIntent::STATUS_RESERVED, $intent->fresh()->status);
        $this->assertSame(0, EnterpriseInventoryAlert::where('kit_id', $kit->id)
            ->where('alert_type', EnterpriseInventoryAlert::TYPE_DELIVERY_VERIFY_FAILED)->count());
    }

    public function test_delivery_job_deferred_exhaustion_alerts_and_stops(): void
    {
        Queue::fake();
        config(['suzu_enterprise.delivery_verify_max_deferrals' => 2]);
        $kit = $this->buildReadyKit();
        $user = $this->makeUser();
        $intent = EnterpriseOrderIntent::create([
            'user_id' => $user->id,
            'purpose_id' => $kit->purpose_id,
            'kit_id' => $kit->id,
            'status' => EnterpriseOrderIntent::STATUS_RESERVED,
        ]);
        $this->fakeProbeLockContention();

        // Already deferred twice; the next deferral exceeds the budget.
        (new EnterpriseDeliveryVerifyJob($kit->id, $intent->id, 1, 2, time() + 3600))->handle(app(EnterpriseInventoryHealthService::class));

        // Chain stops: nothing re-queued, dedicated deferral alert
        // raised, intent left RESERVED (not health-failed).
        Queue::assertNotPushed(EnterpriseDeliveryVerifyJob::class);
        $this->assertSame(EnterpriseOrderIntent::STATUS_RESERVED, $intent->fresh()->status);
        $this->assertSame(1, EnterpriseInventoryAlert::where('kit_id', $kit->id)
            ->where('alert_type', EnterpriseInventoryAlert::TYPE_DELIVERY_VERIFY_DEFERRED)->count());
        $this->assertSame(0, EnterpriseInventoryAlert::where('kit_id', $kit->id)
            ->where('alert_type', EnterpriseInventoryAlert::TYPE_DELIVERY_VERIFY_FAILED)->count());
        $this->assertTrue(
            EnterpriseInventoryLog::where('kit_id', $kit->id)->where('event', 'delivery.verify.deferred_exhausted')->exists()
        );
    }

    public function test_delivery_job_ignores_terminal_intent(): void
    {
        Queue::fake();
        $kit = $this->buildReadyKit();
        $user = $this->makeUser();
        $intent = EnterpriseOrderIntent::create([
            'user_id' => $user->id,
            'purpose_id' => $kit->purpose_id,
            'kit_id' => $kit->id,
            'status' => EnterpriseOrderIntent::STATUS_DELIVERED,
        ]);
        // A late duplicate job whose probe reports failure must not
        // alert or retry: the delivery already succeeded.
        $healthMock = Mockery::mock(EnterpriseInventoryHealthService::class);
        $healthMock->shouldReceive('verifyDelivery')->never();

        (new EnterpriseDeliveryVerifyJob($kit->id, $intent->id, 5))->handle($healthMock);

        Queue::assertNotPushed(EnterpriseDeliveryVerifyJob::class);
        $this->assertSame(0, EnterpriseInventoryAlert::where('kit_id', $kit->id)->count());
        $this->assertSame(EnterpriseOrderIntent::STATUS_DELIVERED, $intent->fresh()->status);
    }

    public function test_delivery_job_commit_blocked_when_intent_delivered_mid_execution(): void
    {
        Queue::fake();
        $kit = $this->buildReadyKit();
        $user = $this->makeUser();
        $intent = EnterpriseOrderIntent::create([
            'user_id' => $user->id,
            'purpose_id' => $kit->purpose_id,
            'kit_id' => $kit->id,
            'status' => EnterpriseOrderIntent::STATUS_RESERVED,
        ]);
        // R4-M02-R1: a concurrent job commits DELIVERED while this job
        // is still probing; this job's probe then reports failure at
        // the final attempt. The locked re-verification must suppress
        // the failure alert and any further dispatch.
        $healthMock = Mockery::mock(EnterpriseInventoryHealthService::class);
        $healthMock->shouldReceive('verifyDelivery')->andReturnUsing(function () use ($intent) {
            EnterpriseOrderIntent::whereKey($intent->id)
                ->update(['status' => EnterpriseOrderIntent::STATUS_DELIVERED]);
            return ['ok' => false, 'checks' => [['name' => 'delivery204_primary', 'ok' => false, 'detail' => 'late failure']]];
        });

        (new EnterpriseDeliveryVerifyJob($kit->id, $intent->id, 5))->handle($healthMock);

        Queue::assertNotPushed(EnterpriseDeliveryVerifyJob::class);
        $this->assertSame(EnterpriseOrderIntent::STATUS_DELIVERED, $intent->fresh()->status);
        $this->assertSame(0, EnterpriseInventoryAlert::where('kit_id', $kit->id)
            ->where('alert_type', EnterpriseInventoryAlert::TYPE_DELIVERY_VERIFY_FAILED)->count());
    }

    public function test_delivery_job_deferred_commit_blocked_when_intent_delivered_mid_execution(): void
    {
        Queue::fake();
        config(['suzu_enterprise.delivery_verify_max_deferrals' => 2]);
        $kit = $this->buildReadyKit();
        $user = $this->makeUser();
        $intent = EnterpriseOrderIntent::create([
            'user_id' => $user->id,
            'purpose_id' => $kit->purpose_id,
            'kit_id' => $kit->id,
            'status' => EnterpriseOrderIntent::STATUS_RESERVED,
        ]);
        $healthMock = Mockery::mock(EnterpriseInventoryHealthService::class);
        $healthMock->shouldReceive('verifyDelivery')->andReturnUsing(function () use ($intent) {
            EnterpriseOrderIntent::whereKey($intent->id)
                ->update(['status' => EnterpriseOrderIntent::STATUS_DELIVERED]);
            return ['ok' => false, 'deferred' => true, 'checks' => [['name' => 'probe_lock', 'ok' => false, 'classification' => 'infrastructure', 'detail' => 'lock contention']]];
        });

        // Deferral budget already at the cap: without the locked gate
        // this would raise the deferred-exhaustion alert.
        (new EnterpriseDeliveryVerifyJob($kit->id, $intent->id, 1, 2, time() + 3600))->handle($healthMock);

        Queue::assertNotPushed(EnterpriseDeliveryVerifyJob::class);
        $this->assertSame(0, EnterpriseInventoryAlert::where('kit_id', $kit->id)
            ->where('alert_type', EnterpriseInventoryAlert::TYPE_DELIVERY_VERIFY_DEFERRED)->count());
    }

    public function test_delivery_job_duplicate_deferred_exhaustion_raises_single_alert(): void
    {
        Queue::fake();
        config(['suzu_enterprise.delivery_verify_max_deferrals' => 2]);
        $kit = $this->buildReadyKit();
        $user = $this->makeUser();
        $intent = EnterpriseOrderIntent::create([
            'user_id' => $user->id,
            'purpose_id' => $kit->purpose_id,
            'kit_id' => $kit->id,
            'status' => EnterpriseOrderIntent::STATUS_RESERVED,
        ]);
        $this->fakeProbeLockContention();

        // Two independent chains hit exhaustion for the same intent:
        // exactly one OPEN deferred alert may exist.
        (new EnterpriseDeliveryVerifyJob($kit->id, $intent->id, 1, 2, time() + 3600))->handle(app(EnterpriseInventoryHealthService::class));
        (new EnterpriseDeliveryVerifyJob($kit->id, $intent->id, 1, 2, time() + 3600))->handle(app(EnterpriseInventoryHealthService::class));

        $this->assertSame(1, EnterpriseInventoryAlert::where('kit_id', $kit->id)
            ->where('alert_type', EnterpriseInventoryAlert::TYPE_DELIVERY_VERIFY_DEFERRED)
            ->where('status', EnterpriseInventoryAlert::STATUS_OPEN)->count());
        // F-TP-03-08: the OPEN count alone would also pass if the
        // implementation first raised two alerts and closed one of them;
        // the idempotence claim is that exactly one such alert EXISTS.
        $this->assertSame(1, EnterpriseInventoryAlert::where('kit_id', $kit->id)
            ->where('alert_type', EnterpriseInventoryAlert::TYPE_DELIVERY_VERIFY_DEFERRED)->count(),
            'exactly one deferred-exhaustion alert may be created in total, not merely left open');
    }

    public function test_delivery_job_failure_advance_carries_deferral_budget(): void
    {
        Queue::fake();
        $kit = $this->buildReadyKit();
        $user = $this->makeUser();
        $intent = EnterpriseOrderIntent::create([
            'user_id' => $user->id,
            'purpose_id' => $kit->purpose_id,
            'kit_id' => $kit->id,
            'status' => EnterpriseOrderIntent::STATUS_RESERVED,
        ]);
        // Real verifyDelivery() failure shape: the fake probe is
        // unhealthy, so the real service reports ok=false with its own
        // check rows (F-TP-03-06).
        $this->probe->healthy = false;
        $deadline = time() + 1800;

        (new EnterpriseDeliveryVerifyJob($kit->id, $intent->id, 1, 3, $deadline))->handle(app(EnterpriseInventoryHealthService::class));

        // R4-M02-R1: advancing to attempt 2 must NOT reset the
        // chain-wide deferral budget or its deadline.
        Queue::assertPushed(EnterpriseDeliveryVerifyJob::class, function ($job) use ($deadline) {
            return $job->attempt === 2 && $job->deferrals === 3 && $job->deferDeadline === $deadline;
        });
    }

    public function test_delivery_job_past_deadline_real_failure_stops_chain(): void
    {
        Queue::fake();
        $kit = $this->buildReadyKit();
        $user = $this->makeUser();
        $intent = EnterpriseOrderIntent::create([
            'user_id' => $user->id,
            'purpose_id' => $kit->purpose_id,
            'kit_id' => $kit->id,
            'status' => EnterpriseOrderIntent::STATUS_RESERVED,
        ]);
        $this->probe->healthy = false;

        // R4-M02-R2: contention earlier in the chain anchored a
        // deadline that has now passed; a real failure result must
        // not advance the chain — it ends as a deferral timeout.
        (new EnterpriseDeliveryVerifyJob($kit->id, $intent->id, 1, 2, time() - 10))->handle(app(EnterpriseInventoryHealthService::class));

        Queue::assertNotPushed(EnterpriseDeliveryVerifyJob::class);
        $this->assertSame(EnterpriseOrderIntent::STATUS_RESERVED, $intent->fresh()->status);
        $this->assertSame(1, EnterpriseInventoryAlert::where('kit_id', $kit->id)
            ->where('alert_type', EnterpriseInventoryAlert::TYPE_DELIVERY_VERIFY_DEFERRED)->count());
        $this->assertSame(0, EnterpriseInventoryAlert::where('kit_id', $kit->id)
            ->where('alert_type', EnterpriseInventoryAlert::TYPE_DELIVERY_VERIFY_FAILED)->count());
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}

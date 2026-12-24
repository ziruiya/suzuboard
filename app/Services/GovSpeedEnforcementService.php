<?php

namespace App\Services;

use App\Models\Server;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Utils\CacheKey;

/**
 * SB-GOV G1: automatic speed-limit enforcement state machine.
 *
 * Truth lives in suzu_gov_speed_overrides; User.speed_limit is never
 * written. NORMAL -> LIMITED is created inside a transaction when the
 * rolling 24h usage is strictly greater than the threshold. During
 * LIMITED, rechecks never extend the expiry. At expiry the row is
 * re-evaluated under its row lock: still over -> expires_at += 24h
 * (repeated until in the future, so there is no recovery gap); under
 * -> released, and the effective speed falls back to the plan's
 * current limit at sync assembly time.
 *
 * LIMITED can also end through an administrator release with suppression.
 * A user on an exempt plan can leave LIMITED through an exemption release.
 * Suppression lasts until the original expires_at, when normal rules
 * resume and a new generation may limit the user again.
 *
 * Q2 freshness budget: if the G0 projection is stale or accounted
 * batches are waiting beyond budget, the round is skipped fail-open
 * (no governance decision on incomplete data) and the skip is
 * audited internally.
 *
 * Concurrency (G1-R1 P0-03): every state write is generation-gated —
 * the decision's snapshot (generation + expires_at) is re-verified
 * against the row under its lock, the expiry decision recomputes
 * usage inside the transaction, and first-creation handles the
 * unique-key race explicitly. A stale executor can never write into
 * a newer generation.
 *
 * Decision time (G1-R3 P0-03-R2): evaluated_at is monotone — a write
 * whose decision time is older than the row's evaluated_at is
 * discarded even when its snapshot CAS passes (an executor that read
 * the row AFTER a newer executor committed holds a fresh snapshot
 * but an old decision time). And every decision has a bounded
 * validity: if the transaction runs more than
 * gov.decision_validity_seconds after the decision time, the round
 * is discarded instead of landing anchored to an old window; the
 * next scheduled round re-decides at a fresh time point.
 *
 * Zero-notification red line: this service writes only the two gov
 * tables and never touches the User model, mail, Telegram, in-site
 * notices or any order/plan event.
 */
class GovSpeedEnforcementService
{
    /**
     * Injectable decision clock (G1-R3 P0-03-R2): transactional
     * writes compare the executor's decision time against the time
     * the transaction actually runs, so tests can simulate a delayed
     * executor deterministically. Null = wall clock.
     *
     * @var null|\Closure(): int
     */
    private ?\Closure $clockResolver = null;

    public function setClockResolver(?callable $resolver): void
    {
        $this->clockResolver = $resolver === null ? null : \Closure::fromCallable($resolver);
    }

    private function transactionNow(): int
    {
        return $this->clockResolver ? (int) ($this->clockResolver)() : now()->timestamp;
    }

    /**
     * Bounded decision validity (G1-R3 P0-03-R2): true when the
     * transaction is running more than decision_validity_seconds
     * after the round's decision time — the decision is expired and
     * its write must be discarded, never landed on an old anchor.
     */
    private function decisionExpired(int $now): bool
    {
        // F-P-21-01: a missing/invalid validity config must never
        // collapse to 0 — with validity 0 every decision older than
        // one second is "expired" and all four state-write paths
        // silently discard their rounds (fail-closed governance
        // outage with no signal). Fall back to the frozen design
        // default (config/gov.php ships 120) and say so in the log.
        $validity = config('gov.decision_validity_seconds');
        if (!is_numeric($validity) || (int) $validity <= 0) {
            Log::warning('governance: gov.decision_validity_seconds missing or invalid, falling back to 120', [
                'configured' => $validity,
            ]);
            $validity = 120;
        }
        return $this->transactionNow() - $now > (int) $validity;
    }

    public function evaluate(?int $now = null): array
    {
        $now ??= now()->timestamp;
        $summary = [
            'status' => 'ok',
            'limited_new' => 0,
            'extended' => 0,
            'released' => 0,
            'exempt_released' => 0,
            'active' => 0,
            'downgrade_alerts' => 0,
        ];

        if ($skipReason = $this->freshnessGate($now)) {
            $this->auditSkip($now, $skipReason);
            $summary['status'] = 'skipped';
            $summary['reason'] = $skipReason;
            return $summary;
        }

        $threshold = (int) config('gov.threshold_bytes');
        $window = (int) config('gov.window_seconds');

        $limitedRows = DB::table('suzu_gov_speed_overrides')
            ->where('status', 'LIMITED')->orderBy('user_id')->get();
        $limitedByUser = $limitedRows->keyBy('user_id');

        // Rule v2 R2 (GPT M-02): enforcement sums verified-raw events
        // only. Unverified amounts (bytes_basis = BASIS_UNVERIFIED) are
        // never evidence — they cannot trigger, extend, or sustain a
        // limit, in either direction.
        $overThreshold = DB::table('suzu_gov_usage_events')
            ->where('bytes_basis', GovUsageService::BASIS_RAW)
            ->where('collected_to', '>', $now - $window)
            ->where('collected_to', '<=', $now)
            ->groupBy('user_id')
            ->havingRaw('SUM(bytes_up + bytes_down) > ?', [$threshold])
            ->selectRaw('user_id, SUM(bytes_up + bytes_down) AS total')
            ->pluck('total', 'user_id');

        $relevantIds = $overThreshold->keys()->merge($limitedRows->pluck('user_id'))->unique()->values();
        $totals = $relevantIds->isEmpty() ? collect() : DB::table('suzu_gov_usage_events')
            ->where('bytes_basis', GovUsageService::BASIS_RAW)
            ->whereIn('user_id', $relevantIds)
            ->where('collected_to', '>', $now - $window)
            ->where('collected_to', '<=', $now)
            ->groupBy('user_id')
            ->selectRaw('user_id, SUM(bytes_up + bytes_down) AS total')
            ->pluck('total', 'user_id');

        $exemptUsers = $this->exemptAmong($relevantIds->all());
        foreach ($limitedRows as $row) {
            if (isset($exemptUsers[$row->user_id])) {
                if ($this->releaseExempt($row, $now)) {
                    $summary['released']++;
                    $summary['exempt_released']++;
                }
                continue;
            }
            $total = (int) ($totals[$row->user_id] ?? 0);
            if ((int) $row->expires_at > $now) {
                // Refresh is generation-gated like every other
                // write (G1-R1 P0-03): a stale snapshot must never
                // overwrite a newer generation's state.
                if ($this->refreshLimited($row, $total, $now)) {
                    $summary['active']++;
                }
                continue;
            }
            $outcome = $this->reevaluateExpired($row, $now);
            if ($outcome === 'extended') {
                $summary['extended']++;
                $summary['active']++;
            } elseif ($outcome === 'released_exempt') {
                $summary['released']++;
                $summary['exempt_released']++;
            } elseif ($outcome === 'released') {
                $summary['released']++;
            }
        }

        // F-P-21-02: suppression is resolved for all candidates in
        // two batched queries (overrides + latest audit event per
        // override), not one suppressionUntil() call per candidate
        // (which cost two queries per user on the main path).
        $suppressed = $this->suppressionUntilBatch($overThreshold->keys()->map(fn ($id) => (int) $id)->all(), $now);
        $overThreshold = $overThreshold->reject(function ($total, $userId) use ($exemptUsers, $suppressed) {
            return isset($exemptUsers[$userId]) || ($suppressed[(int) $userId] ?? null) !== null;
        });
        foreach ($overThreshold as $userId => $total) {
            if ($limitedByUser->has($userId)) {
                continue;
            }
            // limitUser re-verifies the trigger inside its own
            // transaction; the discovery total above is only a
            // candidate filter (G1-R2 P0-03-R1 residual B).
            if ($this->limitUser((int) $userId, $now)) {
                $summary['limited_new']++;
                $summary['active']++;
            }
        }

        $summary['downgrade_alerts'] = $this->downgradeAlerts($now);

        return $summary;
    }

    public function exemptPlanIds(): array
    {
        return array_values(array_unique(array_filter(array_map('intval', (array) config('gov.exempt_plan_ids')))));
    }

    public function isExemptUser(int $userId): bool
    {
        return isset($this->exemptAmong([$userId])[$userId]);
    }

    private function exemptAmong(array $userIds): array
    {
        $planIds = $this->exemptPlanIds();
        if (!$userIds || !$planIds) {
            return [];
        }

        $ids = DB::table('v2_user')->whereIn('id', $userIds)->whereIn('plan_id', $planIds)->pluck('id');
        return array_fill_keys($ids->map(fn ($id) => (int) $id)->all(), true);
    }

    public function releaseExempt(object $snapshot, int $now): bool
    {
        return DB::transaction(function () use ($snapshot, $now) {
            $row = DB::table('suzu_gov_speed_overrides')->where('id', $snapshot->id)->lockForUpdate()->first();
            if (!$row || $row->status !== 'LIMITED' || $row->status !== $snapshot->status
                || (int) $row->generation !== (int) $snapshot->generation
                || (int) $row->expires_at !== (int) $snapshot->expires_at
                || $now < (int) $row->evaluated_at || $this->decisionExpired($now)) {
                return false;
            }

            return $this->releaseIfExempt($row, $now);
        });
    }

    private function releaseIfExempt(object $row, int $now): bool
    {
        $planId = (int) DB::table('v2_user')->where('id', $row->user_id)->value('plan_id');
        if (!in_array($planId, $this->exemptPlanIds(), true)) {
            return false;
        }
        DB::table('suzu_gov_speed_overrides')->where('id', $row->id)->update([
            'status' => 'RELEASED',
            'released_at' => $now,
            'evaluated_at' => $now,
            'updated_at' => now(),
        ]);
        $this->audit($row, 'released_exempt', 'LIMITED', 'RELEASED', (int) $row->observed_24h_bytes, $now,
            json_encode(['reason' => 'exempt_plan', 'plan_id' => $planId]));
        return true;
    }

    public function releaseByAdmin(
        int $userId,
        int $adminId,
        int $expectedGeneration,
        int $expectedExpiresAt,
        ?int $now = null
    ): array {
        $now ??= now()->timestamp;
        return DB::transaction(function () use ($userId, $adminId, $expectedGeneration, $expectedExpiresAt, $now) {
            $row = DB::table('suzu_gov_speed_overrides')->where('user_id', $userId)->lockForUpdate()->first();
            if (!$row || $row->status !== 'LIMITED') {
                return ['released' => false, 'reason' => 'not_limited'];
            }
            if ((int) $row->generation !== $expectedGeneration || (int) $row->expires_at !== $expectedExpiresAt) {
                return ['released' => false, 'reason' => 'stale_cycle'];
            }
            if ($now < (int) $row->evaluated_at) {
                return ['released' => false, 'reason' => 'stale_decision'];
            }
            // F-P-21-03: the bounded-validity invariant in the class
            // header ("every decision has a bounded validity") binds
            // this path too — the other four write paths all check
            // decisionExpired; the admin release was the only one
            // missing it.
            if ($this->decisionExpired($now)) {
                return ['released' => false, 'reason' => 'stale_decision'];
            }

            $expiresAt = (int) $row->expires_at;
            DB::table('suzu_gov_speed_overrides')->where('id', $row->id)->update([
                'status' => 'RELEASED',
                'released_at' => $now,
                'evaluated_at' => $now,
                'updated_at' => now(),
            ]);
            $this->audit($row, 'admin_released', 'LIMITED', 'RELEASED', (int) $row->observed_24h_bytes, $now,
                json_encode(['admin_id' => $adminId, 'suppressed_until' => $expiresAt, 'generation' => $expectedGeneration]));
            return ['released' => true, 'suppressed_until' => $expiresAt];
        });
    }

    public function suppressionUntil(int $userId, int $now): ?int
    {
        $row = DB::table('suzu_gov_speed_overrides')->where('user_id', $userId)->first();
        return $this->suppressionUntilForRow($row, $now);
    }

    /**
     * Batched twin of suppressionUntil() (F-P-21-02): same semantics
     * (RELEASED row whose original expiry is still ahead AND whose
     * latest audit event for the current generation is
     * admin_released), resolved for many users with two queries.
     *
     * @return array<int, int|null> user_id => suppressed_until
     */
    private function suppressionUntilBatch(array $userIds, int $now): array
    {
        if (!$userIds) {
            return [];
        }
        $rows = DB::table('suzu_gov_speed_overrides')->whereIn('user_id', $userIds)->get();
        $released = $rows->filter(fn ($row) => $row->status === 'RELEASED' && (int) $row->expires_at > $now);
        if ($released->isEmpty()) {
            return [];
        }
        $latestEvent = [];
        DB::table('suzu_gov_speed_audit')
            ->whereIn('override_id', $released->pluck('id')->all())
            ->orderByDesc('id')->get(['override_id', 'generation', 'event'])
            ->each(function ($audit) use (&$latestEvent) {
                // Rows arrive newest-first; the first sighting per
                // (override, generation) is the latest event.
                $latestEvent[$audit->override_id . ':' . $audit->generation] ??= $audit->event;
            });
        $result = [];
        foreach ($released as $row) {
            $result[(int) $row->user_id] = ($latestEvent[$row->id . ':' . $row->generation] ?? null) === 'admin_released'
                ? (int) $row->expires_at
                : null;
        }
        return $result;
    }

    private function suppressionUntilForRow(?object $row, int $now): ?int
    {
        if (!$row || $row->status !== 'RELEASED' || (int) $row->expires_at <= $now) {
            return null;
        }
        $event = DB::table('suzu_gov_speed_audit')
            ->where('override_id', $row->id)->where('generation', $row->generation)
            ->orderByDesc('id')->value('event');
        return $event === 'admin_released' ? (int) $row->expires_at : null;
    }

    private function freshnessGate(int $now): ?string
    {
        $state = DB::table('suzu_gov_projection_state')->where('id', 1)->first();
        if (!$state || $state->last_run_at === null) {
            return 'projector_never_ran';
        }
        if ($now - (int) $state->last_run_at > (int) config('gov.projector_max_lag_seconds')) {
            return 'projector_stale';
        }
        $backlogCutoff = $now - (int) config('gov.backlog_max_age_seconds');
        $hasOldBacklog = DB::table('suzu_gov_applied_batches')
            ->whereNotNull('accounted_at')
            ->where('accounted_at', '<', $backlogCutoff)
            ->whereNotExists(function ($query) {
                $query->select('source_id')->from('suzu_gov_projected_batches')
                    ->whereColumn('source_id', 'suzu_gov_applied_batches.id');
            })
            ->exists();
        if ($hasOldBacklog) {
            return 'projector_backlog';
        }
        return null;
    }

    private function auditSkip(int $now, string $reason): void
    {
        // F-P-21-04: the exists-then-insert dedupe was a non-atomic
        // check-then-act — two concurrent evaluate() rounds could
        // both pass the exists check and double-write the skip row
        // (the audit table has no unique constraint to catch it).
        // Serialise the check+insert under a cache lock keyed by the
        // reason; a round that cannot take the lock in time stands
        // down (another round is recording the same skip).
        try {
            Cache::lock('gov_audit_skip_' . hash('sha256', $reason), 10)->block(5, function () use ($now, $reason) {
                $recent = DB::table('suzu_gov_speed_audit')
                    ->where('event', 'evaluation_skipped')
                    ->where('detail', $reason)
                    ->where('created_at', '>', $now - 600)
                    ->exists();
                if ($recent) {
                    return;
                }
                DB::table('suzu_gov_speed_audit')->insert([
                    'event' => 'evaluation_skipped',
                    'detail' => $reason,
                    'created_at' => $now,
                ]);
            });
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            // Another executor is recording this skip concurrently.
        }
    }

    /**
     * Refresh the observed usage of a LIMITED row that has not yet
     * expired. Generation-gated (G1-R1 P0-03): the write lands only if
     * the locked row is still the exact generation and expiry the
     * decision was based on; a stale executor's snapshot is discarded,
     * never written into a newer generation.
     *
     * Same-generation monotonicity (G1-R2 P0-03-R1 residual A): the
     * snapshot's evaluated_at must also still match the locked row —
     * a compare-and-swap on (generation, expires_at, evaluated_at).
     * If another executor already refreshed this generation, an older
     * round's observation can no longer overwrite the newer one.
     * Same-second semantics: when the previous refresh landed in the
     * same second the snapshot was taken, evaluated_at is identical
     * by construction and the two refreshes are the same decision
     * round over the same window second — last-writer-wins inside
     * that second is accepted and harmless.
     */
    public function refreshLimited(object $snapshot, int $total, int $now): bool
    {
        return DB::transaction(function () use ($snapshot, $total, $now) {
            $row = DB::table('suzu_gov_speed_overrides')->where('id', $snapshot->id)->lockForUpdate()->first();
            if (!$row || $row->status !== 'LIMITED'
                || (int) $row->generation !== (int) $snapshot->generation
                || (int) $row->expires_at !== (int) $snapshot->expires_at
                || (int) $row->evaluated_at !== (int) $snapshot->evaluated_at
                || (int) $row->expires_at <= $now) {
                return false;
            }
            // Decision-time monotonicity + validity (G1-R3
            // P0-03-R2): the CAS above compares the snapshot against
            // the row, but an executor that read its snapshot AFTER
            // a newer executor committed passes it while holding an
            // older decision time — writing would move evaluated_at
            // backwards. Discard such rounds, and discard rounds
            // whose bounded validity has expired. Same-second
            // equality is the accepted last-writer-wins case, not a
            // regression.
            if ($now < (int) $row->evaluated_at || $this->decisionExpired($now)) {
                return false;
            }
            DB::table('suzu_gov_speed_overrides')->where('id', $row->id)->update([
                'observed_24h_bytes' => $total,
                'evaluated_at' => $now,
                'updated_at' => now(),
            ]);
            return true;
        });
    }

    /**
     * Re-evaluate an expired LIMITED row. Generation-gated (G1-R1
     * P0-03): the locked row must still be the snapshot's generation
     * with the snapshot's expiry, and the usage total is recomputed
     * INSIDE the transaction so the extend/release decision is bound
     * to the locked state, not to a stale outside read.
     */
    public function reevaluateExpired(object $snapshot, int $now): ?string
    {
        $threshold = (int) config('gov.threshold_bytes');
        $period = (int) config('gov.period_seconds');
        $window = (int) config('gov.window_seconds');
        return DB::transaction(function () use ($snapshot, $now, $threshold, $period, $window) {
            $row = DB::table('suzu_gov_speed_overrides')->where('id', $snapshot->id)->lockForUpdate()->first();
            if (!$row || $row->status !== 'LIMITED'
                || (int) $row->generation !== (int) $snapshot->generation
                || (int) $row->expires_at !== (int) $snapshot->expires_at
                || (int) $row->expires_at > $now) {
                return null;
            }
            // Decision-time monotonicity + validity (G1-R3
            // P0-03-R2): an expiry decision anchored to an old or
            // expired decision time is discarded; the next round
            // re-decides at a fresh time point.
            if ($now < (int) $row->evaluated_at || $this->decisionExpired($now)) {
                return null;
            }
            if ($this->releaseIfExempt($row, $now)) {
                return 'released_exempt';
            }
            $total = (int) DB::table('suzu_gov_usage_events')
                ->where('bytes_basis', GovUsageService::BASIS_RAW)
                ->where('user_id', $row->user_id)
                ->where('collected_to', '>', $now - $window)
                ->where('collected_to', '<=', $now)
                ->sum(DB::raw('bytes_up + bytes_down'));
            $overrideId = (int) $row->id;
            if ($total > $threshold) {
                $expiresAt = (int) $row->expires_at;
                $periods = 0;
                while ($expiresAt <= $now) {
                    $expiresAt += $period;
                    $periods++;
                }
                DB::table('suzu_gov_speed_overrides')->where('id', $overrideId)->update([
                    'expires_at' => $expiresAt,
                    'observed_24h_bytes' => $total,
                    'evaluated_at' => $now,
                    'updated_at' => now(),
                ]);
                $this->audit($row, 'extended', 'LIMITED', 'LIMITED', $total, $now, json_encode(['periods' => $periods]));
                return 'extended';
            }
            DB::table('suzu_gov_speed_overrides')->where('id', $overrideId)->update([
                'status' => 'RELEASED',
                'released_at' => $now,
                'observed_24h_bytes' => $total,
                'evaluated_at' => $now,
                'updated_at' => now(),
            ]);
            $this->audit($row, 'released', 'LIMITED', 'RELEASED', $total, $now, null);
            return 'released';
        });
    }

    /**
     * Create (or re-create after release) a LIMITED override.
     *
     * G1-R2 P0-03-R1 residual B: the trigger is RE-VERIFIED inside
     * the transaction — the rolling-window total is recomputed
     * against the locked state, so an executor holding a stale
     * over-threshold conclusion from an earlier read can never
     * (re)limit a user whose window no longer qualifies.
     *
     * Concurrency (P0-03 + R1 residual C): duplicate-key errors are
     * identified precisely (MySQL 1062 / PostgreSQL 23505 / SQLite
     * UNIQUE), not by the whole 23000 class; deadlock (1213) and
     * lock-wait-timeout (1205) — the realistic shapes of a first-
     * creation race on a not-yet-existing row — retry the whole
     * attempt a bounded number of times.
     */
    public function limitUser(int $userId, int $now): bool
    {
        if ($this->isExemptUser($userId)) {
            return false;
        }
        if ($this->suppressionUntil($userId, $now) !== null) {
            return false;
        }

        $attempt = 0;
        while (true) {
            try {
                return $this->limitUserOnce($userId, $now);
            } catch (\Illuminate\Database\QueryException $e) {
                if ($this->isDeadlock($e) && ++$attempt <= 3) {
                    usleep(50000 * $attempt);
                    continue;
                }
                if ($this->isDuplicateKey($e)) {
                    // A concurrent executor created the row first.
                    // Their creation is the decision of record —
                    // stand down without a duplicate audit entry.
                    $winner = DB::table('suzu_gov_speed_overrides')->where('user_id', $userId)->first();
                    if ($winner && $winner->status === 'LIMITED') {
                        return false;
                    }
                }
                throw $e;
            }
        }
    }

    private function limitUserOnce(int $userId, int $now): bool
    {
        $period = (int) config('gov.period_seconds');
        $threshold = (int) config('gov.threshold_bytes');
        $window = (int) config('gov.window_seconds');
        return DB::transaction(function () use ($userId, $now, $period, $threshold, $window) {
            $row = DB::table('suzu_gov_speed_overrides')->where('user_id', $userId)->lockForUpdate()->first();
            if ($row && $row->status === 'LIMITED') {
                return false;
            }
            // An administrator may have released the row while this attempt waited for its lock.
            if ($this->suppressionUntilForRow($row, $now) !== null || $this->isExemptUser($userId)) {
                return false;
            }
            // Decision-time monotonicity + validity (G1-R3
            // P0-03-R2): a stale executor must not (re)create a
            // generation carrying a decision time older than the
            // row's last decision, and a round whose bounded
            // validity expired while its transaction waited (or
            // retried after a deadlock) is discarded rather than
            // landed on an old window anchor.
            if (($row && $now < (int) $row->evaluated_at) || $this->decisionExpired($now)) {
                return false;
            }
            // Re-verify the trigger against current data, inside
            // the transaction (residual B).
            $total = (int) DB::table('suzu_gov_usage_events')
                ->where('bytes_basis', GovUsageService::BASIS_RAW)
                ->where('user_id', $userId)
                ->where('collected_to', '>', $now - $window)
                ->where('collected_to', '<=', $now)
                ->sum(DB::raw('bytes_up + bytes_down'));
            if ($total <= $threshold) {
                return false;
            }
            $generation = $row ? (int) $row->generation + 1 : 1;
            $values = [
                'status' => 'LIMITED',
                'limit_bps' => (int) config('gov.limit_bps'),
                'started_at' => $now,
                'expires_at' => $now + $period,
                'released_at' => null,
                'evaluated_at' => $now,
                'observed_24h_bytes' => $total,
                'generation' => $generation,
                'rule_version' => (int) config('gov.rule_version'),
                'updated_at' => now(),
            ];
            if ($row) {
                DB::table('suzu_gov_speed_overrides')->where('id', $row->id)->update($values);
                $overrideId = (int) $row->id;
                $fromStatus = $row->status;
            } else {
                $overrideId = (int) DB::table('suzu_gov_speed_overrides')->insertGetId($values + [
                    'user_id' => $userId,
                    'created_at' => now(),
                ]);
                $fromStatus = 'NORMAL';
            }
            DB::table('suzu_gov_speed_audit')->insert([
                'user_id' => $userId,
                'override_id' => $overrideId,
                'event' => 'limited',
                'from_status' => $fromStatus,
                'to_status' => 'LIMITED',
                'observed_24h_bytes' => $total,
                'generation' => $generation,
                'created_at' => $now,
            ]);
            return true;
        });
    }

    /**
     * Old agents silently ignore the unknown speed_limit_bps field and
     * keep enforcing only the Mbps limit, so a governance limit would
     * not take effect on them. New agents report
     * speed_limiter.bps_supported=true in their node metrics; any
     * online node serving a LIMITED user without that marker raises
     * an internal audit alert (once per node per 24h). Internal only.
     */
    private function downgradeAlerts(int $now): int
    {
        $limitedUsers = DB::table('suzu_gov_speed_overrides')
            ->where('status', 'LIMITED')
            ->join('v2_user', 'v2_user.id', '=', 'suzu_gov_speed_overrides.user_id')
            ->select('suzu_gov_speed_overrides.user_id', 'v2_user.group_id')
            ->get();
        if ($limitedUsers->isEmpty()) {
            return 0;
        }
        $groupIds = $limitedUsers->pluck('group_id')->unique();
        $alerts = 0;
        // F-P-21-05: nodes are walked in chunks (never one unbounded
        // get() of every enabled node) and the per-node "alerted in
        // the last 24h" exists() probes are replaced by ONE batched
        // lookup of recent alert details, so a round's cost no
        // longer grows per node x per query.
        $candidateDetails = [];
        Server::query()->where('enabled', true)
            ->select(['id', 'type', 'machine_id', 'group_ids'])
            ->chunkById(200, function ($nodes) use ($groupIds, &$candidateDetails) {
                foreach ($nodes as $node) {
                    $nodeGroups = collect($node->group_ids ?? []);
                    if ($nodeGroups->intersect($groupIds)->isEmpty()) {
                        continue;
                    }
                    $metrics = Cache::get(CacheKey::get('SERVER_' . strtoupper($node->type) . '_METRICS', $node->id));
                    if (!is_array($metrics)) {
                        continue; // node not reporting; liveness is patrolled elsewhere
                    }
                    if (($metrics['speed_limiter']['bps_supported'] ?? false) === true) {
                        continue;
                    }
                    $candidateDetails[] = json_encode(['node_id' => (int) $node->id, 'machine_id' => $node->machine_id ? (int) $node->machine_id : null]);
                }
            });
        if ($candidateDetails) {
            $alreadyAlerted = DB::table('suzu_gov_speed_audit')
                ->where('event', 'bps_downgrade_alert')
                ->whereIn('detail', $candidateDetails)
                ->where('created_at', '>', $now - 86400)
                ->pluck('detail')->flip();
            foreach ($candidateDetails as $detail) {
                if ($alreadyAlerted->has($detail)) {
                    continue;
                }
                DB::table('suzu_gov_speed_audit')->insert([
                    'event' => 'bps_downgrade_alert',
                    'detail' => $detail,
                    'created_at' => $now,
                ]);
                $alerts++;
            }
        }
        return $alerts;
    }

    /**
     * Precise duplicate-key identification (G1-R2 P0-03-R1 residual
     * C): MySQL duplicate entry is error 1062 specifically — the
     * 23000 class also covers foreign-key and other integrity
     * failures that must NOT be mistaken for a lost creation race.
     */
    private function isDuplicateKey(\Illuminate\Database\QueryException $e): bool
    {
        $driverCode = $e->errorInfo[1] ?? null;
        if ((int) $driverCode === 1062) {
            return true; // MySQL duplicate entry
        }
        if ((string) $e->getCode() === '23505') {
            return true; // PostgreSQL unique_violation
        }
        return str_contains($e->getMessage(), 'UNIQUE constraint failed'); // SQLite
    }

    /** MySQL deadlock (1213) / lock wait timeout (1205). */
    private function isDeadlock(\Illuminate\Database\QueryException $e): bool
    {
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        return $driverCode === 1213 || $driverCode === 1205;
    }

    private function audit(object $row, string $event, string $from, string $to, int $total, int $now, ?string $detail): void
    {
        DB::table('suzu_gov_speed_audit')->insert([
            'user_id' => (int) $row->user_id,
            'override_id' => (int) $row->id,
            'event' => $event,
            'from_status' => $from,
            'to_status' => $to,
            'observed_24h_bytes' => $total,
            'generation' => (int) $row->generation,
            'detail' => $detail,
            'created_at' => $now,
        ]);
    }
}

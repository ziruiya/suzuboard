<?php

namespace App\Services;

use App\Jobs\SendEmailJob;
use App\Models\TokenSecurityEvent;
use App\Models\User;
use App\Utils\Helper;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 订阅链接迁移宽限 (subtoken-grace) — spec V1.0 frozen 2026-11-29
 * (hidden_files/subtoken-grace-decision-20261129.md, R-01~R-21, M-01~M-04).
 *
 * DR-27 | Operation | Effect
 * 1. Normal rotation | Optional grace: 7 days, subscribe pulls only, one previous generation.
 * 2. Security revocation | Secure/admin/bulk resets and previous-token revocation
 *    invalidate the affected credentials immediately, without historical grace.
 * 3. Ban | Reject both current and previous tokens.
 * 4. Unban | Never restore security-revoked credentials or refill a cleared slot.
 * Subscription token revocation is distinct from node UUID revocation.
 *
 * Dual-mode reset:
 *  - grace  (平滑迁移): user explicitly opts in; the replaced token stays
 *    valid for SUBSCRIBE PULLS ONLY for GRACE_SECONDS, non-renewable (R-01).
 *  - secure (安全重置, default): the replaced token dies immediately.
 * Admin resets and the ops `reset:user` command are always secure (R-01).
 * Only ONE previous generation is ever kept (R-03/R-09). The prev token is
 * resolved exclusively by the Client middleware (C-1 subscribe entry, R-05);
 * it must never authenticate anywhere else (Telegram binding included).
 */
class SubscriptionTokenService
{
    public const GRACE_SECONDS = 604800; // 7 days (R-01)
    public const MODE_GRACE = 'grace';
    public const MODE_SECURE = 'secure';

    /** Observation threshold for prev-token pulls (R-16, SG-02): crossing
     *  this per-minute rate records one anomaly audit event per user per
     *  day. It never blocks a pull — prev and current tokens share one
     *  treatment on the pull path, with no private rate bucket. */
    public const PREV_PULL_LIMIT_PER_MINUTE = 120;

    /**
     * User-initiated reset (W-1). Returns the fresh user model.
     */
    public function resetForUser(User $user, string $mode, ?string $requestId = null): User
    {
        $mode = $mode === self::MODE_GRACE ? self::MODE_GRACE : self::MODE_SECURE;
        $fresh = $this->rotate($user->id, $mode, 'user', $user->id,
            $mode === self::MODE_GRACE ? 'reset_grace' : 'reset_secure', null, $requestId);
        $this->notifyReset($fresh, $mode, false);
        return $fresh;
    }

    /**
     * Admin-initiated reset (W-2). Always secure, zero grace (R-01).
     */
    public function resetForAdmin(User $user, int $adminId, ?string $requestId = null): User
    {
        $fresh = $this->rotate($user->id, self::MODE_SECURE, 'admin', $adminId,
            'reset_admin', null, $requestId);
        $this->notifyReset($fresh, self::MODE_SECURE, true);
        return $fresh;
    }

    /**
     * Ops bulk reset step (W-3, reset:user). Always secure; no per-user mail
     * (R-13 notification matrix has no bulk row — an ops sweep must not spam).
     */
    public function resetForBulk(User $user, ?string $requestId = null): User
    {
        return $this->rotate($user->id, self::MODE_SECURE, 'ops', null,
            'reset_bulk', null, $requestId);
    }

    /**
     * R-10 self-service revocation: clear ONLY the prev slot; the current
     * token and UUID are untouched. Idempotent — returns true when a live
     * prev was actually cleared.
     */
    public function revokePrev(User $user, string $actorType, ?int $actorId, ?string $requestId = null): bool
    {
        $cleared = false;
        DB::transaction(function () use ($user, $actorType, $actorId, $requestId, &$cleared) {
            $locked = User::lockForUpdate()->find($user->id);
            if (!$locked || $locked->prev_token_hash === null) {
                return;
            }
            $locked->prev_token_hash = null;
            $locked->prev_token_expires_at = null;
            $locked->save();
            $cleared = true;
            $this->recordEvent($locked->id, 'prev_revoked', $actorType, $actorId,
                null, null, 'self_service_revoke', $requestId);
        });
        return $cleared;
    }

    /**
     * C-1 only (R-05): resolve a prev token to its user when it is still
     * inside its grace window. R-19: valid iff prev_token_hash non-empty AND
     * prev_token_expires_at non-empty AND now < expires_at (exclusive bound,
     * zero tolerance). Account availability (ban/expiry/traffic) is enforced
     * downstream exactly as for the current token (R-08).
     */
    public function resolvePrevUser(string $token): ?User
    {
        return User::where('prev_token_hash', self::hashPrevToken($token))
            ->whereNotNull('prev_token_expires_at')
            ->where('prev_token_expires_at', '>', time())
            ->first();
    }

    /**
     * R-14/R-16 as corrected in GPT review round 1 (SG-02): prev pulls
     * receive exactly the current token's treatment — the pull path has
     * no per-token or per-domain rate bucket for either credential, and
     * prev must not gain a stricter private regime. This hook is
     * OBSERVATION ONLY and never blocks a pull: it counts prev pulls
     * per user per minute and audits at most one prev_pull_anomaly
     * event per user per day when the rate crosses the guard line.
     */
    public function observePrevPull(int $userId): void
    {
        $key = 'subgrace_prev_min:' . $userId . ':' . intdiv(time(), 60);
        // F-P-31-30: seed atomically with add() (120s window) and
        // only then increment — the old increment-then-put pattern
        // rewrote concurrent counts back to 1 on some stores, and
        // the strict ===121 trigger could be jumped over. The
        // trigger is now >= threshold+1, still audited at most
        // once per day via the flag below.
        Cache::add($key, 0, 120);
        $count = (int) Cache::increment($key);
        if ($count < self::PREV_PULL_LIMIT_PER_MINUTE + 1) {
            return;
        }
        $flag = 'subgrace_prev_anomaly:' . $userId . ':' . gmdate('Y-m-d');
        if (Cache::add($flag, 1, 86400)) {
            $this->recordEvent($userId, 'prev_pull_anomaly', 'system', null,
                null, null, 'per_minute_guard', null);
        }
    }

    /**
     * R-16: aggregate (per user per day) successful prev-token pull counter.
     * Never per-request rows, never alarmed per pull.
     */
    public function recordPrevPull(int $userId): void
    {
        $today = gmdate('Y-m-d');
        DB::table('suzu_prev_token_pull_stats')->upsert(
            [[
                'user_id' => $userId,
                'stat_date' => $today,
                'pull_count' => 1,
                'updated_at' => time(),
            ]],
            ['user_id', 'stat_date'],
            ['pull_count' => DB::raw('pull_count + 1'), 'updated_at' => time()]
        );
    }

    /**
     * SG-05-R1 (frozen R-13, admin row): the member page must visibly tell
     * the user when an ADMIN reset their subscription link. The notice is
     * derived from the audit trail: it is present while the user's most
     * recent reset event is an admin reset, and disappears as soon as the
     * user performs any reset of their own.
     *
     * @return array{type:string, at:int}|null
     */
    public function adminResetNotice(User $user): ?array
    {
        // F-P-31-31: the candidate set now covers every reset-class
        // event, so the notice reflects the most recent reset of
        // ANY origin: an admin reset followed by a bulk security
        // reset no longer still shows "admin reset", and a bulk
        // reset itself produces its own visible notice.
        $latest = TokenSecurityEvent::where('user_id', $user->id)
            ->whereIn('event_type', ['reset_admin', 'reset_grace', 'reset_secure', 'reset_bulk', 'prev_revoked'])
            ->orderByDesc('id')
            ->first(['event_type', 'created_at']);
        if (!$latest) {
            return null;
        }
        return match ($latest->event_type) {
            'reset_admin' => ['type' => 'admin_reset', 'at' => (int) $latest->created_at],
            'reset_bulk' => ['type' => 'bulk_reset', 'at' => (int) $latest->created_at],
            default => null,
        };
    }

    /**
     * R-20 daily physical cleanup. The auth layer judges expiry in real time,
     * so this job running or not never affects correctness. The clear is a
     * conditional atomic update per user (guarded on the exact expiry value)
     * so a newer generation's prev can never be wiped by a stale read.
     * Retention: security events 180d, pull aggregates 30d (R-18).
     *
     * @return array{expired_cleared:int, events_deleted:int, stats_deleted:int}
     */
    public function cleanupExpired(): array
    {
        $now = time();
        $cleared = 0;
        User::whereNotNull('prev_token_hash')
            ->whereNotNull('prev_token_expires_at')
            ->where('prev_token_expires_at', '<=', $now)
            ->select(['id', 'prev_token_expires_at'])
            ->chunkById(200, function ($users) use (&$cleared) {
                foreach ($users as $user) {
                    // SG-04-R1: the conditional clear and its audit event
                    // commit in ONE transaction — if the event write fails,
                    // the clear rolls back, so a natural expiry can never
                    // be silently lost from the audit trail.
                    $didClear = DB::transaction(function () use ($user) {
                        $affected = User::where('id', $user->id)
                            ->where('prev_token_expires_at', $user->prev_token_expires_at)
                            ->where('prev_token_expires_at', '<=', time())
                            ->update(['prev_token_hash' => null, 'prev_token_expires_at' => null]);
                        if ($affected !== 1) {
                            return false;
                        }
                        $this->recordEvent($user->id, 'prev_expired', 'system', null,
                            null, $user->prev_token_expires_at, 'natural_expiry', null);
                        return true;
                    });
                    if ($didClear) {
                        $cleared++;
                    }
                }
            });

        $eventsDeleted = TokenSecurityEvent::where('created_at', '<', $now - 180 * 86400)->delete();
        $statsDeleted = DB::table('suzu_prev_token_pull_stats')
            ->where('stat_date', '<', gmdate('Y-m-d', $now - 30 * 86400))
            ->delete();

        return [
            'expired_cleared' => $cleared,
            'events_deleted' => $eventsDeleted,
            'stats_deleted' => $statsDeleted,
        ];
    }

    /**
     * The one rotation path for every write point (R-04): token, UUID and
     * the prev slot change in a single transaction under a row lock, so
     * concurrent resets / admin actions / revocations serialize per user and
     * a revoked token can never be resurrected by a racing write.
     */
    /**
     * SG-04-R2-R1 (GPT R3 ruling, option A): serialize token generation
     * behind the singleton guard row's lock, taken inside the SAME
     * transaction as the write and held until commit. Unlike a cache
     * lock this has no lease that could expire while a transaction is
     * blocked. Together with the UNIQUE index on v2_user.token
     * (migration 2026_11_30_000002), this covers every generation path:
     * rotations funnel through rotate(), and initial assignment goes
     * through issueInitialToken().
     */
    private function withRotationGuard(callable $callback): mixed
    {
        return DB::transaction(function () use ($callback) {
            // R2-P2-069 / F-P-31-28 (fail-closed): the guard row IS the
            // serialization lock. If the seed row is missing (migration
            // not run / row deleted) the lock was never held — refuse
            // loudly instead of running the callback unserialized.
            $guard = DB::table('suzu_token_rotation_guard')->where('id', 1)->lockForUpdate()->first();
            if (!$guard) {
                throw new \RuntimeException('suzu_token_rotation_guard row id=1 is missing; token rotation is refused (fail-closed) until the seed row is restored');
            }
            return $callback();
        });
    }

    /**
     * Initial token assignment for a newly created user (W-4). The
     * candidate is cross-checked against both token columns under the
     * same guard as rotations; the UNIQUE index on v2_user.token is
     * the database-level backstop at insert time.
     */
    public function issueInitialToken(?callable $generator = null): string
    {
        return $this->withRotationGuard(fn () => $this->generateUniqueToken($generator));
    }

    /**
     * SG-04-R2-R1-R1: run a unit of work inside the rotation guard so
     * the guard lock spans check + assignment + the actual INSERT.
     * Callers that already hold an outer transaction (the admin batch
     * generators) get the same effect natively: the guard lock taken
     * inside is held until their outermost commit.
     */
    public function runGuarded(callable $callback): mixed
    {
        return $this->withRotationGuard($callback);
    }

    private function rotate(int $userId, string $mode, string $actorType, ?int $actorId,
                            string $eventType, ?string $reason, ?string $requestId): User
    {
        // SG-04-R2-R1: generation+write runs inside the rotation guard
        // (singleton row lock, held to commit — no lease can expire).
        return $this->withRotationGuard(function () use ($userId, $mode, $actorType, $actorId, $eventType, $reason, $requestId) {
            return $this->rotateLocked($userId, $mode, $actorType, $actorId, $eventType, $reason, $requestId);
        });
    }

    private function rotateLocked(int $userId, string $mode, string $actorType, ?int $actorId,
                                  string $eventType, ?string $reason, ?string $requestId): User
    {
        return DB::transaction(function () use ($userId, $mode, $actorType, $actorId, $eventType, $reason, $requestId) {
            $user = User::lockForUpdate()->find($userId);
            if (!$user) {
                throw new \RuntimeException('The user does not exist');
            }
            $oldToken = $user->token;
            $user->token = $this->generateUniqueToken();
            $user->uuid = Helper::guid(true);
            $prevExpiresAt = null;
            if ($mode === self::MODE_GRACE && $oldToken !== null && $oldToken !== '') {
                // Second migration overwrites the slot: the older generation
                // dies at this instant (R-09). Secure mode clears it (R-08).
                $user->prev_token_hash = self::hashPrevToken($oldToken);
                $prevExpiresAt = time() + self::GRACE_SECONDS;
                $user->prev_token_expires_at = $prevExpiresAt;
            } else {
                $user->prev_token_hash = null;
                $user->prev_token_expires_at = null;
            }
            // 2026-12-05 migration-card fix: EVERY rotation through this
            // service means the user's live link was freshly issued by the
            // current system - record it in the same transaction so the
            // "needs migration" judgement (getSubscribe) and issuance can
            // never disagree again (previously no such state existed and
            // the migration card re-prompted forever after a reset).
            $user->token_migrated_at = time();
            $user->save();
            $this->recordEvent($user->id, $eventType, $actorType, $actorId,
                $mode, $prevExpiresAt, $reason, $requestId);
            return $user;
        });
    }

    /**
     * F-D-03-25: the prev slot stores only the SHA-256 digest of the
     * previous token. The digest is compared, never the plaintext, so a
     * database or backup leak exposes no usable credential.
     */
    private static function hashPrevToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /** R-04: a fresh token must collide with no live current or prev token. */
    /** Max generation attempts before giving up (F-P-31-29). */
    public const TOKEN_GENERATION_MAX_ATTEMPTS = 100;

    private function generateUniqueToken(?callable $generator = null): string
    {
        $generator ??= fn () => Helper::guid();
        // R2-P2-069 / F-P-31-29: bounded attempts. This loop runs inside
        // the rotation-guard row-lock transaction; an unbounded loop
        // (degenerate generator returning an occupied value forever)
        // would hold the global lock and block every rotation and
        // initial issuance indefinitely.
        for ($attempt = 1; $attempt <= self::TOKEN_GENERATION_MAX_ATTEMPTS; $attempt++) {
            $token = $generator();
            $exists = User::where('token', $token)->orWhere('prev_token_hash', self::hashPrevToken($token))->exists();
            if (!$exists) {
                return $token;
            }
        }
        throw new \RuntimeException('could not generate a unique subscription token after '
            . self::TOKEN_GENERATION_MAX_ATTEMPTS . ' attempts; refusing instead of looping inside the rotation guard lock');
    }

    /** R-17 fields only — never a plaintext token, URL or credential. */
    private function recordEvent(int $userId, string $eventType, string $actorType, ?int $actorId,
                                 ?string $mode, ?int $prevExpiresAt, ?string $reason, ?string $requestId): void
    {
        TokenSecurityEvent::create([
            'user_id' => $userId,
            'event_type' => $eventType,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'mode' => $mode,
            'prev_expires_at' => $prevExpiresAt,
            'reason' => $reason,
            'result' => 'success',
            'request_id' => $requestId ?? (string) Str::uuid(),
            'created_at' => time(),
        ]);
    }

    /**
     * R-13: reset notification mail. The notify template renders only the
     * app name, a free-text body and the site URL — no token, subscribe URL,
     * UUID or any credential is ever included (R-13/R-17).
     */
    private function notifyReset(User $user, string $mode, bool $byAdmin): void
    {
        // F2-E / M-1: copy lives in MailEventRegistry (R-13 unchanged:
        // the mail carries no link, token, UUID or any credential).
        $eventKey = $byAdmin
            ? 'subscription_reset_admin'
            : ($mode === self::MODE_GRACE ? 'subscription_reset_grace' : 'subscription_reset_security');
        $variant = $byAdmin ? 'admin_reset' : ($mode === self::MODE_GRACE ? 'grace_migration' : 'security_reset');
        SendEmailJob::dispatch([
            'email' => $user->email,
            'event_key' => $eventKey,
            'template_name' => 'resetSubscription',
            'template_value' => [
                'name' => admin_setting('app_name', 'Suzu'),
                'url' => admin_setting('app_url'),
                'variant' => $variant,
                'grace_days' => (int) (self::GRACE_SECONDS / 86400),
            ],
        ]);
    }
}

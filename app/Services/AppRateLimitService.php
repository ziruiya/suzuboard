<?php

namespace App\Services;

use App\Utils\CacheKey;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Fixed-window budgets for public endpoints and authentication.
 *
 * Follows the codebase's existing Cache-based rate-limit style
 * (see RegisterService's REGISTER_IP_RATE_LIMIT). The IP passed in is
 * the framework-resolved client IP ($request->ip()); TrustProxies is
 * already configured for the CDN ranges in front of the panel, so
 * this is the real client IP, not a CDN node address.
 */
class AppRateLimitService
{
    /**
     * Record one attempt and report whether it stays within the limit.
     *
     * @param string $bucket     CacheKey bucket name
     * @param string $ip         Client IP
     * @param int    $maxAttempts Maximum attempts allowed per window
     * @param int    $decaySeconds Window length in seconds
     */
    public function attempt(string $bucket, string $ip, int $maxAttempts, int $decaySeconds = 3600): bool
    {
        $key = CacheKey::get($bucket, $ip);
        return $this->reserve($key, [$key => $maxAttempts], $decaySeconds);
    }

    /**
     * Reserve all budgets together after checking each cap under the same lock.
     *
     * @param array<string, int> $limits Cache keys and their caps
     */
    public function reserve(string $scope, array $limits, int $decaySeconds): bool
    {
        try {
            return $this->lock($scope)
                ->block(1, function () use ($limits, $decaySeconds) {
                    foreach ($limits as $key => $maxAttempts) {
                        if ((int) Cache::get($key, 0) >= $maxAttempts) {
                            return false;
                        }
                    }

                    // F-P-15-12: roll back earlier increments when a later
                    // key fails, so a rejected reserve consumes no budget
                    // (the documented all-together semantics).
                    $incremented = [];
                    foreach ($limits as $key => $maxAttempts) {
                        if ($this->increment($key, $decaySeconds) < 1) {
                            foreach ($incremented as $doneKey) {
                                Cache::decrement($doneKey);
                            }
                            return false;
                        }
                        $incremented[] = $key;
                    }

                    return true;
                });
        } catch (LockTimeoutException) {
            return false;
        }
    }

    /**
     * D-P1-10: check budgets WITHOUT recording anything. Login uses this
     * before password verification so that successful logins (and mere
     * probes of the gate) never consume the failure budget.
     *
     * @param array<string, int> $limits Cache keys and their caps
     */
    public function peek(string $scope, array $limits): bool
    {
        try {
            return $this->lock($scope)
                ->block(1, function () use ($limits) {
                    foreach ($limits as $key => $maxAttempts) {
                        if ((int) Cache::get($key, 0) >= $maxAttempts) {
                            return false;
                        }
                    }
                    return true;
                });
        } catch (LockTimeoutException) {
            return false;
        }
    }

    /**
     * D-P1-10: clear budget counters (e.g. after a successful password
     * verification, so past failures no longer count against the user).
     *
     * @param string[] $cacheKeys Cache keys built with CacheKey::get()
     */
    public function clear(array $cacheKeys): void
    {
        foreach ($cacheKeys as $key) {
            Cache::forget($key);
        }
    }

    /**
     * Record one hit in a fixed window and return the running count.
     *
     * @param string $bucket      CacheKey bucket name
     * @param string $key         Window identity (IP, domain, 'ALL', ...)
     * @param int    $decaySeconds Window length in seconds
     */
    public function hit(string $bucket, string $key, int $decaySeconds = 3600): int
    {
        $cacheKey = CacheKey::get($bucket, $key);
        try {
            return $this->lock($cacheKey)
                ->block(1, fn() => $this->increment($cacheKey, $decaySeconds));
        } catch (LockTimeoutException) {
            // F-P-15-13: -1 signals 'count unknown' (lock contention) and
            // stays distinguishable from a real window count of 0; callers
            // comparing against a threshold must treat it as unknown, not
            // as the most permissive reading.
            return -1;
        }
    }

    private function lock(string $scope): \Illuminate\Contracts\Cache\Lock
    {
        return Cache::lock('rate_limit:' . hash('sha256', $scope), 10);
    }

    private function increment(string $cacheKey, int $decaySeconds): int
    {
        // Open the window on first sight; add() is a no-op afterwards.
        Cache::add($cacheKey, 0, $decaySeconds);
        return (int) Cache::increment($cacheKey);
    }
}

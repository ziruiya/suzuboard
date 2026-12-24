<?php

namespace App\Services;

/**
 * Resolves the effective subscription auto-update interval (hours) that is
 * advertised to Clash-family clients via the `profile-update-interval`
 * response header (SB-SUB-INTERVAL v1.0).
 *
 * Source of truth is the global admin setting
 * `subscribe_update_interval_hours` (default 6, valid range 1–72).
 *
 * Failure semantics required by the spec:
 *  - a valid stored value wins and is remembered as the last valid value;
 *  - when the stored value is missing/invalid, or the settings read itself
 *    fails, the last valid value is used;
 *  - when no valid value has ever been seen, fall back to the default (6).
 */
class SubscribeUpdateIntervalService
{
    public const SETTING_KEY = 'subscribe_update_interval_hours';
    public const DEFAULT_HOURS = 6;
    public const MIN_HOURS = 1;
    public const MAX_HOURS = 72;

    private const LAST_VALID_CACHE_KEY = 'subscribe_update_interval:last_valid_hours';

    /** Last valid value seen by this process. */
    private static ?int $lastValid = null;

    /**
     * Normalize a raw stored value to a valid interval, or null when the
     * value is not an integer inside the allowed range.
     */
    public static function normalize(mixed $value): ?int
    {
        if (is_int($value)) {
            $hours = $value;
        } elseif (is_string($value) && preg_match('/^-?\d+$/', trim($value))) {
            $hours = (int) trim($value);
        } elseif (is_float($value) && floor($value) === $value) {
            $hours = (int) $value;
        } else {
            return null;
        }

        return ($hours >= self::MIN_HOURS && $hours <= self::MAX_HOURS) ? $hours : null;
    }

    /**
     * The interval to advertise right now.
     */
    public function hours(): int
    {
        try {
            $raw = admin_setting(self::SETTING_KEY);
        } catch (\Throwable) {
            $raw = null;
        }

        $valid = self::normalize($raw);
        if ($valid !== null) {
            self::$lastValid = $valid;
            try {
                self::lastValidStore()
                    ->forever(self::LAST_VALID_CACHE_KEY, $valid);
            } catch (\Throwable) {
                // Cache backend unavailable: the in-process value still
                // serves this request, and the default covers cold starts.
            }
            return $valid;
        }

        if (self::$lastValid !== null) {
            return self::$lastValid;
        }

        try {
            $cached = self::normalize(
                self::lastValidStore()->get(self::LAST_VALID_CACHE_KEY)
            );
            if ($cached !== null) {
                self::$lastValid = $cached;
                return $cached;
            }
        } catch (\Throwable) {
            // fall through to the default
        }

        return self::DEFAULT_HOURS;
    }

    /**
     * F-P-31-27: the last-valid store follows the application
     * configuration (config subscribe_update_interval.cache_store,
     * falling back to the default cache store) instead of being
     * hardcoded to a 'redis' store that may not exist.
     */
    private static function lastValidStore(): \Illuminate\Contracts\Cache\Repository
    {
        // Default stays 'redis' (the historical store) unless the
        // deployment configures another one.
        $store = config('subscribe_update_interval.cache_store') ?: 'redis';
        return \Illuminate\Support\Facades\Cache::store($store);
    }

    /**
     * Forget the last-valid value (tests / long-running workers
     * that must observe a cold start). F-P-31-26: this now also
     * forgets the persisted copy — previously only the in-process
     * static was cleared, so hours() immediately read the old
     * value back from the cache and the "cold start" was fake.
     */
    public static function resetLastValid(): void
    {
        self::$lastValid = null;
        try {
            self::lastValidStore()->forget(self::LAST_VALID_CACHE_KEY);
        } catch (\Throwable) {
            // Cache backend unavailable: the in-process reset stands.
        }
    }
}

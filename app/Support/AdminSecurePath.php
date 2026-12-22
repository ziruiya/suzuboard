<?php

namespace App\Support;

use App\Models\Setting as SettingModel;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * FIX-P11 (F-P-03-8): the historical fallback for the admin entry path,
 * hash('crc32b', config('app.key')), has only a 32-bit output space.
 * Installs must not rely on it: when no secure path has been configured,
 * generate a random 128-bit path and persist it as the secure_path
 * setting (which every route/config reader prefers over the fallback),
 * so the printed admin URL is the real one.
 *
 * R2-P2-071 (F-P-33-26): generation + persistence is serialized with
 * a cache lock and verified by a fresh database read-back. The old
 * unlocked check-then-act let two concurrent callers each generate a
 * different random path and overwrite each other (last writer won,
 * the first caller's printed URL was already dead), and a silently
 * failed write was returned as if it were the persisted truth.
 */
class AdminSecurePath
{
    /**
     * F-C-02-30: deterministic fallback used only while neither
     * secure_path nor frontend_admin_path is configured. Replaces the
     * historical hash('crc32b', config('app.key')) fallback, whose
     * 32-bit (8 hex char) output space could be enumerated online.
     * This is a 128-bit HMAC-SHA256 prefix keyed by app.key: without
     * the key it cannot be computed or brute-forced, and it is stable
     * across requests so route registration and URL generation agree.
     * Installs should still persist a random secure_path via
     * ensurePersisted(); this fallback is a safety net, not the plan.
     */
    public static function fallback(): string
    {
        return substr(hash_hmac('sha256', 'xboard-admin-secure-path', (string) config('app.key')), 0, 32);
    }

    public static function ensurePersisted(): string
    {
        $existing = self::freshPersistedPath();
        if ($existing !== null) {
            return $existing;
        }

        $lock = Cache::lock('admin-secure-path-ensure', 10);
        if (!$lock->acquire()) {
            // Another process is generating the path right now: wait
            // for it and return whatever it persisted instead of
            // minting a competing one.
            $lock->block(5);
        }
        try {
            // Re-read inside the lock, straight from the database:
            // the request-level settings cache may predate a path
            // persisted by the process that held the lock before us.
            $existing = self::freshPersistedPath();
            if ($existing !== null) {
                return $existing;
            }
            $path = bin2hex(random_bytes(16));
            admin_setting(['secure_path' => $path]);

            // Read-back verification: never hand out a path that is
            // not actually the persisted value.
            $persisted = self::freshPersistedPath();
            if ($persisted === null) {
                throw new RuntimeException('Admin secure path could not be persisted');
            }
            return $persisted;
        } finally {
            $lock->release();
        }
    }

    /**
     * The persisted secure path, read directly from the settings
     * table (bypassing the request-level Setting cache, which can
     * be stale across processes), or null when none is configured.
     */
    private static function freshPersistedPath(): ?string
    {
        try {
            foreach (['secure_path', 'frontend_admin_path'] as $key) {
                $value = SettingModel::query()->where('name', $key)->value('value');
                if (is_string($value) && trim($value) !== '') {
                    return trim($value);
                }
            }
        } catch (\Throwable $e) {
            // Settings table unavailable (pre-install): fall back to
            // the regular reader so install-time behaviour is kept.
            $existing = admin_setting('secure_path', admin_setting('frontend_admin_path'));
            if (is_string($existing) && trim($existing) !== '') {
                return trim($existing);
            }
        }
        return null;
    }
}

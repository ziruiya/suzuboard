<?php

namespace App\Support;

/**
 * FIX-P11 (F-P-03-8): the historical fallback for the admin entry path,
 * hash('crc32b', config('app.key')), has only a 32-bit output space.
 * Installs must not rely on it: when no secure path has been configured,
 * generate a random 128-bit path and persist it as the secure_path
 * setting (which every route/config reader prefers over the fallback),
 * so the printed admin URL is the real one.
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
        $existing = admin_setting('secure_path', admin_setting('frontend_admin_path'));
        if (is_string($existing) && trim($existing) !== '') {
            return trim($existing);
        }
        $path = bin2hex(random_bytes(16));
        admin_setting(['secure_path' => $path]);
        return $path;
    }
}

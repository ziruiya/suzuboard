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

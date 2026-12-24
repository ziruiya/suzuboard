<?php

namespace App\Utils;

class Dict
{
    /**
     * FIX-G1 (M-7916/M-7904, FA-08): defaults live in config/dict.php.
     * These accessors are the single read path; the returned values are
     * identical to the former hard-coded constants.
     */
    public static function emailWhitelistSuffixDefault(): array
    {
        return self::arrayConfig('dict.email_whitelist_suffix_default');
    }

    public static function withdrawMethodWhitelistDefault(): array
    {
        return self::arrayConfig('dict.withdraw_method_whitelist_default');
    }

    /**
     * F-P-34-27: a scalar in one of these config slots is a
     * misconfiguration, not a one-element whitelist. Silently wrapping
     * it with (array) narrowed the whitelist with no trace; warn loudly
     * and fail open to the empty default so the mistake is found
     * instead of quietly enforced.
     */
    private static function arrayConfig(string $key): array
    {
        $value = config($key, []);
        if (is_array($value)) {
            return $value;
        }
        \Illuminate\Support\Facades\Log::warning("Dict config {$key} must be an array, got " . get_debug_type($value) . '; using empty default');
        return [];
    }
}

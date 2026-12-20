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
        return (array) config('dict.email_whitelist_suffix_default', []);
    }

    public static function withdrawMethodWhitelistDefault(): array
    {
        return (array) config('dict.withdraw_method_whitelist_default', []);
    }
}

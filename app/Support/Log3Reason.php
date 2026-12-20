<?php

namespace App\Support;

/**
 * FIX-P11 (F-V-01-11): HTTP header values are restricted to Latin-1 by the
 * fetch spec, so a Chinese access reason placed verbatim in the
 * X-Log3-Reason header makes every request from the investigation
 * workbench throw before it leaves the browser. The workbench therefore
 * sends the reason percent-encoded (encodeURIComponent); this codec is
 * the server-side inverse. Plain ASCII reasons without percent escapes
 * pass through untouched, so existing clients keep working.
 */
class Log3Reason
{
    public static function decodeFromHeader(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        // Only decode when the value is well-formed percent-encoding:
        // every '%' must be followed by two hex digits. Anything else is
        // a legacy plain-text reason and is returned verbatim.
        if (!str_contains($value, '%')) {
            return $value;
        }
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $value)) {
            return $value;
        }
        return rawurldecode($value);
    }
}

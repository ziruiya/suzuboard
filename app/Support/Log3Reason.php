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
        $decoded = rawurldecode($value);
        // F-P-34-10: percent-decoding can manufacture CR / LF / NUL and
        // other control bytes (%0D%0A, %00, ...) out of a header-safe
        // string. The decoded reason is written to single-line logs and
        // echoed in responses, so strip C0/DEL control characters at
        // this decoding gate instead of letting every consumer defend
        // itself. (F-P-34-09's ambiguity — a legacy plain-text reason
        // that happens to be well-formed percent-encoding is decoded —
        // is inherent to the marker-less wire format and is unchanged.)
        return preg_replace('/[\x00-\x1F\x7F]/', '', $decoded) ?? $decoded;
    }
}

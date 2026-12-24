<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * SB-MONEY-015: one row per checkout — the quote (payment method,
 * handling fee, payable total) the gateway was sent for that
 * attempt. Callbacks reconcile against the attempt issued by their
 * own payment instance, not only against the order's latest quote.
 *
 * RETURN-HOSTFIX-20261221: return_origin records the origin
 * (scheme://host[:port], nothing else) of the distribution name the
 * buyer checked out from, captured by PaymentService::pay(). The
 * gateway browser-return landing reads it back so its result page
 * can point the buyer home to the name they actually paid from:
 * requests that reach the app through the Bunny zones arrive with a
 * pinned Host header naming a fronting distribution name, so the
 * arrival host cannot be trusted to name the buyer's distribution
 * name.
 */
class OrderPaymentAttempt extends Model
{
    protected $table = 'suzu_order_payment_attempts';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp'
    ];

    /**
     * Strict origin shape check, applied on BOTH the write side
     * (PaymentService::pay) and the read side (guest paymentReturn):
     * an http(s) scheme, a plain hostname, an optional port, and
     * nothing else — no credentials, path, query or fragment — and
     * the value must rebuild to itself byte for byte. Anything else
     * is not usable as a redirect base.
     */
    public static function isValidReturnOrigin($origin): bool
    {
        if (!is_string($origin) || $origin === '' || strlen($origin) > 191) {
            return false;
        }
        $parts = parse_url($origin);
        if ($parts === false) {
            return false;
        }
        // F-P-13-22: https only — a plaintext http origin would send
        // the paying user (and the return landing) over an
        // interceptable hop.
        if (($parts['scheme'] ?? '') !== 'https') {
            return false;
        }
        $host = $parts['host'] ?? '';
        if ($host === '' || !preg_match('/^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$/', $host)) {
            return false;
        }
        // F-P-13-22 (cont.): the host must be a public distribution
        // name — no IP literals and no single-label/internal names
        // (localhost, intranet hosts), which shape-only validation
        // previously waved through as a redirect base.
        if (!str_contains($host, '.')
            || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return false;
        }
        foreach (['user', 'pass', 'query', 'fragment'] as $key) {
            if (isset($parts[$key])) {
                return false;
            }
        }
        if (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/') {
            return false;
        }
        if (isset($parts['port']) && ($parts['port'] < 1 || $parts['port'] > 65535)) {
            return false;
        }
        $rebuilt = $parts['scheme'] . '://' . $host
            . (isset($parts['port']) ? ':' . $parts['port'] : '');
        return $rebuilt === $origin;
    }
}

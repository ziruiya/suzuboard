<?php

namespace App\Services\Pool;

use App\Models\PoolParentDomain;

/**
 * S4 dual-condition subscribe-host check (verdict 2.2: the legacy
 * per-name nginx map whitelist becomes "suffix-domain whitelist PLUS
 * registry ACTIVE exact match", fail-closed).
 *
 * A host is a legitimate subscribe host iff BOTH hold:
 *  (a) suffix condition — the host is exactly "<label>.<parent domain>"
 *      for an enabled, IN_USE parent domain in the registry, and the
 *      label matches the 12-char base32 label format; and
 *  (b) registry condition — PoolIssuanceGuard confirms that exact fqdn
 *      is an ACTIVE label on an enabled parent domain.
 *
 * Suffix match alone is explicitly NOT sufficient (that would widen
 * the Host trust surface to every name under the parent domain,
 * including unregistered or quarantined ones). Any doubt, missing
 * registry, or malformed host returns false (fail-closed), mirroring
 * the legacy map's `default ""` semantics on the nginx side.
 */
final class SubscribeHostValidator
{
    public function __construct(private PoolIssuanceGuard $guard = new PoolIssuanceGuard())
    {
    }

    public function isAllowedSubscribeHost(string $host): bool
    {
        try {
            $host = strtolower(trim($host));
            // Strip an optional :port suffix; reject anything else odd.
            // F-P-28-29: the digit count alone is not a port check —
            // :0 and :99999 are not ports. The numeric range is
            // validated before the suffix is stripped.
            if (preg_match('/\A(.+):(\d{1,5})\z/', $host, $m)) {
                $port = (int) $m[2];
                if ($port < 1 || $port > 65535) {
                    return false;
                }
                $host = $m[1];
            }
            if ($host === '' || str_contains($host, '/') || str_contains($host, '..')) {
                return false;
            }

            // (a) suffix + label-format condition.
            // Parent domains may nest (e.g. "example.com" and
            // "sub.example.com" both IN_USE): try the LONGEST suffix
            // first, and if the label under a longer parent is not a
            // valid label, keep looking at shorter parents instead of
            // giving up on the first suffix hit (filing F4).
            $suffixOk = false;
            $domains = PoolParentDomain::query()
                ->where('enabled', true)
                ->where('role', PoolParentDomain::ROLE_IN_USE)
                ->pluck('domain')
                ->sortByDesc(fn ($d) => strlen((string) $d))
                ->values();
            foreach ($domains as $domain) {
                $domain = strtolower((string) $domain);
                if (!str_ends_with($host, '.' . $domain)) {
                    continue;
                }
                $label = substr($host, 0, -strlen($domain) - 1);
                if (LabelGenerator::isValidLabel($label)) {
                    $suffixOk = true;
                    break;
                }
            }
            if (!$suffixOk) {
                return false;
            }

            // (b) registry ACTIVE exact match.
            return $this->guard->isIssuable($host);
        } catch (\Throwable) {
            return false;
        }
    }
}

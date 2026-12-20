<?php

namespace App\Services\Pool;

use App\Models\PoolLabel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * FIX-D1 / FIX2-D1: native distribution-page issuance.
 *
 * Issuance rule: a name is issuable iff its pool_labels row is ACTIVE
 * and its parent domain is enabled (pool_parent_domains.enabled = 1)
 * AND the name is not a landing-layer name (two-layer separation).
 *
 * FIX2-D1 hardening:
 *  G-1 fail-closed: when no valid landing name is configured the
 *      public surface refuses to serve (controller answers 503).
 *  G-2 assignment uses rendezvous (HRW) hashing over the issuable set
 *      instead of sha256(vid) mod N, so set changes only remap the
 *      visitors whose argmax actually changes.
 *  G-4 all name comparisons go through normalizeName(); configured
 *      landing entries that are not valid hostnames are surfaced via
 *      invalidLandingEntries() and a (throttled) warning log instead
 *      of silently failing.
 *  G-7 conflict warning logs are throttled per conflict-set.
 */
final class DistributionService
{
    /** Candidate DEAD_STATES mapped onto registry states (see git history). */
    public const DEAD_STATE_MAP = [
        'DNS_INJECTION_CONFIRMED' => PoolLabel::STATE_QUARANTINED,
        'QUARANTINED' => PoolLabel::STATE_QUARANTINED,
        'DEAD' => PoolLabel::STATE_RETIRED,
        'RETIRED' => PoolLabel::STATE_RETIRED,
    ];

    /**
     * G-4 normalization: trim surrounding whitespace, lowercase, strip
     * trailing dot(s). Applied to every name before any comparison.
     */
    public static function normalizeName(string $name): string
    {
        $name = strtolower(trim($name));
        return rtrim($name, '.');
    }

    /** A normalized name is a valid hostname iff it is dot-separated
     *  LDH labels; anything carrying a scheme, port, path, underscore
     *  or whitespace is invalid. */
    public static function isValidHostname(string $normalized): bool
    {
        if ($normalized === '' || strlen($normalized) > 253) {
            return false;
        }
        return (bool) preg_match(
            '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/',
            $normalized
        );
    }

    /** @return list<string> raw configured landing entries, as parsed
     *  by config/distribution.php from DIST_LANDING_NAMES. */
    public function rawLandingEntries(): array
    {
        $names = config('distribution.landing_names', []);
        if (!is_array($names)) {
            return [];
        }
        return array_values(array_map(static fn ($v) => (string) $v, $names));
    }

    /** @return list<string> valid landing-layer names (normalized fqdns) */
    public function landingNames(): array
    {
        $out = [];
        foreach ($this->rawLandingEntries() as $raw) {
            $normalized = self::normalizeName($raw);
            if (self::isValidHostname($normalized)) {
                $out[] = $normalized;
            }
        }
        $out = array_values(array_unique($out));
        $invalid = $this->invalidLandingEntries();
        if ($invalid !== []) {
            $this->warnThrottled('invalid', $invalid, '[distribution] invalid landing name entries ignored', ['entries' => $invalid]);
        }
        return $out;
    }

    /**
     * G-4: configured landing entries that fail hostname validation
     * (scheme/path/port/illegal format). They never take part in any
     * issuance logic; the status page lists them verbatim.
     *
     * @return list<string>
     */
    public function invalidLandingEntries(): array
    {
        $out = [];
        foreach ($this->rawLandingEntries() as $raw) {
            if (!self::isValidHostname(self::normalizeName($raw))) {
                $out[] = $raw;
            }
        }
        return array_values(array_unique($out));
    }

    /** G-1: landing layer counts as configured only when at least one
     *  valid landing name exists (unset / empty / all-invalid are the
     *  same fail-closed state). */
    public function landingConfigured(): bool
    {
        return $this->landingNames() !== [];
    }

    private function warnThrottled(string $kind, array $set, string $message, array $context): void
    {
        $key = 'distribution:warn:' . $kind . ':' . md5(implode('|', $set));
        if (Cache::add($key, 1, now()->addMinutes(5))) {
            Log::warning($message, $context);
        }
    }

    /**
     * Labels that pass the registry predicate (ACTIVE + parent enabled),
     * ordered by id, BEFORE the landing-layer exclusion.
     *
     * @return list<PoolLabel>
     */
    public function registryIssuableLabels(): array
    {
        return PoolLabel::query()
            ->where('state', PoolLabel::STATE_ACTIVE)
            ->whereHas('parentDomain', fn ($q) => $q->where('enabled', true))
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * Names that are in BOTH layers (normalized comparison).
     *
     * @return list<string>
     */
    public function conflicts(): array
    {
        $landing = $this->landingNames();
        if ($landing === []) {
            return [];
        }
        $out = [];
        foreach ($this->registryIssuableLabels() as $label) {
            if (in_array(self::normalizeName($label->fqdn), $landing, true)) {
                $out[] = $label->fqdn;
            }
        }
        return $out;
    }

    /**
     * The final issuance set: registry-issuable fqdns minus every
     * landing-layer name (normalized comparison), ordered by label id.
     *
     * @return list<string>
     */
    public function issuableNames(): array
    {
        $landing = $this->landingNames();
        $names = [];
        $conflictFqdns = [];
        foreach ($this->registryIssuableLabels() as $label) {
            if (in_array(self::normalizeName($label->fqdn), $landing, true)) {
                $conflictFqdns[] = $label->fqdn;
                continue;
            }
            $names[] = $label->fqdn;
        }
        if ($conflictFqdns !== []) {
            // G-7: one warning per distinct conflict set per window.
            $this->warnThrottled('conflict', $conflictFqdns, '[distribution] landing name refused as issuance target', [
                'fqdns' => $conflictFqdns,
            ]);
        }
        return $names;
    }

    /**
     * Labels excluded from issuance, with the exclusion reason, for the
     * admin status page.
     *
     * @return list<array{fqdn: string, state: string, reason: string}>
     */
    public function excludedLabels(): array
    {
        $landing = $this->landingNames();
        $out = [];
        $labels = PoolLabel::query()->with('parentDomain')->orderBy('id')->get();
        foreach ($labels as $label) {
            $isActive = $label->state === PoolLabel::STATE_ACTIVE;
            $parentEnabled = $label->parentDomain !== null && (bool) $label->parentDomain->enabled;
            $isLanding = in_array(self::normalizeName($label->fqdn), $landing, true);
            if ($isActive && $parentEnabled && !$isLanding) {
                continue; // issuable
            }
            if ($isLanding && $isActive && $parentEnabled) {
                $reason = 'LANDING_CONFLICT';
            } elseif (!$isActive) {
                $reason = 'STATE_' . $label->state;
            } else {
                $reason = 'PARENT_DISABLED';
            }
            $out[] = ['fqdn' => $label->fqdn, 'state' => (string) $label->state, 'reason' => $reason];
        }
        return $out;
    }

    /** ACTIVE 总数 definition: every pool_labels row in state ACTIVE,
     *  regardless of parent-domain enabled flag or landing conflict.
     *  The status page's 可发放数 is count(issuableNames()) — the same
     *  predicate the issuance endpoint serves from. */
    public function activeCount(): int
    {
        return PoolLabel::query()->where('state', PoolLabel::STATE_ACTIVE)->count();
    }

    /**
     * G-2 rendezvous (HRW) pick: score every candidate with
     * sha256(vid . '|' . name) and take the argmax (hex digests are
     * fixed-length, so string comparison is numeric comparison; ties
     * break to the lexicographically smaller name). Stateless: the
     * score depends only on (vid, name), never on the set size, so
     * removing a non-assigned name or adding a name that does not win
     * the argmax leaves a visitor's assignment unchanged.
     *
     * @param list<string> $names
     */
    public function pickName(string $visitorId, array $names): ?string
    {
        $names = array_values($names);
        if ($names === []) {
            return null;
        }
        $best = null;
        $bestScore = null;
        foreach ($names as $name) {
            $score = hash('sha256', $visitorId . '|' . $name);
            if ($bestScore === null || strcmp($score, $bestScore) > 0
                || ($score === $bestScore && strcmp($name, (string) $best) < 0)) {
                $best = $name;
                $bestScore = $score;
            }
        }
        return $best;
    }

    public function urlFor(string $fqdn): string
    {
        return 'https://' . $fqdn . '/';
    }
}

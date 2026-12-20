<?php

namespace App\Services\Pool;

use App\Models\PoolLabel;
use Illuminate\Support\Facades\Log;

/**
 * FIX-D1: native distribution-page issuance, ported from the isolated
 * candidate (dist-page-20261219/candidate/server.py) into the panel.
 * No separate service, no external snapshot files: the panel reads its
 * own pool registry (S2) directly.
 *
 * Issuance rule (equivalent to candidate load_active_names()):
 *   a name is issuable iff its pool_labels row is ACTIVE and its parent
 *   domain is enabled (pool_parent_domains.enabled = 1) — the same
 *   predicate sync_sources.py used against the registry — AND the name
 *   is not a landing-layer name (two-layer separation, see below).
 *   The set is ordered by pool_labels.id so the sha256 modulo pick is
 *   deterministic and reproducible.
 *
 * Candidate sentinel DEAD_STATES -> registry state mapping
 * (the registry state machine is the single source of truth; the
 * sentinel no longer feeds a snapshot file — its verdicts land in the
 * registry itself via SentinelSignalIngestor / RetirementService):
 *
 *   candidate state           registry equivalent
 *   ------------------------  ------------------------------------------
 *   DNS_INJECTION_CONFIRMED   QUARANTINED with quarantine_reason =
 *                             SENTINEL_CONFIRMED (RetirementService
 *                             flips the label on confirmed rounds; the
 *                             flip itself is the issuance block)
 *   QUARANTINED               QUARANTINED
 *   DEAD                      RETIRED (terminal state of the registry
 *                             state machine; a dead name never returns)
 *   RETIRED                   RETIRED
 *
 *   Every mapped state is != ACTIVE, so dead names are excluded by the
 *   ACTIVE predicate itself. RESERVE is likewise never issuable.
 *
 * Two-layer separation (user ruling 2026-12-20 17:09, hard rule):
 *   landing-layer names (config/distribution.php landing_names, injected
 *   at deploy time) are NEVER issuance targets, even when ACTIVE.
 *   A name present in both layers is a conflict: the issuance side
 *   refuses it, a warning is logged, and the admin status page flags it.
 *
 * Visitor pinning (candidate pick_name()): sha256(vid) mod N over the
 * issuable set; the vid cookie semantics live in DistributionController.
 */
final class DistributionService
{
    /** Candidate DEAD_STATES mapped onto registry states (see docblock). */
    public const DEAD_STATE_MAP = [
        'DNS_INJECTION_CONFIRMED' => PoolLabel::STATE_QUARANTINED,
        'QUARANTINED' => PoolLabel::STATE_QUARANTINED,
        'DEAD' => PoolLabel::STATE_RETIRED,
        'RETIRED' => PoolLabel::STATE_RETIRED,
    ];

    /** @return list<string> landing-layer names (lowercased fqdns) */
    public function landingNames(): array
    {
        $names = config('distribution.landing_names', []);
        if (!is_array($names)) {
            return [];
        }
        return array_values(array_unique(array_map(
            static fn ($v) => strtolower(trim((string) $v)),
            $names
        )));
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
     * Names that are in BOTH layers: they pass the registry predicate
     * but are also configured as landing names. Issuance refuses them.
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
            if (in_array(strtolower($label->fqdn), $landing, true)) {
                $out[] = $label->fqdn;
            }
        }
        return $out;
    }

    /**
     * The final issuance set: registry-issuable fqdns minus every
     * landing-layer name, ordered by label id (deterministic).
     *
     * @return list<string>
     */
    public function issuableNames(): array
    {
        $landing = $this->landingNames();
        $names = [];
        foreach ($this->registryIssuableLabels() as $label) {
            if (in_array(strtolower($label->fqdn), $landing, true)) {
                // Two-layer conflict: refuse on the issuance side and
                // leave a trace; other names keep issuing normally.
                Log::warning('[distribution] landing name refused as issuance target', [
                    'fqdn' => $label->fqdn,
                    'label_id' => $label->id,
                ]);
                continue;
            }
            $names[] = $label->fqdn;
        }
        return $names;
    }

    /**
     * Labels excluded from issuance, with the exclusion reason, for the
     * admin status page. Includes dead-state labels, labels under a
     * disabled parent domain, and landing-layer conflicts.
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
            $isLanding = in_array(strtolower($label->fqdn), $landing, true);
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

    public function activeCount(): int
    {
        return PoolLabel::query()->where('state', PoolLabel::STATE_ACTIVE)->count();
    }

    /**
     * Candidate pick_name(): int(sha256(vid), 16) mod N. Computed by
     * folding the hex digest digit by digit, which is exactly
     * equivalent and needs no bignum extension.
     *
     * @param list<string> $names
     */
    public function pickName(string $visitorId, array $names): ?string
    {
        $names = array_values($names);
        if ($names === []) {
            return null;
        }
        $hex = hash('sha256', $visitorId);
        $idx = 0;
        $n = count($names);
        foreach (str_split($hex) as $c) {
            $idx = ($idx * 16 + hexdec($c)) % $n;
        }
        return $names[$idx];
    }

    public function urlFor(string $fqdn): string
    {
        return 'https://' . $fqdn . '/';
    }
}

<?php

/*
 * FIX-D1: native distribution (landing) page configuration.
 *
 * landing_names: the distribution-layer (landing) host names. These are
 * the public, stable names the landing page itself is served under.
 * They are injected at deploy time via the DIST_LANDING_NAMES env var
 * (comma-separated); NO real name is ever written into this repository.
 *
 * Two-layer separation (user ruling 2026-12-20 17:09): a landing name
 * must never be an issuance target, and an issuance name must never
 * appear on the landing page. DistributionService enforces the mutual
 * exclusion in code: any name present in this list is removed from the
 * issuance set even when its pool label is ACTIVE, and a name found in
 * both layers is refused on the issuance side with a warning log and a
 * red flag on the admin status page.
 */
return [
    'landing_names' => array_values(array_filter(array_map(
        static fn ($v) => strtolower(trim((string) $v)),
        explode(',', (string) env('DIST_LANDING_NAMES', ''))
    ))),
];

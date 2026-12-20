<?php

/*
 * FIX-D1 / FIX2-D1: native distribution (landing) page configuration.
 *
 * landing_names: the distribution-layer (landing) host names, injected
 * at deploy time via the DIST_LANDING_NAMES env var (comma-separated);
 * NO real name is ever written into this repository.
 *
 * This file deliberately keeps the raw split entries (trimmed only):
 * normalization (lowercase / whitespace / trailing dot) and hostname
 * validation live in DistributionService (G-4), so an entry carrying a
 * scheme, path or other illegal format is surfaced on the admin status
 * page and in a warning log instead of silently failing here.
 *
 * Two-layer separation: a landing name must never be an issuance
 * target. DistributionService enforces the mutual exclusion in code.
 * Fail-closed (G-1): no valid landing name configured => the public
 * /go and /api/current-name endpoints answer 503.
 */
return [
    'landing_names' => array_values(array_filter(array_map(
        static fn ($v) => trim((string) $v),
        explode(',', (string) env('DIST_LANDING_NAMES', ''))
    ))),
];

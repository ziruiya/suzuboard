<?php

use App\Models\Plan;

/*
 * Period-based group entitlement (user ruling 2026-12-03): for the plans
 * listed here, opening a long period lands the user in a richer server
 * group than the plan's own group. Plan 3 (ordinary VIP): half-year and
 * longer periods open into group 2 (all 44 servers, incl. the 11
 * VIP-only lines); monthly/quarterly are not listed and keep the plan's
 * own group (group 1, 22 B+C servers). Applied inside
 * OrderService::open() on every buyByPeriod() open, so new purchases,
 * renewals and cross-period changes all re-evaluate from the new
 * order's period.
 */
return [
    'overrides' => [
        3 => [
            Plan::PERIOD_HALF_YEARLY => 2,
            Plan::PERIOD_YEARLY => 2,
            Plan::PERIOD_TWO_YEARLY => 2,
            Plan::PERIOD_THREE_YEARLY => 2,
        ],
    ],
];

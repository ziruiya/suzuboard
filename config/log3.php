<?php

return [
    'baseline_hours' => 24,
    'signal_thresholds' => [
        'S2' => [
            'top1_share' => 0.75,
            'minimum_distinct_destinations' => 50,
            'baseline_distinct_multiplier' => 3,
        ],
        'S3' => [
            'minimum_distinct_ips' => 200,
            'minimum_distinct_ports' => 20,
            'minimum_dial_fail_share' => 0.5,
        ],
        'S5' => [
            'minimum_dial_fail_share' => 0.4,
            'baseline_fail_rate_multiplier' => 3,
            'minimum_attempts' => 100,
        ],
    ],
    'entry_kinds' => ['relay_machine', 'seller_entry', 'vx_provider'],
    'group_keys' => ['A', 'B', 'C', 'VIP'],
];

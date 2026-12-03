<?php

use App\Models\Plan;

return [
    'plan_id' => 3,
    'surcharges' => [
        Plan::PERIOD_MONTHLY => 50,
        Plan::PERIOD_QUARTERLY => 149,
        Plan::PERIOD_HALF_YEARLY => 288,
        Plan::PERIOD_YEARLY => 560,
        Plan::PERIOD_TWO_YEARLY => 1069,
        Plan::PERIOD_THREE_YEARLY => 1549,
    ],
];

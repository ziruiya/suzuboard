<?php

return [
    'max_body_bytes' => 4 * 1024 * 1024,
    'max_users' => 5000,
    'max_pending' => 512,
    'learning_days' => 7,
    'connections_median_multiplier' => 5,
    'concurrency_quantile' => 0.99,
    'short_connection_ratio' => 0.80,
    'connect_error_ratio' => 0.50,
    'bytes_quantile' => 0.99,
    'bytes_multiplier' => 3,
    'entry_user_share' => 0.50,
];

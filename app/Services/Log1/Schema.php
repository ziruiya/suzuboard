<?php

namespace App\Services\Log1;

final class Schema
{
    public const RESULTS = ['normal_close', 'client_abort', 'idle_timeout', 'upstream_reset', 'dial_fail', 'policy_close'];
    public const CATEGORIES = ['meta', 'streaming', 'p2p_shape', 'gaming', 'other', 'unclassified'];
    public const USER_COUNTS = [
        'connections_opened', 'connections_closed', 'active_peak',
        'short_connection_count', 'connect_error_count',
        'concurrent_source_count', 'distinct_client_ip_count', 'client_ip_churn_count',
    ];
    public const BYTES = ['bytes_up', 'bytes_down'];
    public const CATEGORY_COUNTS = ['connections', 'bytes_up', 'bytes_down', 'active_users_estimate'];

    public const PARTITIONS = [
        'log_user_node_activity_5m' => ['window_start_utc', 7],
        'log_node_auth_5m' => ['window_start_utc', 7],
        'log_entry_activity_5m' => ['window_start_utc', 7],
        'log_entry_category_5m' => ['window_start_utc', 7],
        'log_user_node_hourly' => ['hour_start_utc', 30],
        'log_entry_category_hourly' => ['hour_start_utc', 30],
        'log_anomaly_marks' => ['window_start_utc', 30],
    ];
}

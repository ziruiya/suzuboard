<?php

namespace App\Services\Log2;

final class Schema
{
    public const TYPE = 'diag.forensic.v1';
    public const ESTIMATES = [
        'dest_ip_est_v4', 'dest_ip_est_v6', 'dest_prefix_est_v4', 'dest_prefix_est_v6', 'dest_port_est',
    ];
    public const SHARES = ['dest_top1_share', 'dest_top5_share'];
    public const HISTOGRAM = [
        'port_web', 'port_dns', 'port_mail', 'port_other_low', 'port_high', 'port_udp_other',
    ];
    public const TAXONOMY = [
        'taxonomy_dial_fail', 'taxonomy_policy_close', 'taxonomy_established_close_undifferentiated',
    ];
    public const MAPPING_CONFIDENCE = ['VERIFIED_DIRECT', 'VERIFIED_RELAY', 'MAPPED_UNIQUE', 'AMBIGUOUS'];
    public const CLOCK_SYNC_STATES = ['synced', 'uncertain', 'degraded'];
    public const COVERAGE_STATES = ['measured', 'unknown_no_basis', 'unknown_generation'];
    public const EVIDENCE_QUALITIES = ['HIGH', 'MED', 'LOW'];
    public const ROW_FIELDS = [
        'user_id', 'domain_target_sessions', ...self::ESTIMATES, ...self::SHARES, ...self::HISTOGRAM, ...self::TAXONOMY,
    ];
    public const PARTITIONS = [
        'log_user_node_forensic_5m' => ['window_start_utc', 3],
    ];
}

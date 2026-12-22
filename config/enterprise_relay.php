<?php

// Enterprise relay migration parameters (FIX2-F2). The repository carries
// structure only: relay IPs, the entry zone and the frozen legacy CNAME
// record-id map and the legacy CNAME target are operational data,
// deployment-injected via env.
// Missing values fail closed: EnterpriseRelayMigrationService::primaryIp()/
// backupIp() and EnterpriseRelayDnsService::zoneId() throw a clear
// RuntimeException, and a legacy name absent from the injected map is
// refused by the migration (never waved through). No other path reads
// these values, so a missing injection cannot break unrelated features.
return [
    'primary_ip' => env('ENTERPRISE_RELAY_PRIMARY_IP'),
    'backup_ip' => env('ENTERPRISE_RELAY_BACKUP_IP'),
    'zone_name' => env('ENTERPRISE_RELAY_ZONE'),
    'legacy_record_ids' => json_decode((string) env('ENTERPRISE_RELAY_LEGACY_RECORD_IDS_JSON', '{}'), true) ?: [],
    'legacy_cname_target' => env('ENTERPRISE_RELAY_LEGACY_CNAME_TARGET'),
];

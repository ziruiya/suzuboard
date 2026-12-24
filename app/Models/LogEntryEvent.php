<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LogEntryEvent extends Model
{
    protected $table = 'log_entry_events';
    protected $primaryKey = 'incident_id';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;

    protected $casts = ['historical_backfill' => 'boolean'];

    // F-P-13-13: explicit fillable (see LogEntryDnsHistory).
    protected $fillable = [
        'incident_id',
        'entry_id',
        'opened_at',
        'closed_at',
        'last_success_at',
        'first_degraded_at',
        'first_failed_at',
        'error_class',
        'provider_notice',
        'attribution_status',
        'hypothesis',
        'confidence',
        'status',
        'historical_backfill',
    ];

    public const ATTRIBUTION = [
        'UNKNOWN', 'PROVIDER_ORIGIN', 'DNS_CHANGED', 'UPSTREAM_NETWORK_ANOMALY',
        'BACKEND_FAILURE', 'INSUFFICIENT_EVIDENCE',
    ];
}

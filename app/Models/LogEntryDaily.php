<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LogEntryDaily extends Model
{
    protected $table = 'log_entry_daily';
    // F-P-13-10: the table's primary key is the composite
    // (entry_id, date_cst) and Eloquent has no composite-key support,
    // so this model deliberately carries no single $primaryKey:
    // identity operations (find/refresh/instance update/delete) are
    // unavailable by design, and all access goes through the query
    // builder scoped by (entry_id, date_cst) — Rollups writes via
    // upsert() on exactly that key pair.
    protected $primaryKey = null;
    public $incrementing = false;
    public $timestamps = false;

    // F-P-13-11: explicit fillable, as with the other log models.
    protected $fillable = [
        'entry_id',
        'date_cst',
        'probe_total',
        'probe_ok',
        'degraded_minutes',
        'failed_minutes',
        'distinct_ips_seen',
        'event_ids',
    ];
}

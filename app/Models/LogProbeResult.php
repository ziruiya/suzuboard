<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LogProbeResult extends Model
{
    protected $table = 'log_probe_results';
    public $timestamps = false;

    // F-P-13-16: explicit fillable (see LogEntryDnsHistory).
    protected $fillable = [
        'entry_id',
        'probe_point',
        'checked_at',
        'received_at',
        'target_ip',
        'dns_state',
        'tcp_state',
        'handshake_state',
        'loss_pct',
        'rtt_ms',
        'error_class',
    ];
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LogEntryDnsHistory extends Model
{
    protected $table = 'log_entry_dns_history';
    public $timestamps = false;

    // F-P-13-12: explicit fillable (the fully-guarded default made
    // every create()/fill() throw MassAssignmentException).
    protected $fillable = [
        'entry_id',
        'resolved_ip',
        'ip_family',
        'resolver',
        'first_seen_at',
        'last_seen_at',
        'source',
    ];
}

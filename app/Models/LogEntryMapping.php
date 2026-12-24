<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class LogEntryMapping extends Model
{
    protected $table = 'log_entry_mappings';
    protected $primaryKey = 'mapping_id';
    public $timestamps = false;

    // F-P-13-15: explicit fillable (see LogEntryDnsHistory).
    protected $fillable = [
        'entry_id',
        'entry_ip',
        'ingress_port',
        'relay_rule_id',
        'backend_node_id',
        'backend_port',
        'valid_from',
        'valid_to',
        'provenance',
        'mapping_confidence',
        'created_by',
        'created_at',
    ];

    public function scopeConfirmed(Builder $query): Builder
    {
        // F-P-13-14: rows whose provenance was never labelled are
        // confirmed too — under SQL three-valued logic a plain
        // `!= 'patrol-detection'` silently drops NULL rows.
        return $query->where(function (Builder $query) {
            $query->where('provenance', '!=', 'patrol-detection')
                ->orWhereNull('provenance');
        });
    }
}

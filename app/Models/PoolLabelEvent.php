<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PoolLabelEvent extends Model
{
    protected $table = 'pool_label_events';
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = [
        'payload' => 'array',
        'created_at' => 'datetime',
    ];

    public const EVENT_MINTED = 'MINTED';
    public const EVENT_ACTIVATED = 'ACTIVATED';
    public const EVENT_DEMOTED_TO_RESERVE = 'DEMOTED_TO_RESERVE';
    public const EVENT_QUARANTINED = 'QUARANTINED';
    public const EVENT_REVIVED_TO_RESERVE = 'REVIVED_TO_RESERVE';
    public const EVENT_RETIRED = 'RETIRED';
    public const EVENT_SLOT_CHANGED = 'SLOT_CHANGED';
    // F-P-13-32: the value now matches the constant name; rows
    // written before this change carry the old
    // 'RETIREMENT_DEFERRED_FROZEN' value (see build notes).
    public const EVENT_RETIREMENT_DEFERRED = 'RETIREMENT_DEFERRED';
    public const EVENT_BACKFILL_FAILED = 'BACKFILL_FAILED';

    public const ACTOR_SYSTEM = 'SYSTEM';
    public const ACTOR_SENTINEL = 'SENTINEL';
    public const ACTOR_ADMIN = 'ADMIN';

    public function label(): BelongsTo
    {
        return $this->belongsTo(PoolLabel::class, 'label_id');
    }
}

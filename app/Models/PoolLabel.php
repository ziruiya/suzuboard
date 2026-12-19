<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PoolLabel extends Model
{
    protected $table = 'pool_labels';
    protected $guarded = ['id'];
    protected $casts = [
        'minted_at' => 'datetime',
        'activated_at' => 'datetime',
        'rotation_due_at' => 'datetime',
        'quarantined_at' => 'datetime',
        'retired_at' => 'datetime',
    ];

    public const STATE_RESERVE = 'RESERVE';
    public const STATE_ACTIVE = 'ACTIVE';
    public const STATE_QUARANTINED = 'QUARANTINED';
    public const STATE_RETIRED = 'RETIRED';

    public const SLOT_PRIMARY = 'PRIMARY';
    public const SLOT_BACKUP1 = 'BACKUP1';
    public const SLOT_BACKUP2 = 'BACKUP2';

    public const REASON_SENTINEL_CONFIRMED = 'SENTINEL_CONFIRMED';
    public const REASON_LEAK_FLAG = 'LEAK_FLAG';
    public const REASON_ROTATED_OUT = 'ROTATED_OUT';
    public const REASON_MANUAL = 'MANUAL';

    public function parentDomain(): BelongsTo
    {
        return $this->belongsTo(PoolParentDomain::class, 'parent_domain_id');
    }

    public function cohort(): BelongsTo
    {
        return $this->belongsTo(PoolCohort::class, 'cohort_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(PoolLabelEvent::class, 'label_id');
    }

    public function sentinelSignals(): HasMany
    {
        return $this->hasMany(PoolSentinelSignal::class, 'label_id');
    }
}

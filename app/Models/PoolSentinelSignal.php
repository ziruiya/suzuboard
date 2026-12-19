<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PoolSentinelSignal extends Model
{
    protected $table = 'pool_sentinel_signals';
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = [
        'observed_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public const VERDICT_CONFIRMED = 'CONFIRMED';
    public const VERDICT_ANOMALOUS = 'ANOMALOUS';
    public const VERDICT_HEALTHY = 'HEALTHY';

    public function label(): BelongsTo
    {
        return $this->belongsTo(PoolLabel::class, 'label_id');
    }
}

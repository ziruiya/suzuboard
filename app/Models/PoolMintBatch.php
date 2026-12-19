<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PoolMintBatch extends Model
{
    protected $table = 'pool_mint_batches';
    protected $guarded = ['id'];
    protected $casts = [
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public const STATUS_RUNNING = 'RUNNING';
    public const STATUS_COMPLETED = 'COMPLETED';
    public const STATUS_FAILED = 'FAILED';

    public function parentDomain(): BelongsTo
    {
        return $this->belongsTo(PoolParentDomain::class, 'parent_domain_id');
    }
}

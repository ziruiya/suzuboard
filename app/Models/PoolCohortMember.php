<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PoolCohortMember extends Model
{
    protected $table = 'pool_cohort_members';
    protected $guarded = ['id'];
    protected $casts = [
        'joined_at' => 'datetime',
        'left_at' => 'datetime',
    ];

    public function cohort(): BelongsTo
    {
        return $this->belongsTo(PoolCohort::class, 'cohort_id');
    }
}

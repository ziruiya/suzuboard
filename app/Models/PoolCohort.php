<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PoolCohort extends Model
{
    protected $table = 'pool_cohorts';
    protected $guarded = ['id'];

    public const STATUS_ACTIVE = 'ACTIVE';
    public const STATUS_DISSOLVED = 'DISSOLVED';

    public function members(): HasMany
    {
        return $this->hasMany(PoolCohortMember::class, 'cohort_id');
    }

    public function currentMembers(): HasMany
    {
        return $this->members()->whereNull('left_at');
    }

    public function labels(): HasMany
    {
        return $this->hasMany(PoolLabel::class, 'cohort_id');
    }

    public function activeLabels(): HasMany
    {
        return $this->labels()->where('state', PoolLabel::STATE_ACTIVE);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PoolParentDomain extends Model
{
    protected $table = 'pool_parent_domains';
    protected $guarded = ['id'];
    protected $casts = [
        'enabled' => 'boolean',
        'cert_expires_at' => 'datetime',
    ];

    public const ROLE_IN_USE = 'IN_USE';
    public const ROLE_HOT_SPARE = 'HOT_SPARE';
    public const ROLE_COLD_SPARE = 'COLD_SPARE';

    public function labels(): HasMany
    {
        return $this->hasMany(PoolLabel::class, 'parent_domain_id');
    }

    public function reserveLabels(): HasMany
    {
        return $this->labels()->where('state', PoolLabel::STATE_RESERVE);
    }

    public function activeLabels(): HasMany
    {
        return $this->labels()->where('state', PoolLabel::STATE_ACTIVE);
    }
}

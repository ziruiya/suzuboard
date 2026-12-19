<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PoolCircuitBreaker extends Model
{
    protected $table = 'pool_circuit_breakers';
    protected $guarded = ['id'];
    protected $casts = [
        'detail' => 'array',
        'tripped_at' => 'datetime',
        'released_at' => 'datetime',
    ];

    public const SCOPE_GLOBAL = 'GLOBAL';
    public const SCOPE_DOMAIN = 'DOMAIN';

    public const REASON_DOMAIN_RETIRE_24H = 'DOMAIN_RETIRE_24H';
    public const REASON_CROSS_DOMAIN_DEAD_RATIO = 'CROSS_DOMAIN_DEAD_RATIO';
    public const REASON_DOMAIN_ANOMALY_10MIN = 'DOMAIN_ANOMALY_10MIN';
    public const REASON_MANUAL = 'MANUAL';

    public function isOpen(): bool
    {
        return $this->released_at === null;
    }
}

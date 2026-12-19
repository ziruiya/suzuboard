<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PoolWorkOrder extends Model
{
    protected $table = 'pool_work_orders';
    protected $guarded = ['id'];
    protected $casts = [
        'payload' => 'array',
        'resolved_at' => 'datetime',
    ];

    public const TYPE_DOMAIN_PURCHASE = 'DOMAIN_PURCHASE';
    public const TYPE_MANUAL_RETIREMENT_REVIEW = 'MANUAL_RETIREMENT_REVIEW';
    public const TYPE_QUARANTINE_REVIEW = 'QUARANTINE_REVIEW';
    public const TYPE_BACKFILL_SHORTAGE = 'BACKFILL_SHORTAGE';

    public const STATUS_OPEN = 'OPEN';
    public const STATUS_DONE = 'DONE';
    public const STATUS_CANCELLED = 'CANCELLED';
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * App\Models\ShardFulfillmentException — 待履约异常队列行
 * (design-final-20261218 §2.3 / §4.3). One open row per order at most
 * (enforced by ShardAttributionService::recordException, which locks
 * the order row before checking).
 *
 * @property int $id
 * @property int $order_id
 * @property int $user_id
 * @property string $reason no_candidate|attribution_missing|group_unavailable|autosign_suspended
 * @property string $state open|resolved|refunded
 * @property string|null $handler
 * @property string|null $resolution_note operator note persisted at disposition (B5, F-B4-01)
 * @property int $created_at
 * @property int|null $resolved_at
 */
class ShardFulfillmentException extends Model
{
    protected $table = 'v2_shard_fulfillment_exception';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'order_id' => 'integer',
        'user_id' => 'integer',
        'created_at' => 'integer',
        'resolved_at' => 'integer',
    ];

    public const STATE_OPEN = 'open';
    public const STATE_RESOLVED = 'resolved';
    public const STATE_REFUNDED = 'refunded';
}

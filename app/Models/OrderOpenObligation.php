<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * M13-M10-005 (D-1): durable outbox row for post-commit follow-ups of
 * OrderService::open(), written inside open()'s transaction so a process
 * interruption after commit leaves detectable, retryable obligations.
 */
class OrderOpenObligation extends Model
{
    protected $table = 'suzu_order_open_obligations';

    protected $guarded = ['id'];

    protected $casts = [
        'order_id' => 'integer',
        'payload' => 'array',
        'attempts' => 'integer',
        'done_at' => 'datetime',
    ];

    public const TYPE_ENTERPRISE_POST_OPEN = 'enterprise_post_open';
    public const TYPE_MACHINE_SUPERSEDE = 'machine_supersede';

    public const STATUS_PENDING = 'pending';
    public const STATUS_DONE = 'done';
    public const STATUS_FAILED = 'failed';

    public const MAX_ATTEMPTS = 5;

    /** Fixed retry backoff in seconds indexed by attempt count. */
    public const RETRY_BACKOFF_SECONDS = [
        0 => 0,
        1 => 60,
        2 => 300,
        3 => 900,
        4 => 1800,
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id', 'id');
    }

    public function isDueForRetry(?int $nowTimestamp = null): bool
    {
        // F-P-13-20: only retryable states can be due. STATUS_DONE is
        // terminal and must never re-run the post-open follow-ups.
        // STATUS_FAILED stays retryable on purpose: both drain paths
        // in OrderService deliberately re-run failed obligations
        // under the attempt cap and the backoff below.
        if (!in_array($this->status, [self::STATUS_PENDING, self::STATUS_FAILED], true)) {
            return false;
        }
        if ($this->attempts >= self::MAX_ATTEMPTS) {
            return false;
        }
        if ($this->attempts <= 0 || !$this->updated_at) {
            return true;
        }
        $delay = self::RETRY_BACKOFF_SECONDS[$this->attempts] ?? 1800;
        $now = $nowTimestamp ?? time();
        return $now >= ($this->updated_at->getTimestamp() + $delay);
    }
}

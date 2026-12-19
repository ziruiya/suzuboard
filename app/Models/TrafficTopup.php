<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 追加流量领取记录 (traffic topup claim).
 *
 * @property int $id
 * @property int $user_id 用户ID
 * @property int $amount_bytes 领取增量（字节，固定 100 GiB）
 * @property string $status applied / deducted
 * @property int $cycle_end_at 领取时用户的 next_reset_at 快照（unix 秒）
 * @property int|null $cycle_reset_count R3: 领取时用户的 reset_count 快照——周期身份。
 *   本周期是否领取过只按它与当前 reset_count 是否相等判定，与记录
 *   status（applied/deducted）无关：记录被 supersede/deduct 关闭后
 *   领取事实仍在；只有 performReset() 真正执行（reset_count 自增）
 *   才开启新周期，单纯移动 next_reset_at 不解锁。
 * @property int|null $deducted_amount 关闭时实际扣除字节
 * @property string|null $close_reason reset / superseded
 * @property string|null $closed_trigger cron / manual / order / claim_reconcile 等
 * @property int|null $closed_at 关闭时间（unix 秒）
 * @property int|null $order_id TOPUP-PAID-20261212: 付费发放对应的
 *   v2_order.id（TYPE_TRAFFIC_TOPUP 订单）。免费时代的行与测试夹具行
 *   为 null。唯一索引保证同一订单至多发放一次（幂等兜底）。
 *
 * @property-read User|null $user
 */
class TrafficTopup extends Model
{
    protected $table = 'v2_traffic_topups';

    protected $fillable = [
        'user_id',
        'amount_bytes',
        'status',
        'cycle_end_at',
        'cycle_reset_count',
        'deducted_amount',
        'close_reason',
        'closed_trigger',
        'closed_at',
        'order_id',
    ];

    protected $casts = [
        'amount_bytes' => 'integer',
        'cycle_end_at' => 'integer',
        'cycle_reset_count' => 'integer',
        'deducted_amount' => 'integer',
        'closed_at' => 'integer',
        'order_id' => 'integer',
    ];

    /** Fixed grant size: 100 GiB in bytes. */
    public const AMOUNT_BYTES = 107374182400;

    public const STATUS_APPLIED = 'applied';
    public const STATUS_DEDUCTED = 'deducted';

    public const REASON_RESET = 'reset';
    public const REASON_SUPERSEDED = 'superseded';

    public const TRIGGER_CLAIM_RECONCILE = 'claim_reconcile';
    // TOPUP-PAID-20261212: stale-record reconciliation performed at
    // paid-grant time (grantPaidTopup), the successor of the free
    // claim's claim_reconcile step.
    public const TRIGGER_ORDER_RECONCILE = 'order_reconcile';

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }
}

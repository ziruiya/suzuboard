<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * App\Models\UserShardLog — 归属审计行 (design-final-20261218 §2.3).
 * One row per attribution change; (order_id, reason='auto_assign') is
 * unique at the DB level via the generated column installed by B1.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $from_shard_id
 * @property int|null $to_shard_id
 * @property int $from_kind
 * @property int $to_kind
 * @property string $reason auto_assign|trial_grant|admin_move|backfill|shard_close|repair
 * @property int|null $order_id
 * @property string $actor
 * @property int $created_at
 */
class UserShardLog extends Model
{
    protected $table = 'v2_user_shard_log';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'user_id' => 'integer',
        'from_shard_id' => 'integer',
        'to_shard_id' => 'integer',
        'from_kind' => 'integer',
        'to_kind' => 'integer',
        'order_id' => 'integer',
        'created_at' => 'integer',
    ];
}

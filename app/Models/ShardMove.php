<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * App\Models\ShardMove — 迁组过程单 (design-final-20261218 §2.3 / §7.1).
 * B2 only reads this table (prepared rows pre-occupy target capacity,
 * §3.1); the move executor itself is B5.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $from_shard_id
 * @property int $to_shard_id
 * @property string $state prepared|committed|converged|failed
 * @property int|null $prepared_at
 * @property int|null $committed_at
 * @property int|null $converged_at
 * @property string|null $failure_reason
 * @property string $actor
 * @property int|null $verify_first_at first pull matching the target set (B5, design 7.2)
 * @property string|null $verify_set_hash sha256 of that pulled server-id set
 */
class ShardMove extends Model
{
    protected $table = 'v2_shard_move';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'user_id' => 'integer',
        'from_shard_id' => 'integer',
        'to_shard_id' => 'integer',
        'prepared_at' => 'integer',
        'committed_at' => 'integer',
        'converged_at' => 'integer',
        'verify_first_at' => 'integer',
    ];

    public const STATE_PREPARED = 'prepared';
    public const STATE_COMMITTED = 'committed';
    public const STATE_CONVERGED = 'converged';
    public const STATE_FAILED = 'failed';
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * App\Models\ServerShard — 组别登记行 (design-final-20261218 §2.1).
 *
 * @property int $id
 * @property string $name
 * @property string $code
 * @property int $status 0=筹备中 1=接客中 2=只出不进 3=已停用
 * @property int|null $capacity 可服务上限; NULL=未标定 (分配层 fail-closed)
 * @property array|null $subscribe_hosts
 * @property string|null $remark
 * @property int $created_at
 * @property int $updated_at
 */
class ServerShard extends Model
{
    protected $table = 'v2_server_shard';

    protected $dateFormat = 'U';

    protected $guarded = ['id'];

    protected $casts = [
        'status' => 'integer',
        'capacity' => 'integer',
        'subscribe_hosts' => 'array',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];

    public const STATUS_PREPARING = 0;
    public const STATUS_SERVING = 1;
    public const STATUS_EXIT_ONLY = 2;
    public const STATUS_DISABLED = 3;
}

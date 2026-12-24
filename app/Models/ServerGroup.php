<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Casts\Attribute;

/**
 * App\Models\ServerGroup
 *
 * @property int $id
 * @property string $name 分组名
 * @property int $created_at
 * @property int $updated_at
 * @property-read int $server_count 服务器数量
 */
class ServerGroup extends Model
{
    protected $table = 'v2_server_group';
    protected $dateFormat = 'U';
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp'
    ];

    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'group_id', 'id');
    }

    public function servers()
    {
        return $this->serverQuery()->get();
    }

    /**
     * F-P-14-09: group_ids elements are stored as strings by the
     * enterprise/machine write paths but as integers by others, and
     * JSON_CONTAINS is type-sensitive - match both stored forms.
     */
    private function serverQuery()
    {
        return Server::where(function ($query) {
            $query->whereJsonContains('group_ids', (string) $this->id)
                ->orWhereJsonContains('group_ids', $this->id);
        });
    }

    /**
     * 获取服务器数量
     */
    protected function serverCount(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->serverQuery()->count(),
        );
    }
}

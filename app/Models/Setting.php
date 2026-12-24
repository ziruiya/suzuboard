<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class Setting extends Model
{
    public const NODE_REVISION_GROUP = 'internal_node_revision';

    protected $table = 'v2_settings';
    // D-P1-20: allow-list; the primary key is never mass-assignable.
    protected $fillable = ['name', 'value', 'group'];
    protected $casts = [
        'name' => 'string',
        'value' => 'string',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('public_settings', function (Builder $query): void {
            $group = $query->qualifyColumn('group');
            $query->where(fn (Builder $settings) => $settings
                ->whereNull($group)->orWhere($group, '<>', self::NODE_REVISION_GROUP));
        });
    }

    /**
     * 获取实际内容值
     */
    public function getContentValue()
    {
        $rawValue = $this->attributes['value'] ?? null;
        
        if ($rawValue === null) {
            return null;
        }

        // 如果已经是数组，直接返回
        if (is_array($rawValue)) {
            return $rawValue;
        }

        // 如果是数字字符串，返回原值（F-P-14-13: is_numeric covers
        // signs and exponents, so '-5' / '1e5' keep their string form
        // instead of being type-shifted by json_decode below)
        if (is_numeric($rawValue)) {
            return $rawValue;
        }

        // 尝试解析 JSON
        if (is_string($rawValue)) {
            $decodedValue = json_decode($rawValue, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $decodedValue;
            }
        }

        return $rawValue;
    }

    /**
     * 兼容性：保持原有的 value 访问器
     */
    public function getValueAttribute($value)
    {
        return $this->getContentValue();
    }

    /**
     * 创建或更新设置项
     */
    public static function createOrUpdate(string $name, $value): self
    {
        // F-P-14-12: the public_settings global scope hides rows in the
        // internal_node_revision group, so updateOrCreate() would never
        // find such a row and would collide with the unique name index
        // on the create branch. Fail visibly instead; that group is
        // written through the query builder by NodeStateSnapshot.
        $existing = self::withoutGlobalScopes()->where('name', $name)->first();
        if ($existing !== null && $existing->group === self::NODE_REVISION_GROUP) {
            throw new LogicException("Setting '{$name}' belongs to the internal group and cannot be written via createOrUpdate().");
        }
        $processedValue = is_array($value) ? json_encode($value) : $value;
        
        return self::updateOrCreate(
            ['name' => $name],
            ['value' => $processedValue]
        );
    }
}

<?php

namespace App\Models;

use App\Services\PlanService;
use Illuminate\Database\Eloquent\Model;

class Coupon extends Model
{
    protected $table = 'v2_coupon';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'limit_plan_ids' => 'array',
        // R2-P3-056 (F-P-12-28): 'limit_period' is NOT cast here — the
        // accessor below is its single read path (it maps stored legacy
        // period strings to current period keys, which an 'array' cast
        // cannot do). Declaring both made reads depend on which path
        // Eloquent happened to take and broke on in-memory array values.
        'show' => 'boolean',
    ];

    public function getLimitPeriodAttribute($value)
    {
        // Accepts the raw stored JSON string, null, or an array assigned
        // in memory — all three yield the mapped period-key list.
        $items = is_array($value) ? $value : (json_decode((string) $value, true) ?: []);
        return collect($items)->map(function ($item) {
            return PlanService::getPeriodKey($item);
        })->toArray();
    }

    public function setLimitPeriodAttribute($value)
    {
        // Store the raw values as JSON; mapping to current keys happens
        // on read (getPeriodKey is idempotent for current-format keys).
        $this->attributes['limit_period'] = $value === null ? null : json_encode($value);
    }

}

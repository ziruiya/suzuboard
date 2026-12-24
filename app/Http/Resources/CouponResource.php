<?php

namespace App\Http\Resources;

use App\Services\PlanService;
use Illuminate\Support\Arr;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * 优惠券资源类
 *
 * @property array|null $limit_plan_ids 限制可用的套餐ID列表
 */
class CouponResource extends JsonResource
{
    /**
     * 将资源转换为数组
     *
     * @param Request $request 请求实例
     * @return array<string, mixed> 转换后的数组
     */
    public function toArray(Request $request): array
    {
        // Whitelist (F-P-11-33): only the coupon columns that exist at
        // this batch may leave the API; future model columns stay
        // internal until they are added here deliberately.
        return [
            ...Arr::only($this->resource->toArray(), [
                'id', 'code', 'name', 'type', 'value', 'show', 'limit_use',
                'limit_use_with_user', 'started_at', 'ended_at',
                'created_at', 'updated_at',
            ]),
            'limit_plan_ids' => empty($this->limit_plan_ids) ? null : collect($this->limit_plan_ids)
                ->map(fn(mixed $id): string => (string) $id)
                ->values()
                ->all(),
            'limit_period' => empty($this->limit_period) ? null : collect($this->limit_period)
                ->map(fn(mixed $period): string => (string) PlanService::convertToLegacyPeriod($period))
                ->values()
                ->all(),
        ];
    }
}

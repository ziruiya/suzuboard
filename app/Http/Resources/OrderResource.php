<?php

namespace App\Http\Resources;

use App\Models\Order;
use App\Services\PlanService;
use Illuminate\Support\Arr;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Whitelist (F-P-11-38): callback_no, plan_snapshot and any
        // future internal column must not leak through this resource.
        return [
            ...Arr::only(parent::toArray($request), [
                'id', 'invite_user_id', 'user_id', 'plan_id', 'coupon_id',
                'payment_id', 'type', 'trade_no', 'total_amount',
                'handling_amount', 'discount_amount', 'surplus_amount',
                'surplus_credit', 'refund_amount', 'balance_amount',
                'balance_deducted_at', 'surplus_order_ids', 'status',
                'commission_status', 'commission_balance',
                'actual_commission_balance', 'commission_rate',
                'human_service', 'topup_portions', 'paid_at',
                'enterprise_purpose_code', 'machine_region',
                'created_at', 'updated_at',
            ]),
            // F-P-04-41: OrderController::detail attaches the owner's
            // surplus orders as a model attribute; the F-P-11-38
            // whitelist above would strip it. Surface it rendered
            // through this same whitelist. The attribute is only set
            // by detail(), so the key appears only there.
            'surplus_orders' => $this->when(
                $this->resource->getAttribute('surplus_orders') !== null,
                fn () => $this->resource->getAttribute('surplus_orders')
                    ->map(fn (Order $o) => (new self($o))->toArray($request))
                    ->all()
            ),
            'period' => PlanService::getLegacyPeriod((string)$this->period),
            'plan' => $this->whenLoaded('plan', fn() => PlanResource::make($this->plan)),
            'payment' => $this->whenLoaded('payment', fn() => $this->payment ? [
                'id' => $this->payment->id,
                'name' => $this->payment->name,
                'payment' => $this->payment->payment,
                'icon' => $this->payment->icon,
            ] : null),
        ];
    }
}

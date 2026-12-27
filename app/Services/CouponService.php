<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Coupon;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CouponService
{
    public $coupon;
    public $planId;
    public $userId;
    public $period;

    public function __construct($code)
    {
        $this->coupon = Coupon::where('code', $code)
            ->lockForUpdate()
            ->first();
    }

    public function use(Order $order): bool
    {
        // R2-P1-03 (F-P-17-29): redemption is check-then-act and was
        // previously run with no transaction — the constructor's
        // lockForUpdate() outside a transaction context locks
        // nothing. The whole check-and-decrement now runs inside
        // DB::transaction and the coupon row is re-fetched with
        // lockForUpdate(), so the global limit_use decrement and the
        // per-user limit check inside check() are serialized against
        // concurrent redemptions of the same coupon.
        return DB::transaction(function () use ($order) {
            if ($this->coupon) {
                $this->coupon = Coupon::whereKey($this->coupon->id)
                    ->lockForUpdate()
                    ->first();
                if (!$this->coupon) {
                    return false;
                }
            }
            return $this->useWithinTransaction($order);
        });
    }

    private function useWithinTransaction(Order $order): bool
    {
        $this->setPlanId($order->plan_id);
        $this->setUserId($order->user_id);
        $this->setPeriod($order->period);
        $this->check();
        switch ($this->coupon->type) {
            case 1:
                $order->discount_amount = (int) $this->coupon->value;
                break;
            case 2:
                // SB-MONEY-011: integer-cent percentage (was a float
                // product stored into an integer column).
                $discountAmount = \App\Utils\MoneyAmount::percentOf((int) $order->total_amount, $this->coupon->value);
                if ($discountAmount === null) {
                    Log::error('coupon.use.invalid_percent', [
                        'coupon_id' => $this->coupon->id,
                        'code' => $this->coupon->code,
                        'order_id' => $order->id,
                        'trade_no' => $order->trade_no,
                        'user_id' => $order->user_id,
                        'total_amount' => (int) $order->total_amount,
                        'percent' => $this->coupon->value,
                    ]);
                    throw new ApiException(__('Invalid coupon discount rate'));
                }
                $order->discount_amount = $discountAmount;
                break;
            default:
                // F-P-17-31: an unknown coupon type must not walk
                // away with a consumed limit_use in exchange for
                // zero discount. Refuse before any decrement.
                Log::warning('coupon.use.unknown_type', [
                    'coupon_id' => $this->coupon->id,
                    'code' => $this->coupon->code,
                    'type' => $this->coupon->type,
                ]);
                throw new ApiException(__('Invalid coupon'));
        }
        if ($order->discount_amount > $order->total_amount) {
            $order->discount_amount = $order->total_amount;
        }
        // F-P-17-30: a discount can never be negative (a negative
        // fixed-amount coupon value would RAISE the payable total).
        if ($order->discount_amount < 0) {
            $order->discount_amount = 0;
        }
        if ($this->coupon->limit_use !== NULL) {
            if ($this->coupon->limit_use <= 0)
                return false;
            $this->coupon->limit_use = $this->coupon->limit_use - 1;
            if (!$this->coupon->save()) {
                return false;
            }
        }
        return true;
    }

    public function getId()
    {
        // F-P-17-32: an unknown code leaves $this->coupon null;
        // surface the controlled ApiException check() would throw
        // instead of a null dereference Error.
        if (!$this->coupon) {
            throw new ApiException(__('Invalid coupon'));
        }
        return $this->coupon->id;
    }

    public function getCoupon(): ?Coupon
    {
        return $this->coupon;
    }

    public function setPlanId($planId)
    {
        $this->planId = $planId;
    }

    public function setUserId($userId)
    {
        $this->userId = $userId;
    }

    public function setPeriod($period)
    {
        if ($period) {
            $this->period = PlanService::getPeriodKey($period);
        }
    }

    public function checkLimitUseWithUser(): bool
    {
        if (!$this->coupon) {
            return false;
        }
        $usedCount = Order::where('coupon_id', $this->coupon->id)
            ->where('user_id', $this->userId)
            ->whereNotIn('status', [Order::STATUS_CANCELLED])
            ->count();
        if ($usedCount >= $this->coupon->limit_use_with_user)
            return false;
        return true;
    }

    public function check()
    {
        if (!$this->coupon || !$this->coupon->show) {
            throw new ApiException(__('Invalid coupon'));
        }
        // F-P-17-30: fixed-amount (type=1) coupon values must be >= 0.
        if ((int) $this->coupon->type === 1 && (int) $this->coupon->value < 0) {
            throw new ApiException(__('Invalid coupon'));
        }
        if ($this->coupon->limit_use <= 0 && $this->coupon->limit_use !== NULL) {
            throw new ApiException(__('This coupon is no longer available'));
        }
        if (time() < $this->coupon->started_at) {
            throw new ApiException(__('This coupon has not yet started'));
        }
        if (time() > $this->coupon->ended_at) {
            throw new ApiException(__('This coupon has expired'));
        }
        if ($this->coupon->limit_plan_ids && $this->planId) {
            if (!in_array($this->planId, $this->coupon->limit_plan_ids)) {
                throw new ApiException(__('The coupon code cannot be used for this subscription'));
            }
        }
        if ($this->coupon->limit_period && $this->period) {
            if (!in_array($this->period, $this->coupon->limit_period)) {
                throw new ApiException(__('The coupon code cannot be used for this period'));
            }
        }
        if ($this->coupon->limit_use_with_user !== NULL && $this->userId) {
            if (!$this->checkLimitUseWithUser()) {
                throw new ApiException(__('The coupon can only be used :limit_use_with_user per person', [
                    'limit_use_with_user' => $this->coupon->limit_use_with_user
                ]));
            }
        }
    }
}
